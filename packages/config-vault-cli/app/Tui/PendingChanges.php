<?php

declare(strict_types=1);

namespace App\Tui;

use App\Editor\Change;
use App\Matrix\CellState;
use App\Matrix\Matrix;
use App\Matrix\MatrixCell;
use App\Matrix\MatrixColumn;
use KDuma\ConfigVault\Layout\Layout;
use KDuma\ConfigVault\Layout\LayoutDraft;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * The queue of changes the terminal editor has not saved yet, in the shape of the web editor's JSON (what ChangeSet::parse() accepts).
 * Secret values live in it, in memory only; they are blanked whenever an entry leaves the queue. It holds no Matrix: the matrix is
 * replaced after every save and conflict, so every question that needs one gets the current matrix as an argument.
 *
 * @internal
 */
final class PendingChanges
{
    /** @var list<array<string, string|null>> a comment change (the layer note) has a null "comment" to remove the note */
    private array $queue = [];

    /** @var array<string, array{section:string,subsection:?string,description:?string}> */
    private array $positions = [];

    private ?Matrix $positionMatrix = null;

    /** @return list<array<string, string|null>> */
    public function all(): array
    {
        return $this->queue;
    }

    public function count(): int
    {
        return count($this->queue);
    }

    public function isEmpty(): bool
    {
        return $this->queue === [];
    }

