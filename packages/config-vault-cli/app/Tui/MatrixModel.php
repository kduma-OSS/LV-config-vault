<?php

declare(strict_types=1);

namespace App\Tui;

use App\Matrix\Matrix;
use App\Matrix\MatrixCell;
use App\Matrix\MatrixRow;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * What MatrixView shows: the current matrix, the queue and the navigation. The controller owns it and changes it between runs
 * (enqueue, replace() after a save or a conflict); the view reads it on every draw, so nothing has to be pushed into the view.
 *
 * @internal
 */
final class MatrixModel
{
    /** @var array<string, MatrixRow> names of the matrix rows (PHP may turn the keys into ints; only isset() is used) */
    private array $rows = [];

    /** @var ?\Closure(): ?string the signing part of the footer (null: nothing to say), set when signing is on */
    private ?\Closure $signing = null;

    public function __construct(
        public private(set) Matrix $matrix,
        public readonly PendingChanges $queue = new PendingChanges,
        public readonly Navigation $nav = new Navigation,
    ) {
        $this->replace($matrix);
    }

    /** A freshly built matrix (after a save or a conflict); the queue and the cursor are kept where they still make sense. */
    public function replace(Matrix $matrix): void
    {
        $this->matrix = $matrix;
        $this->rows = [];

        foreach ($matrix->rows() as $row) {
            $this->rows[$row->name] = $row;
        }

        $this->reconcile();
    }

    public function reconcile(): void
    {
        $this->nav->reconcile($this->matrix, $this->queue);
    }

    /** The stored cell; null for a name only the queue knows. */
    public function cell(string $name, string $column): ?MatrixCell
    {
        return isset($this->rows[$name]) ? $this->matrix->cell($name, $column) : null;
    }

    public function row(string $name): ?MatrixRow
    {
        return $this->rows[$name] ?? null;
    }

    public function description(string $name): string
    {
        // several lines (a shared description may have them) are shown on one line
        return OutputSafe::clean(mb_scrub(str_replace("\n", ' ', $this->layoutDescription($name) ?? ''), 'UTF-8'), ' ', false);
    }

    public function hasDescription(string $name): bool
    {
        return $this->layoutDescription($name) !== null;
    }

    private function layoutDescription(string $name): ?string
    {
        $position = $this->queue->positions($this->matrix)[$name] ?? null;

        return $position !== null ? $position['description'] : $this->row($name)?->description;
    }

    /** The text of a cell as the matrix shows it, at most $width display columns (see MatrixLayout::cellText()). */
    public function cellText(string $name, string $column, int $width): string
    {
        $operation = $this->queue->disabledOperation($column, $name);
        if ($operation !== null) {
            return Text::clip($operation.' *', $width);
        }

        return MatrixLayout::cellText($this->cell($name, $column), $this->queue->pending($column, $name), $this->queue->pendingComment($column, $name) !== null, $width);
    }

    /** Whether the cell shows a queued change (value, removal or comment). */
    public function isPending(string $name, string $column): bool
    {
        return $this->queue->pending($column, $name) !== null || $this->queue->pendingComment($column, $name) !== null || $this->queue->disabledOperation($column, $name) !== null;
    }

    /** Where the footer takes its "unsigned: dev, prod" part from (SignAction::footer(...)). */
    public function showSigning(\Closure $signing): void
    {
        $this->signing = $signing;
    }

    /** Whether something needs signing (the Sign button is shown). */
    public function needsSigning(): bool
    {
        return $this->signing !== null && ($this->signing)() !== null;
    }

    /** The right part of the footer: the structure state, the queue and the filter. */
    public function footer(): string
    {
        $count = $this->queue->count();

        $layout = $this->matrix->layout();
        $drift = count($layout['drift'] ?? []);
        $reason = $layout['reason'] ?? null;

        // a read-only structure names its file (the whole reason is in the Structure menu); else the number of warnings
        $structure = match (true) {
            is_string($reason) => ' · Structure read-only: '.OutputSafe::clean(mb_scrub(explode(':', $reason)[0], 'UTF-8'), ' ', false),
            $drift > 0 => ' · '.$drift.' structure warning(s)',
            default => '',
        };

        $unsigned = $this->signing === null ? null : ($this->signing)();

        return ($unsigned !== null ? $unsigned.' · ' : '')
            .($count === 0 ? 'No pending changes' : $count.' pending change(s)')
            .$structure
            .($this->nav->missingIn !== null ? ' · missing in '.$this->nav->missingIn : '')
            .($this->nav->shownAll ? '' : ' · default + '.$this->nav->shownEnv);
    }
}
