<?php

declare(strict_types=1);

namespace App\Tui;

use App\Editor\Change;
use App\Matrix\CellState;
use App\Matrix\MatrixCell;

/**
 * Geometry of the matrix for one frame: a sticky name column and header, fixed-width data columns, and the part of the grid that is
 * visible, scrolled just enough to keep the cursor cell whole. Also the cell texts, which decide what may appear on screen at all:
 * an encrypted value only ever shows its key id and fingerprint.
 *
 * Per row: name column and a space, then per data column "│ " + text + " ".
 *
 * @internal
 */
final readonly class MatrixLayout
{
    /** Rows above the data (header, rule) and below it (cell info line). */
    public const int CHROME = 3;

    private function __construct(
        public int $nameWidth,
        public int $descriptionWidth,
        public int $cellWidth,
        /** First data column shown. */
        public int $left,
        /** Data columns shown whole (the next one may show in part at the right edge). */
        public int $columns,
        /** First display row (section headers included) shown. */
        public int $top,
        /** Display rows that fit. */
        public int $rows,
    ) {}

    /**
     * @param  int  $longestName  display width of the longest variable name
     * @param  int  $longestCell  display width of the longest header or cell text of the shown columns
     * @param  int  $top  first row shown last time (scrolling is kept stable, not re-centred)
     * @param  bool  $headerAbove  the row above the cursor is its section header, keep it in view too
     */
    public static function fit(int $width, int $height, int $longestName, int $longestCell, int $columnCount, int $rowCount, int $cursorRow, int $cursorColumn, int $top, int $left, bool $headerAbove = false, bool $descriptionBelow = false, bool $hasDescriptions = true): self
    {
        $nameWidth = min(28, max(8, $longestName));
        $descriptionWidth = $width >= 80 && $hasDescriptions ? 23 : 0;
        $space = $width - $nameWidth - $descriptionWidth - 1;
        $cellWidth = max(12, min(24, $longestCell, intdiv($space, max(1, $columnCount)) - 3));
        $cellWidth = max(4, min($cellWidth, $space - 3));
        $columns = max(1, min($columnCount, intdiv($space, $cellWidth + 3)));
        $rows = max(1, $height - self::CHROME - (int) $descriptionBelow);

        return new self(
            $nameWidth,
            $descriptionWidth,
            $cellWidth,
            self::follow($left, $cursorColumn, $columns, $columnCount),
            $columns,
            self::follow($top, $cursorRow, $rows, $rowCount, $headerAbove && $rows > 1),
            $rows,
        );
    }

    /** Screen column where data column $index starts (its "│"). */
    public function x(int $index): int
    {
        return $this->nameWidth + $this->descriptionWidth + 1 + ($index - $this->left) * ($this->cellWidth + 3);
    }

    /**
     * The text of a cell as the matrix shows it, at most $width display columns: a queued change first (" *" appended, a queued
     * secret is never shown), then the stored value. "0", "" ("(empty)") and a missing value (blank) stay apart.
     *
     * @param  ?array<string, string|null>  $pending  the queued set/remove of the cell
     */
    public static function cellText(?MatrixCell $cell, ?array $pending, bool $commentPending, int $width): string
    {
        if ($pending !== null) {
            $text = match (true) {
                $pending['op'] === Change::REMOVE => 'x removed',
                ($pending['mode'] ?? null) === Change::SECRET => "\u{1F512} new secret",
                ($pending['value'] ?? '') === '' => '(empty)',
                default => (string) $pending['value'],
            };

            return Text::clip($text, max(1, $width - 2)).' *';
        }

        $mark = $commentPending ? ' *' : '';
        $text = match ($cell?->state) {
            CellState::Plain => $cell->binary ? '(not UTF-8)' : (($cell->value ?? '') === '' ? '(empty)' : $cell->value),
            CellState::Encrypted => "\u{1F512} ".$cell->kid.' '.$cell->fingerprint,
            CellState::Inherited => "\u{2191} ".$cell->inheritedFrom.($cell->binary ? ' (not UTF-8)' : ''),
            default => '',
        };

        if ($cell?->disabled !== null) {
            $text = '⊘'.($text === '' ? ' disabled' : ' '.$text);
        }

        return Text::clip($text, max(1, $width - strlen($mark))).$mark;
    }

    /** @param array<string, mixed> $disabled */
    public static function disabledText(array $disabled): string
    {
        if ($disabled['encrypted'] ?? false) {
            return '🔒 '.($disabled['kid'] ?? '').' '.($disabled['fingerprint'] ?? '');
        }

        return ($disabled['binary'] ?? false) ? '(not UTF-8)' : (($disabled['value'] ?? '') === '' ? '(empty)' : (string) $disabled['value']);
    }

    /** The first visible index after scrolling as little as possible to show $cursor (and the item before it with $leadIn). */
    private static function follow(int $first, int $cursor, int $visible, int $count, bool $leadIn = false): int
    {
        $want = $leadIn ? max(0, $cursor - 1) : $cursor;

        if ($want < $first) {
            $first = $want;
        }

        if ($cursor >= $first + $visible) {
            $first = $cursor - $visible + 1;
        }

        return max(0, min($first, $count - $visible));
    }
}
