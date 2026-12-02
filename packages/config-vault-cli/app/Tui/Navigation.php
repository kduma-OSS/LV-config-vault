<?php

declare(strict_types=1);

namespace App\Tui;

use App\Matrix\Matrix;
use App\Matrix\MatrixColumn;

/**
 * Where the user is in the matrix and what is shown. The cursor is stored as identifiers (variable name, column id), never as
 * indexes, so a reload, a filter or a column change keeps the same cell when it still exists; reconcile() repairs it otherwise.
 * Identifiers are strings throughout: a name "123" or an environment "0" must never become an int key or a falsy test.
 *
 * @internal
 */
final class Navigation
{
    /** Variable of the cursor row; null when nothing is shown. */
    public ?string $name = null;

    /** Column id of the cursor; null when nothing is shown. */
    public ?string $column = null;

    /** Every column (the default), or only default plus $shownEnv and its variants. */
    public bool $shownAll = true;

    public string $shownEnv = '';

    /** Show only the variables missing in this column (null: no filter). */
    public ?string $missingIn = null;

    /** Positions of the cursor at the last reconcile or move: where to land when its row or column disappears. */
    private int $rowHint = 0;

    private int $columnHint = 0;

    /** @return list<MatrixColumn> */
    public function columns(Matrix $matrix): array
    {
        return array_values(array_filter(
            $matrix->columns(),
            fn (MatrixColumn $c): bool => $this->shownAll || $c->env === null || $c->env === $this->shownEnv,
        ));
    }

    /**
     * The rows to display: variables grouped by section (the matrix's section order, then sections only the queue knows), with a
     * header row per group when there is more than one group or the only one is a named section.
     *
     * Headings and separators of the stored structure show as header rows without a cursor stop ("heading": the title, "separator": a rule)
     * above the first variable of their run, while the variable is still where the stored structure has it.
     *
     * @return list<array{header: bool, name: string, subsection?: bool, note?: string, heading?: bool, separator?: bool}> a header's name is the section, "" for variables without one
     */
    public function rows(Matrix $matrix, PendingChanges $queue): array
    {
        $groups = [];
        $positions = $queue->positions($matrix);
        $subsections = [];
        $notes = self::notes($matrix);
        $marks = self::marks($matrix);

        foreach ($matrix->rows() as $row) {
            $subsections[$row->name] = $row->subsection;
        }

        foreach ($queue->names($matrix) as $name => $section) {
            $name = (string) $name;

            if ($this->missingIn !== null && ! $queue->isMissing($matrix, $name, $this->missingIn)) {
                continue;
            }

            $groups[$section ?? ''][] = $name;
        }

        $keys = array_map(strval(...), array_keys($groups));
        $ordered = [];

        foreach (['', ...$keys] as $section) {
            if (in_array($section, $keys, true) && ! in_array($section, $ordered, true)) {
                $ordered[] = $section;
            }
        }

        $rows = [];

        foreach ($ordered as $section) {
            if (count($groups) > 1 || $section !== '') {
                $rows[] = ['header' => true, 'name' => $section] + (isset($notes['S:'.$section]) ? ['note' => $notes['S:'.$section]] : []);
            }

            $previous = null;
            foreach ($groups[$section] as $name) {
                $subsection = isset($positions[$name]) ? $positions[$name]['subsection'] : ($subsections[$name] ?? null);
                if ($subsection !== null && $subsection !== $previous) {
                    $rows[] = ['header' => true, 'name' => $subsection, 'subsection' => true] + (isset($notes['U:'.$section."\0".$subsection]) ? ['note' => $notes['U:'.$section."\0".$subsection]] : []);
                }
                $previous = $subsection;

                foreach ($marks[$name] ?? [] as $mark) {
                    if ($mark['section'] === $section && $mark['subsection'] === $subsection) {
                        $rows[] = ['header' => true, 'name' => (string) $mark['heading']] + ($mark['heading'] === null ? ['separator' => true] : ['heading' => true]);
                    }
                }
                $rows[] = ['header' => false, 'name' => $name] + ($subsection === null ? [] : ['subsection' => true]);
            }
        }

        return $rows;
    }

    /**
     * The headings and separators of the stored structure by the first variable after them.
     *
     * @return array<string, list<array{section: string, subsection: ?string, heading: ?string}>> key => marks in front of it (heading null = separator)
     */
    private static function marks(Matrix $matrix): array
    {
        $marks = [];

        foreach ($matrix->layout()['document']['sections'] ?? [] as $section) {
            $groups = [[null, $section['items']]];

            foreach ($section['items'] as $item) {
                if (isset($item['group'])) {
                    $groups[] = [$item['group'], $item['items']];
                }
            }

            foreach ($groups as [$subsection, $items]) {
                $pending = [];

                foreach ($items as $item) {
                    if (isset($item['key'])) {
                        $marks[$item['key']] = $pending;
                        $pending = [];
                    } elseif (isset($item['heading']) || isset($item['separator'])) {
                        $pending[] = ['section' => $section['name'], 'subsection' => $subsection, 'heading' => $item['heading'] ?? null];
                    }
                }
            }
        }

        return array_filter($marks);
    }

