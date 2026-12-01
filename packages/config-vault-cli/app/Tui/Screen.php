<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;

/**
 * The full-screen UI: a stack of views drawn bottom to top into one frame, a status line and a footer, and the one loop that reads
 * the terminal. Everything that waits for the user waits in pump(): it ticks (at least every ~100 ms, with or without keys), notices
 * a resize, turns a closed input into InputClosed and decodes keys. Controller code is sequential: run() a view and get its result;
 * the modal helpers (pick, text, secret, textarea, confirm, show) are run() with a ready-made view and throw TuiCancelled on Esc or
 * Ctrl+C (step back), like the Laravel Prompts calls they replace. The terminal mode itself (Tty::start/stop) belongs to the caller.
 *
 * Layout from Tty::size() at every draw: rows 0 .. h-3 for the views, h-2 the status line, h-1 the footer (left: hints of the top
 * view, right: what the footer closure of the base view returns). Below 40x10 only "Terminal too small" is drawn.
 *
 * Mouse (setMouse(), Tty::mouse()): reports are decoded always and dropped while the mouse is off, so they are never typed. While it
 * is on, left presses and the wheel go to the top view if it is a MouseView (see there), in the frame cells it drew with; releases,
 * other buttons, reports over the status line or the footer (but for a click on a footer button, below), and reports read before a
 * pending repaint after a resize are dropped.
 * Two left presses on the same cell within DOUBLE_CLICK seconds (by the injectable clock), the second from a later read, make the
 * second one a double click.
 *
 * Buttons (App\Tui\Buttons, only while the mouse is on): a modal draws its own (Frame::$mouse) and maps a click on one to its key; a
 * base view that implements FooterButtons gets a row of buttons in the footer instead of its hints, laid out and hit-tested here, a
 * click on one is handled as its key by the view. Only a left press that is the only input of its read works a button (Mouse::$lone,
 * stamped in guard()).
 *
 * @internal
 */
final class Screen
{
    public const string INFO = 'info';

    public const string WARNING = 'warning';

    public const string ERROR = 'error';

    public const int MIN_WIDTH = 40;

    public const int MIN_HEIGHT = 10;

    /** Seconds one read() waits: the tick interval when nothing is typed. */
    private const float TICK = 0.1;

    /** After input arrived: how long to wait for the rest of an escape sequence before KeyDecoder::flush() makes a lone ESC the Esc key. */
    private const float FOLLOW_UP = 0.04;

    /** Seconds within which a second left press on the same cell is a double click. */
    public const float DOUBLE_CLICK = 0.4;

    /**
     * Keys that may repeat within one read outside a text field (key repeat over a slow link), besides a character: the ones that
     * only move, and Backspace (it shortens a list's filter); never one that chooses, confirms or steps back.
     */
    private const array REPEATABLE = [Key::UP, Key::DOWN, Key::LEFT, Key::RIGHT, Key::PAGE_UP, Key::PAGE_DOWN, Key::HOME, Key::END, Key::BACKSPACE];

    private const array STATUS_STYLES = [self::INFO => Style::CYAN, self::WARNING => Style::YELLOW | Style::BOLD, self::ERROR => Style::RED | Style::BOLD];

    private readonly KeyDecoder $decoder;

    /** @var list<View> bottom first */
    private array $stack = [];

    /** @var list<Key> decoded from the last read and not handled yet */
    private array $keys = [];

    /** @var array<int, \Closure(self): void> */
    private array $ticks = [];

    private int $tickId = 0;

    /** @var ?\Closure(): string */
    private ?\Closure $footer = null;

    /** @var ?array{0: string, 1: string} [message, level] */
    private ?array $status = null;

    private bool $dirty = true;

    /** @var ?array{0: int, 1: int} */
    private ?array $drawnSize = null;

    private bool $flushDue = false;

    private ?Done $finishing = null;

    private int $presses = 0;

    /** Number of the last read() that returned bytes; stamps the mouse events decoded from it (Mouse::$read). */
    private int $reads = 0;

    private bool $mouse = false;

    /** Rows that belong to the views at the last draw (the status line may cover some of the bottom ones). */
    private int $viewRows = 0;

    /** The buttons of the footer at the last draw, and the view they belong to. */
    private readonly Buttons $footerButtons;

    private ?View $footerOwner = null;

    /** @var ?array{0: int, 1: int, 2: float, 3: int} [x, y, time, read] of the last left press that was not a double click */
    private ?array $lastPress = null;

    /** @var \Closure(): float seconds, for double clicks */
    private readonly \Closure $clock;

