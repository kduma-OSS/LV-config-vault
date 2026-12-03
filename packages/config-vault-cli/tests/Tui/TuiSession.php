<?php

declare(strict_types=1);

namespace Tests\Tui;

use App\Editor\ChangeSet;
use App\Editor\SavePlan;
use App\Editor\SaveResult;
use App\Editor\SaveWatch;
use App\Tui\PendingChanges;
use App\Tui\Screen;
use App\Tui\SignAction;
use App\Tui\TuiEditor;
use KDuma\ConfigVault\Vault;

/**
 * The real TuiEditor on a FakeTty and a temporary vault, driven by a key script: queue keys with keys(), then run(). Every item is
 * one read of the terminal (so single keys are typed one by one, as a person does); arrays are spread. When the script runs out the
 * FakeTty reports the input as closed, so a script that does not quit ends with exit code 1.
 */
final class TuiSession
{
    public readonly FakeTty $tty;

    public readonly Screen $screen;

    public readonly TuiEditor $editor;

    public readonly Clock $clock;

    /** @var list<array{0: string, 1: string, 2: ?string}> [column, name, environment] of every call of the reveal closure */
    public array $reveals = [];

    public ?int $exit = null;

    /**
     * @param  ?\Closure(SavePlan, array<string, ?string>, ChangeSet): (SaveResult|list<string>)  $persist  default: SavePlan::save()
     * @param  bool|\Closure(Screen): (\Closure(string, string, ?string, bool): void)  $reveal  true: a reveal closure that only records its
     *                                                                                          calls; a closure: makes the real one (e.g. SecretReveal::reveal(...)) for this screen; calls are recorded either way
     * @param  ?\Closure(Screen): SignAction  $sign  makes the sign action for this screen (null: signing is off)
     * @param  bool  $interruptible  whether the FakeTty has signals (Ctrl+C inside suspend() reaches the code)
     */
    public function __construct(
        public readonly string $dir,
        ?\Closure $persist = null,
        bool|\Closure $reveal = false,
        int $columns = 120,
        int $rows = 30,
        bool $interruptible = true,
        bool $mouse = false,
        ?\Closure $sign = null,
        ?\Closure $betweenLoads = null,
    ) {
        $this->clock = new Clock;
        $this->tty = new FakeTty([], $columns, $rows, interruptible: $interruptible);
        $this->tty->start();
        $this->screen = new Screen($this->tty, ($this->clock)(...));

        if ($mouse) {
            $this->screen->setMouse(true);
        }

        $real = $reveal instanceof \Closure ? $reveal($this->screen) : null;
        $this->editor = new TuiEditor(
            $this->screen,
            new Vault($dir),
            $persist ?? static fn (SavePlan $plan, array $etags, ChangeSet $set, ?SaveWatch $watch = null): SaveResult => $plan->save($etags, $set, $watch),
            $reveal !== false ? function (string $column, string $name, ?string $env, bool $disabled = false) use ($real): void {
                $this->reveals[] = [$column, $name, $env];

                if ($real !== null) {
                    $real($column, $name, $env, $disabled);
                }
            } : null,
            $sign?->__invoke($this->screen),
            $betweenLoads,
        );
    }

    /** @param  string|null|\Closure|list<string|null|\Closure>  ...$items */
    public function keys(string|\Closure|array|null ...$items): self
    {
        foreach ($items as $item) {
            is_array($item) ? $this->tty->type(...$item) : $this->tty->type($item);
        }

        return $this;
    }

    public function run(): int
    {
        return $this->exit = $this->editor->run();
    }

