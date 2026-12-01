<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * The real terminal on STDIN/STDOUT (the descriptors TuiCommand::interactive() checks), driven with stty and VT escape sequences.
 * Not `stty raw`: output post-processing stays on. pcntl is optional; without it there is no SIGWINCH (size() is polled at most
 * once a second), an external SIGINT/SIGTERM ends PHP the default way and Ctrl+C during suspend() ends PHP too.
 *
 * @internal
 */
final class PosixTty implements Tty
{
    private const array MODE = ['-icanon', '-echo', '-isig', '-ixon', '-iexten', '-icrnl', 'min', '1', 'time', '0'];

    /** Alternate screen, cursor hidden, bracketed paste on, autowrap off (a full last row must not scroll the screen). */
    private const string ENTER = "\e[?1049h\e[?25l\e[?2004h\e[?7l";

    /** Mouse reporting: button presses and releases, wheel included (1000), in the SGR encoding (1006). No motion tracking. */
    private const string MOUSE_ON = "\e[?1000h\e[?1006h";

    private const string MOUSE_OFF = "\e[?1006l\e[?1000l";

    /**
     * The one way out, shared by stop(), suspend(), the shutdown function: mouse reporting off (always, a terminal left reporting
     * clicks is unusable), paste off, cursor shown, attributes reset, autowrap on, normal screen.
     */
    private const string LEAVE = self::MOUSE_OFF."\e[?2004l\e[?25h\e[0m\e[?7h\e[?1049l";

    private const float DRAIN_SECONDS = 0.05;

    private readonly bool $pcntl;

    /** `stty -g` taken by start(); always the one restored. */
    private ?string $saved = null;

    private bool $started = false;

    private bool $suspended = false;

    /** Whether mouse reporting is wanted while in the TUI mode. */
    private bool $mouse = false;

    /** The input is gone or SIGTERM / SIGHUP arrived: what closed() reports. Writing still works, the leave sequence must get out. */
    private bool $closed = false;

    /** A write failed: the output is gone, nothing more is written. Kept apart from $closed so a signal does not skip the leave sequence. */
    private bool $outputGone = false;

    private bool $shutdownRegistered = false;

    private ?Frame $previous = null;

    /** @var ?array{0: int, 1: int} */
    private ?array $size = null;

    private float $sizeAt = 0.0;

    private bool $resized = true;

    private bool $interrupted = false;

    private ?\Closure $onInterrupt = null;

    private ?bool $asyncSignals = null;

    /** @var array<int, mixed> handlers that were installed before start() */
    private array $previousHandlers = [];

    /** @param  bool  $signals  false forces the path without pcntl (tests); true uses pcntl when the extension is loaded */
    public function __construct(bool $signals = true)
    {
        $this->pcntl = $signals && function_exists('pcntl_signal') && function_exists('pcntl_async_signals') && function_exists('pcntl_signal_get_handler');
    }

    /** Whether this platform can run the TUI: not native Windows, proc_open available and `stty -g` works on STDIN. */
    public static function supported(): bool
    {
        return PHP_OS_FAMILY !== 'Windows' && function_exists('proc_open') && self::stty(['-g']) !== null;
    }

    public function start(): void
    {
        if ($this->started) {
            return;
        }

        $saved = self::stty(['-g']);

        if ($saved === null || trim($saved) === '') {
            throw new \RuntimeException('Cannot read the terminal settings (stty -g failed).');
        }

        $this->saved = trim($saved);

        if (! $this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function(function (): void {
                if ($this->started) {
                    $this->leave();
                }
            });
        }

        $this->started = true;
        $this->closed = false;
        $this->outputGone = false;
        $this->installSignals();
        $this->enter();
    }

    public function mouse(bool $on): void
    {
        $this->mouse = $on;

        if ($this->started && ! $this->suspended) {
            $this->write($on ? self::MOUSE_ON : self::MOUSE_OFF);
        }
    }

    public function stop(): void
    {
        if (! $this->started) {
            return;
        }

        $this->started = false;
        $this->leave();
        $this->restoreSignals();
    }

    public function suspend(\Closure $fn, ?\Closure $onInterrupt = null): mixed
    {
        if (! $this->started || $this->suspended) {
            return $fn();
        }

        // keys typed ahead must not reach the child that reads /dev/tty: dropped while the TUI mode still makes them readable (in the
        // cooked mode a half-typed line stays out of reach until Enter, and would then be handed to the child)
        $this->leave(true);
        $this->suspended = true;
        $this->onInterrupt = $onInterrupt;

        try {
            return $fn();
        } finally {
            $this->onInterrupt = null;
            $this->suspended = false;
            // again: a child killed while it had echo off (or worse) does not get to keep it
            self::stty([$this->saved]);
            self::stty(self::MODE);
            $this->drain();
            $this->interrupted = false;
            $this->write(self::ENTER.($this->mouse ? self::MOUSE_ON : ''));
            $this->previous = null;
        }
    }

    public function interruptible(): bool
    {
        return $this->pcntl;
    }

    public function cooked(): void
    {
        if ($this->suspended && $this->saved !== null) {
            self::stty([$this->saved]);
        }
    }

    public function readLine(?string $prompt = null): void
    {
        if (! $this->suspended) {
            return;
        }

        $this->interrupted = false;

        // complete lines typed while a child ran are not the answer to the question about to be asked
        for ($i = 0; $i < 100 && $this->waitLine(0.0); $i++) {
            if (! $this->takeLine()) {
                return;
            }
        }

        if ($prompt !== null) {
            $this->print($prompt);
        }

        while (! $this->closed() && ! $this->takeInterrupt()) {
            if ($this->waitLine(0.1)) {
                $this->takeLine();

                return;
            }
        }
    }