    /**
     * The notes of the sections and subsections of the stored structure (shown read-only, as plain text).
     *
     * @return array<string, string> 'S:section' or 'U:section\0subsection' => note
     */
    private static function notes(Matrix $matrix): array
    {
        $notes = [];

        foreach ($matrix->layout()['document']['sections'] ?? [] as $section) {
            if (isset($section['note'])) {
                $notes['S:'.$section['name']] = $section['note'];
            }

            foreach ($section['items'] as $item) {
                if (isset($item['group'], $item['note'])) {
                    $notes['U:'.$section['name']."\0".$item['group']] = $item['note'];
                }
            }
        }

        return $notes;
    }

    /** @return list<string> the variables shown, in display order (header rows left out) */
    public function names(Matrix $matrix, PendingChanges $queue): array
    {
        $names = [];

        foreach ($this->rows($matrix, $queue) as $row) {
            if (! $row['header']) {
                $names[] = $row['name'];
            }
        }

        return $names;
    }

    /**
     * Keeps everything valid for this matrix and queue: a vanished environment shows all columns again, a vanished filter column
     * drops the filter, and the cursor stays on its cell, else lands on the nearest row/column, else (nothing shown) is cleared.
     */
    public function reconcile(Matrix $matrix, PendingChanges $queue): void
    {
        $ids = array_map(static fn (MatrixColumn $c): string => $c->id, $matrix->columns());

        if (! $this->shownAll && ! in_array($this->shownEnv, array_map(static fn (MatrixColumn $c): ?string => $c->env, $matrix->columns()), true)) {
            $this->shownAll = true;
            $this->shownEnv = '';
        }

        if ($this->missingIn !== null && ! in_array($this->missingIn, $ids, true)) {
            $this->missingIn = null;
        }

        $this->place($this->names($matrix, $queue), $this->columnIds($matrix));
    }

    /** Moves the cursor $by variable rows (header rows are not rows to the cursor); stops at the first and last. */
    public function moveRow(Matrix $matrix, PendingChanges $queue, int $by): void
    {
        $names = $this->names($matrix, $queue);
        $this->name = $names === [] ? null : $names[max(0, min(count($names) - 1, $this->index($names, $this->name, $this->rowHint) + $by))];
        $this->place($names, $this->columnIds($matrix));
    }

    public function moveSection(Matrix $matrix, PendingChanges $queue, int $by): void
    {
        $sections = $queue->names($matrix);
        $starts = [];

        foreach ($this->names($matrix, $queue) as $name) {
            $starts[$sections[$name] ?? ''] ??= $name;
        }

        $current = $sections[$this->name ?? ''] ?? '';
        $at = array_search($current, array_map(strval(...), array_keys($starts)), true);
        $name = $at === false ? null : (array_values($starts)[$at + $by] ?? null);

        if ($name !== null) {
            $this->select($matrix, $queue, $name);
        }
    }

    /** Moves the cursor $by columns; stops at the first and last. */
    public function moveColumn(Matrix $matrix, PendingChanges $queue, int $by): void
    {
        $ids = $this->columnIds($matrix);
        $this->column = $ids[max(0, min(count($ids) - 1, $this->index($ids, $this->column, $this->columnHint) + $by))];
        $this->place($this->names($matrix, $queue), $ids);
    }

    /** Puts the cursor on a variable (and column); a name that is not shown leaves the cursor where it was. */
    public function select(Matrix $matrix, PendingChanges $queue, string $name, ?string $column = null): void
    {
        $names = $this->names($matrix, $queue);

        if (in_array($name, $names, true)) {
            $this->name = $name;
        }

        if ($column !== null) {
            $this->column = $column;
        }

        $this->place($names, $this->columnIds($matrix));
    }

    /** What the matrix says instead of rows when nothing is shown. */
    public function emptyMessage(): string
    {
        return $this->missingIn !== null ? 'No variable is missing in '.$this->missingIn.'.' : 'The vault has no variables yet.';
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $ids
     */
    private function place(array $names, array $ids): void
    {
        if ($names === []) {
            $this->name = $this->column = null;

            return;
        }

        $this->rowHint = $this->index($names, $this->name, $this->rowHint);
        $this->columnHint = $this->index($ids, $this->column, $this->columnHint);
        $this->name = $names[$this->rowHint];
        $this->column = $ids[$this->columnHint];
    }

    /**
     * Position of $id in $list, else the hint clamped to the list.
     *
     * @param  list<string>  $list
     */
    private function index(array $list, ?string $id, int $hint): int
    {
        $at = $id === null ? false : array_search($id, $list, true);

        return $at !== false ? $at : max(0, min($hint, count($list) - 1));
    }

    /** @return list<string> */
    private function columnIds(Matrix $matrix): array
    {
        return array_map(static fn (MatrixColumn $c): string => $c->id, $this->columns($matrix));
    }
}
