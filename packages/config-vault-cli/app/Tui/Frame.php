<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * One screen as a fixed grid of cells. Views put() text at absolute positions; the terminal draws diff() against the previous frame.
 * Rows and columns are 0-based. A wide glyph takes its cell and a continuation cell (an empty string) right of it. $mouse tells the
 * views that the screen takes clicks: modals then draw their buttons (App\Tui\Buttons), which are not drawn while the mouse is off.
 *
 * @internal
 */
final class Frame
{
    /** @var list<list<array{0: string, 1: int}>> [character, style] per cell */
    private array $cells;

    /** @var ?array{0: int, 1: int} */
    private ?array $cursor = null;

    public function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly bool $mouse = false,
    ) {
        $this->cells = array_fill(0, max(0, $height), array_fill(0, max(0, $width), [' ', Style::PLAIN]));
    }

    /** Places text at an absolute position; it goes through Text::clip() and is cut at the right edge, so nothing unsafe reaches the screen. */
    public function put(int $row, int $col, string $text, int $style = Style::PLAIN): void
    {
        if ($row < 0 || $row >= $this->height || $col < 0 || $col >= $this->width) {
            return;
        }

        foreach (mb_str_split(Text::clip($text, $this->width - $col), 1, 'UTF-8') as $char) {
            $w = mb_strwidth($char, 'UTF-8');

            if ($w < 1) {
                continue;
            }

            $this->release($row, $col);

            if ($w > 1) {
                $this->release($row, $col + 1);
                $this->cells[$row][$col + 1] = ['', $style];
            }

            $this->cells[$row][$col] = [$char, $style];

            $col += $w;
        }
    }

    /** Shows the terminal cursor at this position (a text input); without a call the cursor stays hidden. */
    public function setCursor(int $row, int $col): void
    {
        $this->cursor = [max(0, min($row, $this->height - 1)), max(0, min($col, $this->width - 1))];
    }

    /** @return ?array{0: int, 1: int} [row, col] */
    public function cursor(): ?array
    {
        return $this->cursor;
    }

    /** @return list<string> every row as plain text, exactly $width display columns */
    public function lines(): array
    {
        return array_map(static fn (array $row): string => implode('', array_column($row, 0)), $this->cells);
    }

    /**
     * The bytes that turn $previous (what is on the screen) into this frame. Only changed rows are written; every row starts with an
     * absolute position and an erase to the end of the line, and every segment after a non-ASCII glyph is positioned again (CHA),
     * so a glyph the terminal measures differently damages one cell, not the rest of the row. Null or another size repaints all.
     */
    public function diff(?self $previous): string
    {
        $full = $previous === null || $previous->width !== $this->width || $previous->height !== $this->height;
        $out = $full ? "\e[?25l\e[0m\e[H\e[2J" : '';

        foreach ($this->cells as $r => $row) {
            if (! $full && $previous->cells[$r] === $row) {
                continue;
            }

            if ($out === '') {
                $out = "\e[?25l";
            }

            $out .= "\e[".($r + 1).";1H\e[0m\e[K".$this->row($row);
        }

        if ($out === '' && $previous?->cursor === $this->cursor) {
            return '';
        }

        return $out."\e[0m".($this->cursor === null ? "\e[?25l" : "\e[".($this->cursor[0] + 1).';'.($this->cursor[1] + 1)."H\e[?25h");
    }

    /** @param  list<array{0: string, 1: int}>  $row */
    private function row(array $row): string
    {
        $out = '';
        $style = Style::PLAIN;
        $positioned = false;

        foreach ($row as $c => [$char, $cellStyle]) {
            if ($char === '') {
                continue;
            }

            if ($char === ' ' && $cellStyle === Style::PLAIN) {
                // the erase already left a plain blank here
                $positioned = false;

                continue;
            }

            if (! $positioned) {
                $out .= "\e[".($c + 1).'G';
            }

            if ($cellStyle !== $style) {
                $out .= Style::sgr($cellStyle);
                $style = $cellStyle;
            }

            $out .= $char;
            $positioned = strlen($char) === 1;
        }

        return $out;
    }

    /** Before a cell is overwritten: the other half of a wide glyph it belongs to becomes a blank. */
    private function release(int $row, int $col): void
    {
        if ($col >= $this->width) {
            return;
        }

        if ($this->cells[$row][$col][0] === '' && $col > 0) {
            $this->cells[$row][$col - 1][0] = ' ';
        } elseif ($col + 1 < $this->width && $this->cells[$row][$col + 1][0] === '') {
            $this->cells[$row][$col + 1][0] = ' ';
        }
    }
}
