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
        $description = $this->layoutDescription($name) ?? $this->row($name)?->descriptionHint;

        return OutputSafe::clean(mb_scrub($description ?? '', 'UTF-8'), ' ', false);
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

    /** The right part of the footer: the queue and the filter. */
    public function footer(): string
    {
        $count = $this->queue->count();

        $layout = $this->matrix->layout();

        return (($layout['stale'] ?? []) === [] ? '' : count($layout['stale']).' stale layout entries · ')
            .(($layout['reason'] ?? null) === null ? '' : 'Layout read-only · ')
            .($count === 0 ? 'No pending changes' : $count.' pending change(s)')
            .($this->nav->missingIn !== null ? ' · missing in '.$this->nav->missingIn : '')
            .($this->nav->shownAll ? '' : ' · default + '.$this->nav->shownEnv);
    }
}
