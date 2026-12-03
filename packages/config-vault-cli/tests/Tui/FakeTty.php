<?php

declare(strict_types=1);

namespace Tests\Tui;

use App\Tui\Frame;
use App\Tui\Tty;

/**
 * A scripted terminal for UI tests. The script is a queue: a string is returned by one read(), null is one timeout tick, a closure
 * runs (with this FakeTty) and makes that read() a tick, e.g. fn (FakeTty $t) => $t->resize(100, 30).
 *
 * Hanging is impossible: once the script is used up, read() returns null and closed() turns true after $idleReads empty reads (the UI
 * exits as if the input was gone); a UI that keeps reading anyway gets a LogicException ("script exhausted") after 100 more reads.
 * Misuse fails loudly too: draw() outside the TUI mode, print() on the TUI screen.
 */
final class FakeTty implements Tty
{
    /** @var list<string|null|\Closure(self): mixed> */
    private array $script;

    private int $emptyReads = 0;

    /** @var ?array{0: int, 1: int} applied by the next read() that returns bytes, see resizeOnRead() */
    private ?array $resizeOnRead = null;

    private bool $started = false;

    private bool $suspended = false;

    private bool $closed = false;

    private bool $mouse = false;

    /** @var list<bool> every mouse() call, in order */
    private array $mouseSwitches = [];

    /** @var list<Frame> */
    private array $frames = [];

    private string $printed = '';

    private int $suspends = 0;

    private int $invalidations = 0;

    private int $cookeds = 0;

    private int $lines = 0;

    private bool $interruptedLine = false;

    private ?\Closure $onInterrupt = null;

    /** @var ?\Closure(self): void */
    private ?\Closure $onSuspend = null;

    /** @param  list<string|null|\Closure(self): mixed>  $script */
    public function __construct(
        array $script = [],
        private int $columns = 80,
        private int $rows = 24,
        private readonly int $idleReads = 5,
        private readonly bool $interruptible = true,
    ) {
        $this->script = $script;
    }

    /** Appends to the script. */
    public function type(string|\Closure|null ...$items): self
    {
        foreach ($items as $item) {
            $this->script[] = $item;
        }

        return $this;
    }

    /** Puts items in front of the rest of the script (a waiting step queues itself again, see TuiSession::waitFor()). */
    public function prepend(string|\Closure|null ...$items): self
    {
        array_unshift($this->script, ...$items);

        return $this;
    }

    /** Puts $bytes at the front of the script: the next read() returns them (from a script closure: input made from the screen then). */
    public function next(string $bytes): void
    {
        array_unshift($this->script, $bytes);
    }

    public function resize(int $columns, int $rows): void
    {
        $this->columns = $columns;
        $this->rows = $rows;
    }

    /**
     * The terminal takes this size as the next read() returns its bytes: after the UI drew and before it handles what it read, the way
     * a click made just after a resize and before the repaint arrives (a script closure calls it, the next item is the input).
     */
    public function resizeOnRead(int $columns, int $rows): void
    {
        $this->resizeOnRead = [$columns, $rows];
    }

    /** Runs inside every following suspend(), before its closure (a test can call interrupt() from there or from code inside $fn). */
    public function onSuspend(?\Closure $hook): void
    {
        $this->onSuspend = $hook;
    }

    /** Ctrl+C while suspended: calls the $onInterrupt given to the running suspend(). */
    public function interrupt(): void
    {
        if (! $this->suspended) {
            throw new \LogicException('FakeTty::interrupt() works only inside suspend().');
        }

        if (! $this->interruptible) {
            throw new \LogicException('FakeTty::interrupt() on a terminal without signals: Ctrl+C would have ended PHP.');
        }

        $this->interruptedLine = true;

        if ($this->onInterrupt !== null) {
            ($this->onInterrupt)();
        }
    }

    /** The input is gone (end of file, SIGTERM, SIGHUP), from a script closure or the onSuspend() hook. */
    public function close(): void
    {
        $this->closed = true;
    }

    public function start(): void
    {
        $this->started = true;
    }

    public function mouse(bool $on): void
    {
        $this->mouse = $on;
        $this->mouseSwitches[] = $on;
    }

