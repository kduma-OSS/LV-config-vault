<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * A minimal multi-line field for comments (Screen::textarea()): Enter starts a new line, Ctrl+S or Ctrl+D submits, the arrows,
 * Home/End, Backspace/Delete edit, the view scrolls with the cursor. No wrapping: a long line scrolls sideways. Pastes keep their
 * line breaks and are refused with any other control character. An optional note is drawn above the text. A click on the text
 * moves the cursor there (past the end of a line: to its end; below the last line: nowhere), the wheel moves it three lines. While
 * the mouse is on the box has the buttons [ Save ] (Ctrl+S) and [ Cancel ] (Esc) at the bottom.
 *
 * @internal
 */
final class TextArea implements MouseView
{
    /** @var list<list<string>> one list of characters per line */
    private array $lines;

    private int $row;

    private int $col;

    private int $top = 0;

    /** First character shown of every line when the cursor is far right. */
    private int $offset = 0;

    private int $page = 1;

    private ?string $error = null;

    /** @var array{0: int, 1: int, 2: int, 3: int} [top row, left column, width, text rows] at the last draw */
    private array $area = [0, 0, 0, 0];

    private readonly Buttons $buttons;

    /** @param  ?\Closure(string): ?string  $validate */
    public function __construct(
        private readonly string $label,
        string $default = '',
        private readonly ?\Closure $validate = null,
        private readonly ?string $hint = null,
        private readonly ?string $note = null,
    ) {
        $this->buttons = new Buttons;
        $this->lines = array_map(static fn (string $l): array => mb_str_split($l, 1, 'UTF-8'), explode("\n", str_replace(["\r\n", "\r"], "\n", $default)));
        $this->row = count($this->lines) - 1;
        $this->col = count($this->lines[$this->row]);
    }

    public function draw(Frame $frame, int $rows): void
    {
        $count = count($this->lines);
        // two text rows, the hint row and the buttons always stay visible
        $buttonRow = $frame->mouse ? 1 : 0;
        $note = Box::clipNote(Box::lines($this->note ?? ''), $rows, 3 + $buttonRow);
        $noteRows = count($note) + ($note === [] ? 0 : 1);
        $widest = max([0, ...array_map(Text::width(...), $note)]);
        [$top, $left, $width, $height] = Box::draw($frame, $rows, max(72, $widest + 4), max(6, min(14, $count + 4)) + $noteRows + $buttonRow, $this->label, 'line '.($this->row + 1).'/'.$count);
        $this->buttons->row($frame, $top + $height - 1, $left, $width, ['Save' => Key::ctrl('s'), 'Cancel' => Key::ESC]);

        foreach ($note as $i => $line) {
            $frame->put($top + $i, $left, Text::clip($line, $width));
        }

        $top += $noteRows;
        $height = max(2, $height - $noteRows - $buttonRow);
        $this->page = max(1, $height - 1);

        if ($this->row < $this->top) {
            $this->top = $this->row;
        } elseif ($this->row >= $this->top + $this->page) {
            $this->top = $this->row - $this->page + 1;
        }

        $widths = array_map(Text::width(...), $this->lines[$this->row]);

        if ($this->col < $this->offset) {
            $this->offset = $this->col;
        }

        $before = array_sum(array_slice($widths, $this->offset, $this->col - $this->offset));

        while ($this->offset < $this->col && $before > $width - 1) {
            $before -= $widths[$this->offset++];
        }

        $this->area = [$top, $left, $width, $this->page];

        foreach (array_slice($this->lines, $this->top, $this->page) as $i => $chars) {
            $frame->put($top + $i, $left, implode('', array_slice($chars, $this->offset)));
        }

        if ($this->error !== null) {
            $frame->put($top + $height - 1, $left, $this->error, Style::RED);
        } elseif ($this->hint !== null) {
            $frame->put($top + $height - 1, $left, $this->hint, Style::DIM);
        }

        $frame->setCursor($top + $this->row - $this->top, $left + $before);
    }