    /**
     * Keys that put the cursor on a cell: "/", the name typed into the finder and the name chosen among the matches (counted from
     * the first one, in the order of the matrix as it is when the script is written), then the column by moving from the first one.
     *
     * @return list<string|null>
     */
    public function at(string $name, string $column): array
    {
        $model = $this->editor->model();
        $ids = array_map(static fn ($c): string => $c->id, $model->nav->columns($model->matrix));
        $index = array_search($column, $ids, true);
        $matches = array_values(array_filter($model->nav->names($model->matrix, $model->queue), static fn (string $n): bool => mb_stripos($n, $name, 0, 'UTF-8') !== false));
        $match = array_search($name, $matches, true);

        if ($index === false || $match === false) {
            throw new \LogicException($name.' in '.$column.' is not shown.');
        }

        return ['/', ...self::chars($name), Browser::HOME, ...array_fill(0, $match, Browser::DOWN), Browser::ENTER, Browser::HOME, ...array_fill(0, $index, 'l')];
    }

    /**
     * The entries of the picker in a snapshot, in order; the selected one starts with "› ".
     *
     * @return list<string>
     */
    public static function entries(?string $snap): array
    {
        preg_match_all('/^\s*│ ([› ]) (\S.*?)\s*│$/mu', (string) $snap, $m, PREG_SET_ORDER);

        return array_map(static fn (array $e): string => ($e[1] === '›' ? '› ' : '').$e[2], $m);
    }

    /**
     * Keys that choose an entry of the open picker: its label (or a part of it) typed into the filter, then Enter.
     *
     * @return list<string>
     */
    public static function choose(string $label): array
    {
        return [...self::chars($label), Browser::ENTER];
    }

    /** @return list<string> one item per character */
    public static function chars(string $text): array
    {
        return mb_str_split($text, 1, 'UTF-8');
    }

    /** Yes in a confirmation (No is the default). */
    public const array YES = [Browser::DOWN, Browser::ENTER];

    /** Submits a comment field. */
    public const string CTRL_S = "\x13";

    /** Clears a one-line field. */
    public const string CTRL_U = "\x15";

    /** A script step that stores the screen at that moment in $into (as text, trailing blanks removed). */
    public function snap(?string &$into): \Closure
    {
        return function () use (&$into): void {
            $into = $this->screen();
        };
    }

    /**
     * A script step that waits (real time, one tick of the editor per ~20 ms) until the screen shows $text, for work that runs in the
     * background (an unlock job); fails with the screen after $seconds.
     *
     * @return \Closure(FakeTty): void
     */
    public static function waitFor(string $text, float $seconds = 10.0): \Closure
    {
        $deadline = null;
        $step = null;
        $step = static function (FakeTty $tty) use ($text, $seconds, &$deadline, &$step): void {
            $deadline ??= microtime(true) + $seconds;
            $screen = implode("\n", $tty->screen());

            if (str_contains($screen, $text)) {
                return;
            }

            if (microtime(true) > $deadline) {
                throw new \LogicException(sprintf("Timed out waiting for %s on the screen:\n%s", json_encode($text), $screen));
            }

            usleep(20_000);
            $tty->prepend($step);
        };

        return $step;
    }

    /** A script step that runs $fn with this session (look at the queue mid-session, change a file behind the editor's back). */
    public function step(\Closure $fn): \Closure
    {
        return fn () => $fn($this);
    }

    /** The last frame as text, trailing blanks removed. */
    public function screen(): string
    {
        return implode("\n", array_map(rtrim(...), $this->tty->screen()));
    }

    public function queue(): PendingChanges
    {
        return $this->editor->model()->queue;
    }

    public function file(string $name): string
    {
        return (string) file_get_contents($this->dir.'/'.$name);
    }

    /** @return list<string> the texts of the end messages */
    public function messages(): array
    {
        return array_map(static fn (array $m): string => $m['text'], $this->editor->messages());
    }

    /**
     * Keys that open the cell panel on a cell.
     *
     * @return list<string|null>
     */
    public function open(string $name, string $column): array
    {
        return [...$this->at($name, $column), Browser::ENTER];
    }

    /** The action keys of the matrix, as typed. */
    public const string QUIT = 'q';

    public const string SAVE = 's';

    public const string ADD = 'a';

    public const string UNDO = 'u';

    public const string DISCARD = 'D';

    public const string SECTIONS = 'S';

    public const string SIGN = 'V';
}