    /** Whether mouse reporting is switched on (as the last mouse() call left it). */
    public function mouseOn(): bool
    {
        return $this->mouse;
    }

    /** @return list<bool> every mouse() call, in order */
    public function mouseSwitches(): array
    {
        return $this->mouseSwitches;
    }

    public function stop(): void
    {
        $this->started = false;
    }

    public function suspend(\Closure $fn, ?\Closure $onInterrupt = null): mixed
    {
        $this->suspends++;
        $this->suspended = true;
        $this->onInterrupt = $onInterrupt;

        try {
            if ($this->onSuspend !== null) {
                ($this->onSuspend)($this);
            }

            return $fn();
        } finally {
            $this->suspended = false;
            $this->onInterrupt = null;
            $this->invalidate();
        }
    }

    public function interruptible(): bool
    {
        return $this->interruptible;
    }

    public function cooked(): void
    {
        if ($this->suspended) {
            $this->cookeds++;
        }
    }

    /**
     * Takes script items until a string (the line; any string counts) or the end of the script (closed input, as PosixTty does on
     * end of file); null items are skipped, closures run (one may call interrupt(), which ends the wait like Ctrl+C).
     */
    public function readLine(?string $prompt = null): void
    {
        if (! $this->suspended) {
            throw new \LogicException('FakeTty::readLine() works only inside suspend().');
        }

        $this->interruptedLine = false;

        if ($prompt !== null) {
            $this->print($prompt);
        }

        while ($this->script !== []) {
            $item = array_shift($this->script);

            if (is_string($item)) {
                $this->lines++;

                return;
            }

            if ($item instanceof \Closure) {
                $item($this);

                if ($this->interruptedLine) {
                    return;
                }
            }
        }

        $this->closed = true;
    }

    public function size(): array
    {
        return [$this->columns, $this->rows];
    }

    public function read(float $timeout): ?string
    {
        if ($this->script === []) {
            $this->emptyReads++;

            if ($this->emptyReads > $this->idleReads + 100) {
                throw new \LogicException('FakeTty script exhausted: the UI keeps reading after closed() turned true.');
            }

            if ($this->emptyReads >= $this->idleReads) {
                $this->closed = true;
            }

            return null;
        }

        $this->emptyReads = 0;
        $item = array_shift($this->script);

        if ($item instanceof \Closure) {
            $item($this);

            return null;
        }

        if ($item !== null && $this->resizeOnRead !== null) {
            [$this->columns, $this->rows] = $this->resizeOnRead;
            $this->resizeOnRead = null;
        }

        return $item;
    }

    public function draw(Frame $frame): void
    {
        if (! $this->started || $this->suspended) {
            throw new \LogicException('FakeTty::draw() outside the TUI mode.');
        }

        $this->frames[] = clone $frame;
    }

    public function invalidate(): void
    {
        $this->invalidations++;
    }

    public function print(string $text): void
    {
        if ($this->started && ! $this->suspended) {
            throw new \LogicException('FakeTty::print() on the TUI screen; print only inside suspend() or after stop().');
        }

        $this->printed .= $text;
    }

    public function closed(): bool
    {
        return $this->closed;
    }

    public function started(): bool
    {
        return $this->started;
    }

    /** @return list<Frame> every frame drawn, in order (copies, later changes to a frame object do not show) */
    public function frames(): array
    {
        return $this->frames;
    }

    /** @return list<string> the rows of the last frame drawn */
    public function screen(): array
    {
        return $this->frames === [] ? [] : end($this->frames)->lines();
    }

    /** The text of every frame drawn, frames separated by an empty line; for "this never appeared on screen" assertions. */
    public function transcript(): string
    {
        return implode("\n\n", array_map(static fn (Frame $f): string => implode("\n", $f->lines()), $this->frames));
    }

    /** Everything passed to print(). */
    public function printed(): string
    {
        return $this->printed;
    }

    public function suspends(): int
    {
        return $this->suspends;
    }

    public function invalidations(): int
    {
        return $this->invalidations;
    }

    /** How many times cooked() ran inside suspend(). */
    public function cookeds(): int
    {
        return $this->cookeds;
    }

    /** How many lines readLine() took. */
    public function lines(): int
    {
        return $this->lines;
    }
}