    /** Whether STDIN has something to read within $timeout seconds (in the cooked mode: a complete line or the end of the input). */
    private function waitLine(float $timeout): bool
    {
        $read = [STDIN];
        $write = $except = null;
        $seconds = (int) $timeout;

        return @stream_select($read, $write, $except, $seconds, (int) (($timeout - $seconds) * 1e6)) === 1;
    }

    /** Reads one line; false (and closed() true) when the input is gone. */
    private function takeLine(): bool
    {
        $line = @fgets(STDIN);

        if ($line === false && feof(STDIN)) {
            $this->closed = true;

            return false;
        }

        return true;
    }

    public function size(): array
    {
        $now = hrtime(true) / 1e9;
        $stale = $this->pcntl ? $this->resized : $now - $this->sizeAt >= 1.0;

        if ($this->size === null || $stale) {
            $this->resized = false;
            $this->sizeAt = $now;
            $this->size = self::querySize();
        }

        return $this->size;
    }

    public function read(float $timeout): ?string
    {
        if ($this->closed()) {
            return null;
        }

        if ($this->takeInterrupt()) {
            return "\x03";
        }

        $read = [STDIN];
        $write = $except = null;
        $seconds = (int) max(0.0, $timeout);
        $ready = @stream_select($read, $write, $except, $seconds, (int) ((max(0.0, $timeout) - $seconds) * 1e6));

        if ($ready === false || $ready === 0) {
            // false: a signal interrupted the wait, a quiet tick (or the SIGINT that interrupted it)
            return $this->takeInterrupt() ? "\x03" : null;
        }

        $bytes = @fread(STDIN, 8192);

        if ($bytes === false || ($bytes === '' && feof(STDIN))) {
            $this->closed = true;

            return null;
        }

        return $bytes === '' ? null : $bytes;
    }

    public function draw(Frame $frame): void
    {
        $this->write($frame->diff($this->previous));
        $this->previous = $frame;
    }

    public function invalidate(): void
    {
        $this->previous = null;
    }

    public function print(string $text): void
    {
        $this->write($text);
    }

    public function closed(): bool
    {
        return $this->closed || $this->outputGone;
    }

    /**
     * Whether SIGINT arrived in the TUI mode since the last read(); the handler sets the flag at any time.
     *
     * @phpstan-impure
     */
    private function takeInterrupt(): bool
    {
        $interrupted = $this->interrupted;
        $this->interrupted = false;

        return $interrupted;
    }

    private function enter(): void
    {
        self::stty(self::MODE);
        $this->write(self::ENTER.($this->mouse ? self::MOUSE_ON : ''));
        $this->previous = null;
    }

    /** The one leave sequence; the stty string is always the one saved by start(). $drain: input still queued is thrown away before it. */
    private function leave(bool $drain = false): void
    {
        $this->write(self::LEAVE);

        if ($drain) {
            $this->drain();
        }

        if ($this->saved !== null) {
            self::stty([$this->saved]);
        }
    }

    /** Throws away keys typed while suspended (~50 ms of reads that do not block), so they do not trigger actions on return. */
    private function drain(): void
    {
        $deadline = hrtime(true) / 1e9 + self::DRAIN_SECONDS;

        while (($left = $deadline - hrtime(true) / 1e9) > 0) {
            $read = [STDIN];
            $write = $except = null;

            if (@stream_select($read, $write, $except, 0, (int) ($left * 1e6)) !== 1) {
                continue;
            }

            $bytes = @fread(STDIN, 8192);

            if ($bytes === false || ($bytes === '' && feof(STDIN))) {
                $this->closed = true;

                return;
            }
        }
    }

    private function write(string $bytes): void
    {
        while ($bytes !== '' && ! $this->outputGone) {
            $written = @fwrite(STDOUT, $bytes);

            if ($written === false || $written === 0) {
                $this->outputGone = true;

                return;
            }

            $bytes = substr($bytes, $written);
        }
    }

    private function installSignals(): void
    {
        if (! $this->pcntl) {
            return;
        }

        $this->asyncSignals = pcntl_async_signals(true);
        $this->previousHandlers = [];
        $handlers = [
            SIGWINCH => function (): void {
                $this->resized = true;
            },
            SIGINT => function (): void {
                // while suspended the flag only ends a readLine(); suspend() clears it when it returns
                $this->interrupted = true;

                if ($this->suspended && $this->onInterrupt !== null) {
                    ($this->onInterrupt)();
                }
            },
            SIGTERM => function (): void {
                $this->closed = true;
            },
            SIGHUP => function (): void {
                $this->closed = true;
            },
        ];

        foreach ($handlers as $signal => $handler) {
            $this->previousHandlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, $handler);
        }
    }

    private function restoreSignals(): void
    {
        if (! $this->pcntl || $this->asyncSignals === null) {
            return;
        }

        foreach ($this->previousHandlers as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }

        pcntl_async_signals($this->asyncSignals);
        $this->previousHandlers = [];
        $this->asyncSignals = null;
    }

    /** @return array{0: int, 1: int} */
    private static function querySize(): array
    {
        $out = self::stty(['size']);

        if ($out !== null && preg_match('/^(\d+)\s+(\d+)/', trim($out), $m) === 1 && (int) $m[1] > 0 && (int) $m[2] > 0) {
            return [(int) $m[2], (int) $m[1]];
        }

        return [80, 24];
    }

    /**
     * Runs stty with the terminal (this process's STDIN) as its standard input; never through a shell.
     *
     * @param  list<?string>  $arguments
     * @return ?string standard output, null when stty failed
     */
    private static function stty(array $arguments): ?string
    {
        if (in_array(null, $arguments, true)) {
            return null;
        }

        $process = @proc_open(['stty', ...$arguments], [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            return null;
        }

        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 && $out !== false ? $out : null;
    }
}