    /**
     * Appends a change; an earlier one it supersedes is wiped and removed: the same variable's set/remove, the same kind of change
     * on the same cell, and a pending comment when the entry is removed (a removed entry takes its comment along).
     *
     * @param  array<string, string|null>  $change
     */
    public function enqueue(#[\SensitiveParameter] array $change): void
    {
        $this->positionMatrix = null;
        if (str_starts_with((string) $change['op'], 'layout-')) {
            $this->queue[] = $change;

            return;
        }

        $undoEnable = $change['op'] === Change::REMOVE_DISABLED && $this->disabledOperation((string) $change['column'], (string) $change['name']) === Change::ENABLE;
        foreach ($this->queue as $i => $existing) {
            $sameCell = ($existing['column'] ?? null) === $change['column'] && ($existing['name'] ?? null) === $change['name'];
            if ($sameCell && (self::supersedes((string) $change['op'], (string) $existing['op']) || ($undoEnable && $existing['op'] === Change::COMMENT))) {
                $this->wipe($i);
                unset($this->queue[$i]);
            }
        }

        $this->queue = array_values($this->queue);
        $this->queue[] = $change;
    }

    private static function supersedes(string $op, string $existing): bool
    {
        $active = [Change::SET, Change::REMOVE, Change::DISABLE, Change::ENABLE, Change::CONVERT_COMMENTED];
        $parked = [Change::DISABLE, Change::ENABLE, Change::REMOVE_DISABLED, Change::CONVERT_COMMENTED];

        return $op === $existing
            || (in_array($op, $active, true) && in_array($existing, $active, true))
            || (in_array($op, $parked, true) && in_array($existing, $parked, true))
            || ($existing === Change::COMMENT && in_array($op, [Change::REMOVE, Change::DISABLE, Change::CONVERT_COMMENTED], true));
    }

    /** @return ?array<string, string|null> the queued set or remove of the variable in the column */
    public function pending(string $column, string $name): ?array
    {
        foreach ($this->queue as $change) {
            if (in_array($change['op'], [Change::SET, Change::REMOVE], true) && $change['column'] === $column && $change['name'] === $name) {
                return $change;
            }
        }

        return null;
    }

    /** @return ?array<string, string|null> the queued comment change of the cell (its "comment" is null when it removes the comment) */
    public function pendingComment(string $column, string $name): ?array
    {
        foreach ($this->queue as $change) {
            if ($change['op'] === Change::COMMENT && $change['column'] === $column && $change['name'] === $name) {
                return $change;
            }
        }

        return null;
    }

    /** Takes the queued set or remove of the cell out of the queue (see dropAt()). */
    public function undo(Matrix $matrix, string $column, string $name): void
    {
        foreach ($this->queue as $i => $change) {
            if (in_array($change['op'], [Change::SET, Change::REMOVE], true) && $change['column'] === $column && $change['name'] === $name) {
                $this->dropAt($i, $matrix);

                return;
            }
        }
    }

    public function undoState(Matrix $matrix, string $column, string $name): void
    {
        $operation = $this->disabledOperation($column, $name);
        foreach ($this->queue as $index => $change) {
            if ($operation !== null && $change['op'] === $operation && $change['column'] === $column && $change['name'] === $name) {
                $this->dropAt($index, $matrix);

                return;
            }
        }
    }

    public function undoComment(string $column, string $name): void
    {
        foreach ($this->queue as $i => $change) {
            if ($change['op'] === Change::COMMENT && $change['column'] === $column && $change['name'] === $name) {
                $this->wipe($i);
                array_splice($this->queue, $i, 1);

                return;
            }
        }
    }

    /** Takes a change out of the queue; undoing the set of a variable the layer does not define also drops its pending comment (there would be nothing to comment on). */
    public function dropAt(int $index, Matrix $matrix): void
    {
        if (! isset($this->queue[$index])) {
            return;
        }

        $this->positionMatrix = null;
        $change = $this->queue[$index];
        $this->wipe($index);
        array_splice($this->queue, $index, 1);
        if (in_array($change['op'], [Change::SET, Change::ENABLE], true) && ! in_array($this->cell($matrix, (string) $change['name'], (string) $change['column'])?->state, [CellState::Plain, CellState::Encrypted], true)) {
            $name = (string) $change['name'];
            $this->undoComment((string) $change['column'], $name);
            if ($change['op'] === Change::SET && ! array_key_exists($name, $this->names($matrix))) {
                $this->dropDraftLayout($name);
            }
        }

        $this->rebaselineLayout($matrix);
    }

    private function dropDraftLayout(string $name): void
    {
        $references = [];
        foreach ($this->queue as $i => $change) {
            if (! str_starts_with((string) $change['op'], 'layout-')) {
                continue;
            }
            if (($change['name'] ?? null) === $name) {
                unset($this->queue[$i]);
            } elseif (($change['draft'] ?? null) !== $name) {
                $references[] = $change['id'] ?? null;
                $references[] = $change['parent'] ?? null;
            }
        }
        $this->queue = array_values(array_filter($this->queue, static fn (array $change): bool => ($change['draft'] ?? null) !== $name || in_array($change['id'] ?? null, $references, true)));
    }

    /** Refresh expected values after a local undo. Invalid dependencies stay queued for review to report. */
    public function rebaselineLayout(Matrix $matrix): void
    {
        $draft = new LayoutDraft($matrix->layout()['document'] ?? []);
        foreach ($this->queue as $i => $change) {
            if (! str_starts_with((string) $change['op'], 'layout-')) {
                continue;
            }
            try {
                if (array_key_exists('expected', $change)) {
                    $position = Layout::parse($draft->document())->positions()[(string) $change['name']] ?? null;
                    $this->queue[$i]['expected'] = self::layoutField($change, $position);
                }
                $draft = $draft->withEdit($change);
            } catch (VaultException) {
                // Review reports an edit whose prerequisite was undone.
            }
        }
    }

    /** Empties the queue, blanking every secret value first. */
    public function discard(): void
    {
        foreach (array_keys($this->queue) as $i) {
            $this->wipe($i);
        }

        $this->queue = [];
        $this->positionMatrix = null;
    }

    /**
     * A one-line description of a change; never contains a value or note text.
     *
     * @param  array<string, string|null>  $change
     */
    public function label(array $change): string
    {
        return match ($change['op']) {
            Change::SET => ($change['mode'] === Change::SECRET ? 'Set a secret ' : 'Set ').$change['name'].' in '.$change['column'],
            Change::REMOVE => 'Remove '.$change['name'].' from '.$change['column'],
            Change::ADD_SECTION => 'Add section '.$change['name'].' in '.$change['column'],
            Change::REMOVE_SECTION => 'Remove section '.$change['name'].' from '.$change['column'],
            Change::COMMENT => ($change['comment'] === null ? 'Remove the layer note on ' : 'Layer note on ').$change['name'].' in '.$change['column'],
            'disable' => 'Disable '.$change['name'].' in '.$change['column'],
            'enable' => 'Enable '.$change['name'].' in '.$change['column'],
            'remove-disabled' => 'Remove disabled '.$change['name'].' from '.$change['column'],
            'convert-commented' => 'Convert commented '.$change['name'].' in '.$change['column'],
            default => $change['label'] ?? (string) $change['op'],
        };
    }

    /**
     * The rows of the matrix, then names that only exist in the queue (with the section they are queued in).
     * PHP turns keys like "123" into ints; callers cast them back with (string).
     *
     * @return array<string, ?string> name => section
     */
    public function names(Matrix $matrix): array
    {
        $names = [];

        foreach ($matrix->rows() as $row) {
            $names[$row->name] = $row->section;
        }

        foreach ($this->queue as $change) {
            if ($change['op'] === Change::SET && ! array_key_exists($change['name'], $names)) {
                $names[$change['name']] = $change['section'] ?? null;
            }
        }

        if (! $this->hasLayoutChanges()) {
            return $names;
        }

        $ordered = [];
        foreach ($this->positions($matrix) as $name => $position) {
            if (array_key_exists($name, $names)) {
                $ordered[$name] = $position['section'];
            }
        }

        foreach ($names as $name => $section) {
            if (! array_key_exists($name, $ordered)) {
                $ordered[$name] = null;
            }
        }

        return array_filter($ordered, static fn (?string $section): bool => $section === null) + $ordered;
    }

    public function hasLayoutChanges(): bool
    {
        foreach ($this->queue as $change) {
            if (str_starts_with((string) $change['op'], 'layout-')) {
                return true;
            }
        }

        return false;
    }

    public function draft(Matrix $matrix): LayoutDraft
    {
        $draft = new LayoutDraft($matrix->layout()['document'] ?? []);
        foreach ($this->queue as $change) {
            if (! str_starts_with((string) $change['op'], 'layout-')) {
                continue;
            }
            try {
                $draft = $draft->withEdit($change);
            } catch (VaultException) {
                // A later edit may depend on a group whose creation was undone.
            }
        }

        return $draft;
    }

    /** @return array<string, array{section:string,subsection:?string,description:?string}> */
    public function positions(Matrix $matrix): array
    {
        if ($this->positionMatrix !== $matrix) {
            $this->positions = Layout::parse($this->draft($matrix)->document())->positions();
            $this->positionMatrix = $matrix;
        }

        return $this->positions;
    }

    /**
     * @param  array<string, string|null>  $edit
     * @param  ?array{section:string,subsection:?string,description:?string}  $position
     */
    public static function layoutField(array $edit, ?array $position): ?string
    {
        if ($edit['op'] === 'layout-description') {
            return $position['description'] ?? null;
        }

        return $position === null ? null : json_encode([$position['section'], $position['subsection']], JSON_THROW_ON_ERROR);
    }

    /** @return list<string> Labels of edits no longer applicable on this base. */
    public function pruneLayout(Matrix $matrix, bool $compareExpected = true): array
    {
        $draft = new LayoutDraft($matrix->layout()['document'] ?? []);
        $rejected = [];
        foreach ($this->queue as $index => $change) {
            if (! str_starts_with((string) $change['op'], 'layout-')) {
                continue;
            }
            try {
                if (! ($matrix->layout()['writable'] ?? false)) {
                    throw new VaultException('The structure is read-only.');
                }
                if ($compareExpected && array_key_exists('expected', $change)) {
                    $positions = Layout::parse($draft->document())->positions();
                    if ($change['expected'] !== self::layoutField($change, $positions[(string) $change['name']] ?? null)) {
                        throw new VaultException('This field changed on disk.');
                    }
                }
                $draft = $draft->withEdit($change);
            } catch (VaultException $e) {
                $rejected[] = $this->label($change).' ('.$e->getMessage().')';
                unset($this->queue[$index]);
                $this->positionMatrix = null;
            }
        }
        $this->queue = array_values($this->queue);

        return $rejected;
    }

    /** @return list<array<string, mixed>> */
    public function payload(Matrix $matrix): array
    {
        $changes = $this->layerPayload($matrix);
        if ($this->hasLayoutChanges()) {
            $changes[] = ['op' => 'layout', 'document' => $this->draft($matrix)->document()];
        }

        return $changes;
    }

    /** @return list<array<string, string|null>> */
    private function layerPayload(Matrix $matrix): array
    {
        $names = $this->names($matrix);
        $columns = [];
        foreach ($matrix->columns() as $column) {
            $columns[$column->id] = $column;
        }

        $changes = [];
        $inserted = [];
        foreach ($this->orderedInsertions($matrix, $names) as $change) {
            if (str_starts_with((string) $change['op'], 'layout-')) {
                continue;
            }

            $column = (string) $change['column'];
            $name = (string) $change['name'];
            $stored = in_array($this->cell($matrix, $name, $column)?->state, [CellState::Plain, CellState::Encrypted], true);
            if ($change['op'] === Change::SET && ! $stored && isset($columns[$column])) {
                unset($change['after'], $change['section']);
                $previous = null;
                foreach (array_keys($names) as $key) {
                    $key = (string) $key;
                    if ($key === $name) {
                        break;
                    }
                    $active = in_array($this->cell($matrix, $key, $column)?->state, [CellState::Plain, CellState::Encrypted], true);
                    if (Vault::isValidVariableName($key) && $this->defines($matrix, $column, $key) && ($active || isset($inserted[$column][$key]))) {
                        $previous = $key;
                    }
                }
                $section = $names[$name] ?? null;
                if ($previous !== null) {
                    $change['after'] = $previous;
                } elseif ($section !== null && in_array($section, $this->sectionsFor($columns[$column]), true)) {
                    $change['section'] = $section;
                }
                $inserted[$column][$name] = true;
            } elseif ($change['op'] === Change::ENABLE) {
                $inserted[$column][$name] = true;
            }
            $changes[] = $change;
        }

        return $changes;
    }

    /**
     * Order new definitions within each layer by their current layout. Keep existing entries and unrelated actions in place.
     *
     * @param  array<string, ?string>  $names
     * @return list<array<string, string|null>>
     */
    private function orderedInsertions(Matrix $matrix, array $names): array
    {
        $queue = $this->queue;
        $ranks = array_flip(array_map(strval(...), array_keys($names)));
        $insertions = [];
        foreach ($queue as $index => $change) {
            if ($change['op'] === Change::SET && ! in_array($this->cell($matrix, (string) $change['name'], (string) $change['column'])?->state, [CellState::Plain, CellState::Encrypted], true)) {
                $insertions[(string) $change['column']][$index] = $change;
            }
        }

        foreach ($insertions as $group) {
            $slots = array_keys($group);
            usort($group, static fn (array $a, array $b): int => ($ranks[(string) $a['name']] ?? PHP_INT_MAX) <=> ($ranks[(string) $b['name']] ?? PHP_INT_MAX));
            foreach ($group as $index => $change) {
                $queue[$slots[$index]] = $change;
            }
        }

        return $queue;
    }

    public function disabledOperation(string $column, string $name): ?string
    {
        foreach ($this->queue as $change) {
            if (in_array($change['op'], ['disable', 'enable', 'remove-disabled', 'convert-commented'], true) && $change['column'] === $column && $change['name'] === $name) {
                return $change['op'];
            }
        }

        return null;
    }

    public function defines(Matrix $matrix, string $column, string $name): bool
    {
        $pending = $this->pending($column, $name)['op'] ?? null;
        $state = $this->disabledOperation($column, $name);

        return match (true) {
            $pending === Change::SET, $state === Change::ENABLE => true,
            $pending === Change::REMOVE, $state === Change::DISABLE => false,
            default => in_array($this->cell($matrix, $name, $column)?->state, [CellState::Plain, CellState::Encrypted], true),
        };
    }

    /** Whether the variable is defined nowhere in the column's chain once the queue is applied: a pending set counts as present, a pending remove continues to the next layer. */
    public function isMissing(Matrix $matrix, string $name, string $column): bool
    {
        foreach ($this->inheritanceChain($matrix, $column) as $id) {
            if ($this->defines($matrix, $id, $name)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> the column itself, then the layers it inherits from (variant -> env -> default) */
    public function inheritanceChain(Matrix $matrix, string $column): array
    {
        foreach ($matrix->columns() as $c) {
            if ($c->id === $column) {
                return match (true) {
                    $c->env === null => [$c->id],
                    $c->variant === null => [$c->id, 'default'],
                    default => [$c->id, $c->env, 'default'],
                };
            }
        }

        return [$column];
    }

    /**
     * The etags to send with the queue: the file of every touched column => its etag (null when the file does not exist yet), and
     * with structure changes the etag of every layer file (the structure is written into all of them).
     *
     * @return array<string, ?string>
     *
     * @throws VaultException when a change refers to a column the matrix does not have
     */
    public function etags(Matrix $matrix): array
    {
        $etags = [];

        foreach ($this->queue as $change) {
            if (str_starts_with((string) $change['op'], 'layout-')) {
                $etags = [...$etags, ...($matrix->layout()['etags'] ?? [])];

                continue;
            }

            $column = null;

            foreach ($matrix->columns() as $c) {
                if ($c->id === $change['column']) {
                    $column = $c;
                }
            }

            if (! $column instanceof MatrixColumn) {
                throw new VaultException('Vault: unknown column.');
            }

            $etags[$column->file] = $column->exists ? $column->etag : null;
        }

        // a value (or a removal) in another layer may add or drop the placeholder of its key in default.env: that file is touched too
        if (array_any($this->queue, static fn (array $change): bool => in_array($change['op'], ['set', 'remove', 'remove-disabled'], true))) {
            foreach ($matrix->columns() as $column) {
                if ($column->env === null && $column->exists) {
                    $etags[$column->file] = $column->etag;
                }
            }
        }

        return $etags;
    }

    /**
     * The sections "add variable" offers in the column: the ones its file declares, minus queued remove-section, plus the sections
     * of queued sets and add-section for this column only.
     *
     * @return list<string>
     */
    public function sectionsFor(MatrixColumn $column): array
    {
        $sections = array_map(static fn (array $s): string => (string) $s['name'], $column->sections);

        foreach ($this->queue as $change) {
            if (($change['column'] ?? null) !== $column->id) {
                continue;
            }

            if ($change['op'] === Change::REMOVE_SECTION) {
                $sections = array_values(array_filter($sections, static fn (string $s): bool => $s !== $change['name']));

                continue;
            }

            $queued = match ($change['op']) {
                Change::SET => $change['section'] ?? null,
                Change::ADD_SECTION => $change['name'],
                default => null,
            };

            if ($queued !== null && ! in_array($queued, $sections, true)) {
                $sections[] = $queued;
            }
        }

        return $sections;
    }

    private function cell(Matrix $matrix, string $name, string $column): ?MatrixCell
    {
        foreach ($matrix->rows() as $row) {
            if ($row->name === $name) {
                return $matrix->cell($name, $column);
            }
        }

        return null;
    }

    /** Blanks the secret value of an entry before it leaves the queue. */
    private function wipe(int $index): void
    {
        if (isset($this->queue[$index]['value'])) {
            $this->queue[$index]['value'] = '';
        }
    }
}