    public function handle(Key $key, Screen $screen): ?Done
    {
        if ($key->is(Key::ESC, Key::ctrl('c'))) {
            throw new TuiCancelled;
        }

        if ($key->is(Key::ctrl('s'), Key::ctrl('d'))) {
            $value = implode("\n", array_map(static fn (array $chars): string => implode('', $chars), $this->lines));
            $this->error = $this->validate !== null ? ($this->validate)($value) : null;

            return $this->error === null ? new Done($value) : null;
        }

        $this->error = null;
        $last = count($this->lines) - 1;

        match (true) {
            $key->is(Key::UP) => $this->moveTo($this->row - 1),
            $key->is(Key::DOWN) => $this->moveTo($this->row + 1),
            $key->is(Key::PAGE_UP) => $this->moveTo($this->row - $this->page),
            $key->is(Key::PAGE_DOWN) => $this->moveTo($this->row + $this->page),
            $key->is(Key::LEFT) && $this->col > 0 => $this->col--,
            $key->is(Key::LEFT) && $this->row > 0 => $this->moveTo($this->row - 1, PHP_INT_MAX),
            $key->is(Key::RIGHT) && $this->col < count($this->lines[$this->row]) => $this->col++,
            $key->is(Key::RIGHT) && $this->row < $last => $this->moveTo($this->row + 1, 0),
            $key->is(Key::HOME, Key::ctrl('a')) => $this->col = 0,
            $key->is(Key::END, Key::ctrl('e')) => $this->col = count($this->lines[$this->row]),
            $key->is(Key::ENTER) => $this->insert("\n"),
            $key->is(Key::BACKSPACE) => $this->backspace(),
            $key->is(Key::DELETE) => $this->delete(),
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

        if ($event->vertical() !== 0) {
            $this->moveTo($this->row + 3 * $event->vertical());

            return null;
        }

        [$top, $left, $width, $rows] = $this->area;
        $row = $this->top + $event->y - $top;

        if (! $event->click() || ! $event->in($top, $left, $width, $rows) || ! isset($this->lines[$row])) {
            return null;
        }

        // top and offset are the ones of the last draw: they change only there
        $chars = $this->lines[$row];
        $at = min($this->offset, count($chars));

        for ($n = count($chars), $sum = 0; $at < $n; $at++) {
            $sum += Text::width($chars[$at]);

            if ($sum > $event->x - $left) {
                break;
            }
        }

        $this->row = $row;
        $this->col = $at;

        return null;
    }

    public function hints(): string
    {
        return 'Enter new line  Ctrl+S save  Esc back';
    }

    public function mouseHints(): string
    {
        return 'Enter new line  Ctrl+S save  Esc back  click move';
    }

    public function takesText(): bool
    {
        return true;
    }

    private function moveTo(int $row, ?int $col = null): void
    {
        $this->row = max(0, min($row, count($this->lines) - 1));
        $this->col = min($col ?? $this->col, count($this->lines[$this->row]));
    }

    /** Line breaks are fine in a comment and a tab becomes a space (as CommentText::normalise() does); any other control character is refused whole. */
    private function paste(string $text): void
    {
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text);

        if (OutputSafe::clean($text) !== $text) {
            $this->error = 'Pasted text has control characters; not inserted.';

            return;
        }

        $this->insert($text);
    }

    private function insert(string $text): void
    {
        $parts = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        $line = $this->lines[$this->row];
        $tail = array_slice($line, $this->col);
        $new = [];

        foreach ($parts as $i => $part) {
            $chars = mb_str_split($part, 1, 'UTF-8');
            $new[] = $i === 0 ? [...array_slice($line, 0, $this->col), ...$chars] : $chars;
        }

        $lastPart = count($new) - 1;
        $this->col = count($new[$lastPart]);
        $new[$lastPart] = [...$new[$lastPart], ...$tail];
        array_splice($this->lines, $this->row, 1, $new);
        $this->row += $lastPart;
    }

    private function backspace(): void
    {
        if ($this->col > 0) {
            array_splice($this->lines[$this->row], --$this->col, 1);
        } elseif ($this->row > 0) {
            $this->col = count($this->lines[$this->row - 1]);
            $this->lines[$this->row - 1] = [...$this->lines[$this->row - 1], ...$this->lines[$this->row]];
            array_splice($this->lines, $this->row--, 1);
        }
    }

    private function delete(): void
    {
        if ($this->col < count($this->lines[$this->row])) {
            array_splice($this->lines[$this->row], $this->col, 1);
        } elseif ($this->row < count($this->lines) - 1) {
            $this->lines[$this->row] = [...$this->lines[$this->row], ...$this->lines[$this->row + 1]];
            array_splice($this->lines, $this->row + 1, 1);
        }
    }
}
