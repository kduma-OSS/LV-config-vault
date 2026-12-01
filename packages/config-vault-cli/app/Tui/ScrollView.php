<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * Read-only lines in a box (Screen::show()): a diff, the help, a message, later a revealed value. Scrolls both ways; Enter, Esc,
 * q and Ctrl+C close it, which is not a cancel (the caller just continues); the result is true only for Enter, so a review can
 * tell "go on" from "back". The wheel scrolls (three lines, sideways eight columns); clicks do nothing, except on the buttons that
 * the box has at its bottom while the mouse is on: each stands for a key (by default [ Close ] for Enter; the caller names them).
 *
 * @internal
 */
final class ScrollView implements MouseView
{
    private int $top = 0;

    /** Display columns scrolled to the right. */
    private int $left = 0;

    private int $page = 1;

    private readonly Buttons $buttons;

    /**
     * @param  list<string>  $lines
     * @param  array<int, int>  $styles  line index => Style flags
     * @param  array<string, string>  $buttonKeys  label => Key name of the buttons
     */
    public function __construct(
        private readonly string $title,
        private readonly array $lines,
        private readonly ?string $hint = null,
        private readonly array $styles = [],
        private readonly array $buttonKeys = ['Close' => Key::ENTER],
    ) {
        $this->buttons = new Buttons;
    }

    public function draw(Frame $frame, int $rows): void
    {
        $count = count($this->lines);
        $widest = max([0, ...array_map(Text::width(...), $this->lines)]);
        $hintRow = $this->hint !== null ? 1 : 0;
        $buttonRow = $frame->mouse && $this->buttonKeys !== [] ? 1 : 0;
        $chrome = 2 + $hintRow + $buttonRow;
        [$top, $left, $width, $height] = Box::draw($frame, $rows, max(40, $widest + 4, Text::width($this->title) + 8), $count + $chrome, $this->title);
        $this->page = max(1, $height - $hintRow - $buttonRow);
        $this->top = max(0, min($this->top, $count - $this->page));
        $this->left = max(0, min($this->left, $widest - $width));

        foreach (array_slice($this->lines, $this->top, $this->page) as $i => $line) {
            $frame->put($top + $i, $left, Text::clip($this->left === 0 ? $line : self::skip($line, $this->left), $width), $this->styles[$this->top + $i] ?? Style::PLAIN);
        }

        if ($this->hint !== null) {
            $frame->put($top + $height - 1 - $buttonRow, $left, $this->hint, Style::DIM);
        }

        $this->buttons->row($frame, $top + $height - 1, $left, $width, $buttonRow === 1 ? $this->buttonKeys : []);

        if ($count > $this->page) {
            $position = ' '.($this->top + 1).'-'.min($count, $this->top + $this->page).' of '.$count.' ';
            $frame->put($top + $height, $left + $width - Text::width($position), $position, Style::DIM);
        }
    }

    public function handle(Key $key, Screen $screen): ?Done
    {
        if ($key->is(Key::ENTER, Key::ESC, Key::ctrl('c')) || $key->isChar('q')) {
            return new Done($key->is(Key::ENTER));
        }

        match (true) {
            $key->is(Key::UP) || $key->isChar('k') => $this->top--,
            $key->is(Key::DOWN) || $key->isChar('j') => $this->top++,
            $key->is(Key::PAGE_UP) => $this->top -= $this->page,
            $key->is(Key::PAGE_DOWN) || $key->isChar(' ') => $this->top += $this->page,
            $key->is(Key::HOME) || $key->isChar('g') => $this->top = 0,
            $key->is(Key::END) || $key->isChar('G') => $this->top = PHP_INT_MAX >> 1,
            $key->is(Key::LEFT) || $key->isChar('h') => $this->left = max(0, $this->left - 8),
            $key->is(Key::RIGHT) || $key->isChar('l') => $this->left += 8,
            default => null,
        };

        // clamped to the content at the next draw
        $this->top = max(0, $this->top);

        return null;
    }

    public function mouse(Mouse $event, Screen $screen): ?Done
    {
        $button = $this->buttons->hit($event);

        if ($button !== null) {
            return $this->handle($button, $screen);
        }

        // clamped to the content at the next draw
        $this->top = max(0, $this->top + 3 * $event->vertical());
        $this->left = max(0, $this->left + 8 * $event->sideways());

        return null;
    }

    public function hints(): string
    {
        return '↑↓ PgUp PgDn scroll  Enter close';
    }

    public function mouseHints(): string
    {
        return '↑↓ PgUp PgDn wheel scroll  Enter close';
    }

    public function takesText(): bool
    {
        return false;
    }

    /** The line without its first $columns display columns. */
    private static function skip(string $line, int $columns): string
    {
        $chars = mb_str_split(mb_scrub($line, 'UTF-8'), 1, 'UTF-8');
        $skipped = 0;

        while ($chars !== [] && $skipped < $columns) {
            $skipped += Text::width(array_shift($chars));
        }

        return implode('', $chars);
    }
}