    /** @param  ?\Closure(): float  $clock  seconds on a monotonic clock (tests pass a controlled one) */
    public function __construct(
        private readonly Tty $tty,
        ?\Closure $clock = null,
    ) {
        $this->decoder = new KeyDecoder;
        $this->footerButtons = new Buttons;
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    /** Turns mouse reporting on or off (the terminal and what this screen accepts) and repaints the footer hints. */
    public function setMouse(bool $on): void
    {
        $this->mouse = $on;
        $this->lastPress = null;
        $this->tty->mouse($on);
        $this->dirty = true;
    }

    public function mouseOn(): bool
    {
        return $this->mouse;
    }

    public function tty(): Tty
    {
        return $this->tty;
    }

    /**
     * The view at the bottom of the stack (the matrix) and the text for the right part of the footer. It stays on the stack between
     * runs, so whatever the controller opens after run($base) returned is drawn over it.
     *
     * @param  ?\Closure(): string  $footer
     */
    public function setBase(View $view, ?\Closure $footer = null): void
    {
        if ($this->stack === []) {
            $this->stack[] = $view;
        } else {
            $this->stack[0] = $view;
        }

        $this->footer = $footer;
        $this->dirty = true;
    }

    /**
     * Runs a view until its handle() returns a Done and returns that value. A view that is already on top of the stack (the base
     * view) is resumed and stays there; any other view is pushed and removed again when it finishes, is cancelled or the input closes.
     *
     * @throws TuiCancelled when the view steps back
     * @throws InputClosed
     */
    public function run(View $view): mixed
    {
        $resumed = $this->stack !== [] && $this->stack[array_key_last($this->stack)] === $view;

        if (! $resumed) {
            $this->stack[] = $view;
        }

        $this->dirty = true;

        try {
            return $this->pump();
        } finally {
            if (! $resumed && ($at = array_search($view, $this->stack, true)) !== false) {
                array_splice($this->stack, $at, 1);
            }

            // keys read together with the one that ended the view were meant for it: "value\rq" pasted into a field must not quit
            $this->keys = [];
            $this->dirty = true;
        }
    }

    /** Ends the innermost run() as if its view had returned new Done($value); meant for tick callbacks (e.g. the key TTL closing a revealed value). */
    public function finish(mixed $value = null): void
    {
        $this->finishing = new Done($value);
    }

    /**
     * Calls $fn with this screen on every pass of the pump (at least every ~100 ms, also when no key arrives).
     *
     * @param  \Closure(self): void  $fn
     * @return \Closure(): void removes the callback again
     */
    public function onTick(\Closure $fn): \Closure
    {
        $id = $this->tickId++;
        $this->ticks[$id] = $fn;

        return function () use ($id): void {
            unset($this->ticks[$id]);
        };
    }

    /** A message in the status line until the next key press or the next message. */
    public function status(string $message, string $level = self::INFO): void
    {
        $this->status = [$message, $level];
        $this->dirty = true;
    }

    /** How many keys have reached a view so far: a controller can tell "only this key" from "this key after others" (double Ctrl+C). */
    public function presses(): int
    {
        return $this->presses;
    }

    /**
     * Whether a key is on its way: decoded and not handled yet, or bytes held back by the decoder (a lone ESC waits ~40 ms to be the
     * Esc key). A tick callback that is about to end the run by its own news (a job that finished) asks, so that a key typed just
     * before wins.
     */
    public function inputPending(): bool
    {
        return $this->keys !== [] || $this->decoder->pending();
    }

    /** Asks for a repaint on the next pass (state changed outside a key press, e.g. in a tick callback). */
    public function redraw(): void
    {
        $this->dirty = true;
    }

    /**
     * A list of options; returns the key of the chosen one. Typing narrows the list (case-insensitive, by label).
     *
     * $deliberate: the entry selected when the list opens is not chosen by its [ Choose ] button until an entry was selected by hand
     * (a click, a key), for a list whose first entry undoes or reveals something: that must not come from a single click.
     *
     * @param  array<int|string, string>  $options  key => label; keys come back as strings
     *
     * @throws TuiCancelled
     */
    public function pick(string $title, array $options, ?string $default = null, ?string $note = null, bool $deliberate = false): string
    {
        return (string) $this->run(new ListPicker($title, $options, $default, $note, deliberate: $deliberate));
    }

    /**
     * One line of text. $validate returns an error message to show under the field (which stays open) or null to accept; $note is
     * shown above the field (e.g. the current value when it cannot be edited in place).
     *
     * @param  ?\Closure(string): ?string  $validate
     *
     * @throws TuiCancelled
     */
    public function text(string $label, string $default = '', ?\Closure $validate = null, ?string $hint = null, ?string $note = null): string
    {
        return (string) $this->run(new TextInput($label, $default, $validate, $hint, note: $note));
    }

    /**
     * Like text(), masked: the typed value is never drawn (not even its characters in a frame), and the field's buffer is blanked
     * when it closes.
     *
     * @param  ?\Closure(string): ?string  $validate
     *
     * @throws TuiCancelled
     */
    public function secret(string $label, ?\Closure $validate = null, ?string $hint = null): string
    {
        return (string) $this->run(new TextInput($label, '', $validate, $hint, masked: true));
    }

    /**
     * Several lines of text (comments): Enter starts a new line, Ctrl+S or Ctrl+D submits. $note is shown above the text.
     *
     * @param  ?\Closure(string): ?string  $validate
     *
     * @throws TuiCancelled
     */
    public function textarea(string $label, string $default = '', ?\Closure $validate = null, ?string $hint = null, ?string $note = null): string
    {
        return (string) $this->run(new TextArea($label, $default, $validate, $hint, $note));
    }

    /**
     * A yes/no question as a two-entry list chosen with the arrows and Enter: no single key answers it, so a stray paste cannot.
     *
     * @throws TuiCancelled
     */
    public function confirm(string $question, bool $default = false): bool
    {
        return $this->run(new ListPicker($question, ['no' => 'No', 'yes' => 'Yes'], $default ? 'yes' : 'no', filterable: false)) === 'yes';
    }

    /**
     * Read-only text in a scrollable box (diff, help, messages, a revealed value). Closing it (Enter, Esc, q, Ctrl+C) is not a cancel;
     * the result tells Enter (true: go on, e.g. to the save question) from the other ways out (false: back). While the mouse is on,
     * $buttons are drawn at the bottom of the box, each standing for a key (a caller that tells Enter from Esc names both).
     *
     * @param  list<string>|string  $lines
     * @param  array<int, int>  $styles  line index => Style flags (e.g. a diff's added and removed lines)
     * @param  array<string, string>  $buttons  label => Key name, e.g. ['Save…' => Key::ENTER, 'Back' => Key::ESC]
     */
    public function show(string $title, array|string $lines, ?string $hint = null, array $styles = [], array $buttons = ['Close' => Key::ENTER]): bool
    {
        return $this->run(new ScrollView($title, is_string($lines) ? Box::lines($lines) : $lines, $hint, $styles, $buttons)) === true;
    }

    private function pump(): mixed
    {
        while (true) {
            if ($this->tty->closed()) {
                throw new InputClosed;
            }

            foreach ($this->ticks as $tick) {
                $tick($this);
            }

            if ($this->finishing !== null) {
                [$done, $this->finishing] = [$this->finishing, null];

                return $done->value;
            }

            if ($this->tty->size() !== $this->drawnSize) {
                $this->dirty = true;
            }

            if ($this->keys !== []) {
                $done = $this->dispatch(array_shift($this->keys));

                if ($done !== null) {
                    return $done->value;
                }

                continue;
            }

            if ($this->dirty) {
                $this->draw();
            }

            $bytes = $this->tty->read($this->flushDue ? self::FOLLOW_UP : self::TICK);

            if ($bytes === null) {
                if ($this->flushDue) {
                    $this->keys = $this->decoder->flush();
                    // an open paste is flushed again and again: ~1 s of silence ends it (the end marker may never come)
                    $this->flushDue = $this->decoder->pasting();
                }

                continue;
            }

            $this->flushDue = true;
            $this->reads++;
            $this->keys = $this->guard($this->decoder->feed($bytes));
        }
    }

    /**
     * Outside a text field, typed characters are hotkeys. A terminal without bracketed paste delivers pasted text as ordinary
     * keys, and a paste that breaks out of bracketed paste does too, so outside a text field a read of two or more keys is taken for
     * a paste (no one types two keys within one read) and dropped whole, unless it is one key repeated (REPEATABLE: an arrow,
     * PgUp/PgDn, Home/End, Backspace) or one character repeated ("jjj", Down Down Down: key repeat over a laggy link arrives in one
     * read). Two different keys ("abc", "y\r", Down + Enter) never pass, and neither does a read with Enter, Esc, Tab or a Ctrl key
     * together with any other key, itself included: Down + Enter must not answer "Discard?" with Yes, Enter + Enter must
     * not open a panel and choose in it. A text field takes every read as it comes (a typed burst, "value\r"). Bracketed pastes
     * are dropped in dispatch().
     *
     * Mouse reports are not keys here: while the mouse is off they are dropped first; otherwise the test above looks only at the
     * other keys of the read, so a click or a stream of wheel reports never makes a read look like a paste, and keys with a click in
     * the same read pass as they would alone. When the other keys are dropped as a paste, the mouse reports of that read go with
     * them (a read that looks pasted is not trusted to click either). Above a base view (a modal is open: a picker, a confirm) a read with
     * more than one left press is dropped the same way: a paste that broke out of bracketed paste, or any paste on a terminal without it,
     * must not answer a question by "clicking" it twice.
     *
     * A read that holds one left press and nothing else but mouse releases (a click as a person makes it) stamps the press as lone
     * (Mouse::$lone): only such a press works a button.
     *
     * @param  list<Key>  $keys
     * @return list<Key>
     */
    private function guard(array $keys): array
    {
        if (! $this->mouse) {
            $keys = array_values(array_filter($keys, static fn (Key $key): bool => $key->name !== Key::MOUSE));
        }

        $presses = array_filter($keys, static fn (Key $key): bool => $key->mouse?->click() === true);
        $others = array_filter($keys, static fn (Key $key): bool => $key->mouse === null || ! $key->mouse->click() && $key->mouse->kind !== Mouse::RELEASE);

        if (count($presses) === 1 && $others === []) {
            return array_map(static fn (Key $key): Key => $key->mouse?->click() === true ? new Key(Key::MOUSE, '', $key->mouse->alone()) : $key, $keys);
        }

        if (count($presses) > 1 && count($this->stack) > 1) {
            $keys = array_values(array_filter($keys, static fn (Key $key): bool => $key->name !== Key::MOUSE));
        }

        $typed = array_values(array_filter($keys, static fn (Key $key): bool => $key->name !== Key::MOUSE));

        if (count($typed) < 2 || $this->top()?->takesText()) {
            return $keys;
        }

        // only a repeat of one key that moves or is a character: never Enter, Esc, Tab, a Ctrl key or two different keys
        $first = $typed[0];
        $repeated = (in_array($first->name, self::REPEATABLE, true) || $first->name === Key::CHAR)
            && array_filter($typed, static fn (Key $key): bool => $key->name !== $first->name || $key->text !== $first->text) === [];

        return $repeated ? $keys : [];
    }

    private function dispatch(Key $key): ?Done
    {
        $top = $this->top();

        if ($top === null || $key->name === Key::PASTE && ! $top->takesText()) {
            return null;
        }

        if ($key->name === Key::MOUSE) {
            return $key->mouse === null ? null : $this->dispatchMouse($key->mouse, $top);
        }

        $this->lastPress = null;

        $this->status = null;
        $this->dirty = true;

        // too small to see anything: only the ways out work
        if ($this->tooSmall() && ! ($key->is(Key::ctrl('c'), Key::ESC) || $key->isChar('q') && ! $top->takesText())) {
            return null;
        }

        $this->presses++;

        return $top->handle($key, $this);
    }

    private function dispatchMouse(Mouse $event, View $top): ?Done
    {
        if (! $this->mouse || ! ($event->click() || $event->wheel()) || $this->tooSmall() || $this->tty->size() !== $this->drawnSize) {
            return null;
        }

        $event = $event->readIn($this->reads);
        $button = $top === $this->footerOwner ? $this->footerButtons->hit($event) : null;

        if ($button !== null) {
            $this->lastPress = null;
            $this->status = null;
            $this->dirty = true;
            $this->presses++;

            return $top->handle($button, $this);
        }

        if ($event->y >= $this->viewRows) {
            return null;
        }

        if ($event->click()) {
            $now = ($this->clock)();
            $last = $this->lastPress;

            // two presses of one read are a paste, not a double click: opening needs presses from two reads
            if ($last !== null && $last[3] !== $this->reads && $last[0] === $event->x && $last[1] === $event->y && $now - $last[2] <= self::DOUBLE_CLICK) {
                $event = $event->doubled();
                $this->lastPress = null;
            } else {
                $this->lastPress = [$event->x, $event->y, $now, $this->reads];
            }
        }

        if (! $top instanceof MouseView) {
            return null;
        }

        $this->status = null;
        $this->dirty = true;
        $this->presses++;

        return $top->mouse($event, $this);
    }

    private function draw(): void
    {
        [$width, $height] = $this->drawnSize = $this->tty->size();
        $this->dirty = false;
        $frame = new Frame($width, $height, $this->mouse);
        $this->footerButtons->clear();
        $this->footerOwner = null;

        if ($this->tooSmall()) {
            $message = sprintf('Terminal too small (need %dx%d)', self::MIN_WIDTH, self::MIN_HEIGHT);
            $frame->put(intdiv($height, 2), max(0, intdiv($width - strlen($message), 2)), $message, Style::BOLD);
            $this->tty->draw($frame);

            return;
        }

        foreach ($this->stack as $view) {
            $view->draw($frame, $height - 2);
        }

        $this->viewRows = $height - 2;

        if ($this->status !== null) {
            // a long message (a save conflict) takes up to three rows, growing upwards over the views
            $lines = self::wrap($this->status[0], $width - 2, 3);
            $this->viewRows = $height - 1 - count($lines);

            foreach ($lines as $i => $line) {
                $y = $height - 1 - count($lines) + $i;
                $frame->put($y, 0, str_repeat(' ', $width));
                $frame->put($y, 1, $line, self::STATUS_STYLES[$this->status[1]] ?? Style::PLAIN);
            }
        }

        $right = $this->footer !== null ? Text::clip(($this->footer)(), intdiv($width, 2)) : '';
        $rightWidth = Text::width($right);
        $frame->put($height - 1, 0, str_repeat(' ', $width), Style::REVERSE);
        $top = $this->top();

        if ($this->mouse && $top instanceof FooterButtons) {
            $this->drawFooterButtons($frame, $height - 1, $width - $rightWidth - 3, $top);
        } else {
            $hints = $top instanceof MouseView && $this->mouse ? $top->mouseHints() : ($top?->hints() ?? '');
            $frame->put($height - 1, 1, Text::clip($hints, $width - $rightWidth - 3), Style::REVERSE);
        }

        if ($right !== '') {
            $frame->put($height - 1, $width - $rightWidth - 1, $right, Style::REVERSE);
        }

        $this->tty->draw($frame);
    }

    /**
     * The footer buttons of $view from column 1 of $row in at most $room columns: the ones of the lowest priorities that fit, in the
     * order the view gives them. The key is drawn out of the reverse bar (bold, plain), the label in it, so the buttons stand out
     * without colour; each "key label" pair is one button.
     */
    private function drawFooterButtons(Frame $frame, int $row, int $room, FooterButtons $view): void
    {
        $buttons = $view->footerButtons();
        $order = array_keys($buttons);
        usort($order, static fn (int $a, int $b): int => [$buttons[$a]['priority'], $a] <=> [$buttons[$b]['priority'], $b]);
        $shown = [];
        $used = 0;

        foreach ($order as $i) {
            $w = Text::width($buttons[$i]['key'].' '.$buttons[$i]['label']);

            if ($used + ($shown === [] ? 0 : 2) + $w <= $room) {
                $shown[$i] = true;
                $used += ($used === 0 ? 0 : 2) + $w;
            }
        }

        $x = 1;
        $this->footerOwner = $view;

        foreach ($buttons as $i => $button) {
            if (! isset($shown[$i])) {
                continue;
            }

            $keyWidth = Text::width($button['key']);
            $width = $keyWidth + 1 + Text::width($button['label']);
            $frame->put($row, $x, $button['key'], Style::BOLD);
            $frame->put($row, $x + $keyWidth + 1, $button['label'], Style::REVERSE);
            $this->footerButtons->add($row, $x, $width, $button['press']);
            $x += $width + 2;
        }
    }

    /**
     * Words of $text in lines of at most $width display columns, at most $max lines (the last one is clipped by Frame::put()).
     *
     * @return list<string>
     */
    private static function wrap(string $text, int $width, int $max): array
    {
        $lines = [''];

        foreach (explode(' ', $text) as $word) {
            $last = count($lines) - 1;
            $joined = $lines[$last] === '' ? $word : $lines[$last].' '.$word;

            if ($lines[$last] === '' || Text::width($joined) <= $width || $last === $max - 1) {
                $lines[$last] = $joined;
            } else {
                $lines[] = $word;
            }
        }

        return $lines;
    }

    private function tooSmall(): bool
    {
        [$width, $height] = $this->tty->size();

        return $width < self::MIN_WIDTH || $height < self::MIN_HEIGHT;
    }

    private function top(): ?View
    {
        return $this->stack === [] ? null : $this->stack[array_key_last($this->stack)];
    }
}
