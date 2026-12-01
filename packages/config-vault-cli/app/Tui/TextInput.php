<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * A one-line field in a box (Screen::text() and Screen::secret()). The buffer is a list of characters so the cursor moves over
 * UTF-8 characters, not bytes. Masked, the frame only ever gets one "•" per character, and the buffer is blanked when the field
 * closes. A paste may end with one line break (dropped); one with a line break inside is refused, a value is one line; so is one with control characters (tab included). An optional
 * note is drawn above the field. A click on the field moves the cursor before the character under it (after the last one past
 * the end); the wheel does nothing. Mouse events never insert anything. While the mouse is on the box has the buttons [ OK ] (Enter)
 * and [ Cancel ] (Esc: the buffer is blanked as by the key) under the field; they never change what is drawn of the value.
 *
 * @internal
 */
final class TextInput implements MouseView
{
    private const string MASK = '•';

    /** @var list<string> */
    private array $chars;

    private int $cursor;

    /** First character shown when the value is wider than the field. */
    private int $offset = 0;

    private ?string $error = null;

    /** @var array{0: int, 1: int, 2: int} [row, first column of the text, its width] of the field at the last draw */
    private array $field = [0, 0, 0];

    private readonly Buttons $buttons;

    /** @param  ?\Closure(string): ?string  $validate */
    public function __construct(
        private readonly string $label,
        #[\SensitiveParameter] string $default = '',
        private readonly ?\Closure $validate = null,
        private readonly ?string $hint = null,
        private readonly bool $masked = false,
        private readonly ?string $note = null,
    ) {
        $this->buttons = new Buttons;
        $this->chars = mb_str_split($default, 1, 'UTF-8');
        $this->cursor = count($this->chars);
    }

    public function draw(Frame $frame, int $rows): void
    {
        // the field row and the row under it (error or hint) always stay visible, and so do the buttons under them
        $buttonRow = $frame->mouse ? 1 : 0;
        $note = Box::clipNote(Box::lines($this->note ?? ''), $rows, 2 + $buttonRow);
        $noteRows = count($note) + ($note === [] ? 0 : 1);
        $widest = max([0, ...array_map(Text::width(...), $note)]);
        [$top, $left, $width, $height] = Box::draw($frame, $rows, max(60, Text::width($this->label) + 8, $widest + 4), 4 + $noteRows + $buttonRow, $this->label);

        foreach ($note as $i => $line) {
            $frame->put($top + $i, $left, Text::clip($line, $width));
        }

        $this->buttons->row($frame, $top + $height - 1, $left, $width, ['OK' => Key::ENTER, 'Cancel' => Key::ESC]);
        $this->drawField($frame, $top + $noteRows, $left, $width);
    }

    /**
     * The field row ("> value", masked when so) at $top / $left, $width columns wide, and the error or hint in the row under it, with the
     * cursor; for a view that puts the field into a box of its own (App\Tui\UnlockView).
     */
    public function drawField(Frame $frame, int $top, int $left, int $width): void
    {
        $field = max(1, $width - 2);
        $widths = array_map(fn (string $c): int => $this->masked ? 1 : Text::width($c), $this->chars);

        if ($this->cursor < $this->offset) {
            $this->offset = $this->cursor;
        }

        // the width from the offset to the cursor as a running sum: a long paste must not make this quadratic
        $before = array_sum(array_slice($widths, $this->offset, $this->cursor - $this->offset));

        while ($this->offset < $this->cursor && $before > $field - 1) {
            $before -= $widths[$this->offset++];
        }

        $shown = array_slice($this->chars, $this->offset);
        $this->field = [$top, $left + 2, $field];
        $frame->put($top, $left, '>', Style::CYAN);
        $frame->put($top, $left + 2, $this->masked ? str_repeat(self::MASK, count($shown)) : implode('', $shown));

        if ($this->offset > 0) {
            $frame->put($top, $left + 1, '…', Style::DIM);
        }

        if ($this->error !== null) {
            $frame->put($top + 1, $left, $this->error, Style::RED);
        } elseif ($this->hint !== null) {
            $frame->put($top + 1, $left, $this->hint, Style::DIM);
        }

        $frame->setCursor($top, $left + 2 + $before);
    }

    public function handle(Key $key, Screen $screen): ?Done
    {
        if ($key->is(Key::ESC, Key::ctrl('c'))) {
            $this->wipe();

            throw new TuiCancelled;
        }

        if ($key->is(Key::ENTER)) {
            $value = implode('', $this->chars);
            $this->error = $this->validate !== null ? ($this->validate)($value) : null;

            if ($this->error !== null) {
                return null;
            }

            $this->wipe();

            return new Done($value);
        }

        $count = count($this->chars);
        $this->error = null;

        match (true) {
            $key->is(Key::LEFT) => $this->cursor = max(0, $this->cursor - 1),
            $key->is(Key::RIGHT) => $this->cursor = min($count, $this->cursor + 1),
            $key->is(Key::HOME, Key::ctrl('a')) => $this->cursor = 0,
            $key->is(Key::END, Key::ctrl('e')) => $this->cursor = $count,
            $key->is(Key::BACKSPACE) && $this->cursor > 0 => array_splice($this->chars, --$this->cursor, 1),
            $key->is(Key::DELETE) => array_splice($this->chars, $this->cursor, 1),
            $key->is(Key::ctrl('u')) => $this->clearToStart(),
            $key->is(Key::CHAR) => $this->insert($key->text),
            $key->is(Key::PASTE) => $this->paste($key->text),
            default => null,
        };

        return null;
    }

    public function mouse(Mouse $event, Screen $screen): ?Done
    {
        $button = $this->buttons->hit($event);

        if ($button !== null) {
            return $this->handle($button, $screen);
        }

        [$row, $x, $width] = $this->field;

        if (! $event->click() || ! $event->in($row, $x, $width, 1)) {
            return null;
        }

        // the offset is the one of the last draw (it changes only there), so the characters are where the click saw them
        $column = $event->x - $x;
        $at = $this->offset;

        for ($n = count($this->chars), $sum = 0; $at < $n; $at++) {
            $sum += $this->masked ? 1 : Text::width($this->chars[$at]);

            if ($sum > $column) {
                break;
            }
        }

        $this->cursor = min($at, count($this->chars));

        return null;
    }

    public function hints(): string
    {
        return 'Enter accept  Esc back';
    }

    public function mouseHints(): string
    {
        return 'Enter accept  Esc back  click move';
    }

    public function takesText(): bool
    {
        return true;
    }

    private function clearToStart(): void
    {
        array_splice($this->chars, 0, $this->cursor);
        $this->cursor = 0;
    }

    private function paste(#[\SensitiveParameter] string $text): void
    {
        $text = str_ends_with($text, "\n") ? substr($text, 0, -1) : $text;

        if (str_contains($text, "\n")) {
            $this->error = 'Pasted text has a line break; paste one line.';

            return;
        }

        // a terminal escape or NUL in a value is an accident (or an attack) and would end up in the .env file; the message never echoes the text
        if (OutputSafe::clean($text, '', false) !== $text) {
            $this->error = 'Pasted text has control characters; not inserted.';

            return;
        }

        $this->insert($text);
    }

    private function insert(#[\SensitiveParameter] string $text): void
    {
        $chars = mb_str_split($text, 1, 'UTF-8');
        array_splice($this->chars, $this->cursor, 0, $chars);
        $this->cursor += count($chars);
    }

    /** Blanks the buffer as far as PHP allows (the strings themselves cannot be overwritten in place); also for a view that drops the field. */
    public function wipe(): void
    {
        foreach (array_keys($this->chars) as $i) {
            $this->chars[$i] = '';
        }

        $this->chars = [];
        $this->cursor = $this->offset = 0;
    }
}
