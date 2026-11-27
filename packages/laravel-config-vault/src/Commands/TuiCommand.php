<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\Editor\CellRevealer;
use KDuma\ConfigVault\Editor\ChangeSet;
use KDuma\ConfigVault\Editor\SaveConflict;
use KDuma\ConfigVault\Editor\SavePlan;
use KDuma\ConfigVault\Editor\SaveRejected;
use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Matrix\CellState;
use KDuma\ConfigVault\Matrix\Matrix;
use KDuma\ConfigVault\Matrix\MatrixCell;
use KDuma\ConfigVault\Matrix\MatrixColumn;
use KDuma\ConfigVault\Matrix\VaultMatrix;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use Laravel\Prompts\Prompt;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\password;
use function Laravel\Prompts\search;
use function Laravel\Prompts\select;
use function Laravel\Prompts\table;
use function Laravel\Prompts\text;
use function Laravel\Prompts\textarea;
use function Laravel\Prompts\warning;

/**
 * A terminal UI on the same model as the web editor: the matrix of names x layers, a queue of changes, preview with diffs, save.
 * Secrets typed here live only in the in-memory queue until they are saved or discarded; plaintext secrets are never printed,
 * except one revealed value at a time with --reveal.
 */
class TuiCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:tui {--reveal : Allow revealing single secrets (needs the private key)}';

    #[\Override]
    protected $description = 'Edit the config vault in a terminal UI';

    private Matrix $matrix;

    /** @var list<array<string, string|null>> the pending changes, in the shape of the web editor's JSON (secret values included, in memory only; a comment change has a null "comment" to remove it) */
    private array $queue = [];

    /** Column ids shown in the table. */
    private string $shownEnv = '';

    private bool $shownAll = false;

    private ?string $missingIn = null;

    private ?CellRevealer $revealer = null;

    /** Whether there is a terminal to draw on; tests override it. */
    protected function interactive(): bool
    {
        return $this->input->isInteractive() && stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    /** Whether the input is gone (closed terminal, dropped SSH session); tests override it. */
    protected function inputClosed(): bool
    {
        return ! is_resource(STDIN) || feof(STDIN) || ! stream_isatty(STDIN);
    }

    #[\Override]
    protected function perform(): int
    {
        if (! $this->interactive()) {
            $this->components->error('The terminal UI needs an interactive terminal (TTY).');

            return self::FAILURE;
        }

        $vault = $this->vault();

        if (! $vault->exists()) {
            $this->components->error(sprintf('No vault in %s; create keys first.', OutputSafe::message($vault->directory())));

            return self::FAILURE;
        }

        $reveal = (bool) $this->option('reveal');

        if ($reveal) {
            $this->revealer = new CellRevealer($vault, $this->resolver());
        }

        Prompt::cancelUsing(static fn () => throw new TuiCancelled);
        $exit = self::FAILURE;

        try {
            $this->load();
            $exit = $this->loop();
        } finally {
            Prompt::cancelUsing(null);
            $this->discard();
            $this->revealer = null;

            if ($reveal) {
                $this->resolver()->forget();
            }
        }

        return $exit;
    }

    private function inputGone(): int
    {
        warning(sprintf('Input closed; %d pending change(s) were discarded, nothing was written.', count($this->queue)));

        return self::FAILURE;
    }

    private function loop(): int
    {
        $quitCancelled = false;

        while (true) {
            if ($this->inputClosed()) {
                return $this->inputGone();
            }

            $this->render();
            $cancelled = false;

            try {
                $action = select('Action', $this->menu(), scroll: 10);
            } catch (TuiCancelled) {
                $action = 'quit';
                $cancelled = true;
            }

            if ($cancelled && $this->inputClosed()) {
                return $this->inputGone();
            }

            if ($cancelled && $quitCancelled && $this->queue !== []) {
                warning(sprintf('%d pending change(s) were discarded.', count($this->queue)));

                return self::SUCCESS;
            }

            if (! $cancelled) {
                $quitCancelled = false;
            }

            try {
                match ($action) {
                    'edit' => $this->editVariable(),
                    'add' => $this->addVariable(),
                    'sections' => $this->sections(),
                    'columns' => $this->chooseColumns(),
                    'filter' => $this->chooseFilter(),
                    'undo' => $this->undoPending(),
                    'review' => $this->review(),
                    'discard' => $this->confirmDiscard(),
                    default => null,
                };
            } catch (TuiCancelled) {
                continue;
            } catch (VaultException $e) {
                error(OutputSafe::message($e->getMessage()));
            }

            if ($action === 'quit') {
                if ($this->confirmQuit()) {
                    return self::SUCCESS;
                }

                if ($this->inputClosed()) {
                    return $this->inputGone();
                }

                $quitCancelled = true;
                note('Press Ctrl+C again at the menu to discard the changes and quit.');
            }
        }
    }

    /** @return array<string, string> */
    private function menu(): array
    {
        $pending = count($this->queue);

        return [
            'edit' => 'Edit a variable',
            'add' => 'Add a variable',
            'sections' => 'Sections',
            'columns' => 'Columns... (showing '.($this->shownAll ? 'all' : ($this->shownEnv === '' ? 'default' : 'default + '.$this->shownEnv)).')',
            'filter' => 'Filter: missing in...'.($this->missingIn !== null ? ' (now: '.$this->missingIn.')' : ''),
            'undo' => 'Undo a pending change',
            'review' => 'Review & save'.($pending > 0 ? ' ('.$pending.' pending)' : ''),
            'discard' => 'Discard changes',
            'quit' => 'Quit',
        ];
    }

    private function confirmQuit(): bool
    {
        if ($this->queue === []) {
            return true;
        }

        try {
            return confirm(sprintf('Discard %d pending change(s) and quit?', count($this->queue)), default: false);
        } catch (TuiCancelled) {
            return false;
        }
    }

    // ---------- model ----------

    private function load(): void
    {
        $this->matrix = VaultMatrix::build($this->vault());
        $ids = array_map(static fn (MatrixColumn $c): string => $c->id, $this->matrix->columns());
        $envs = array_values(array_unique(array_filter(array_map(static fn (MatrixColumn $c): ?string => $c->env, $this->matrix->columns()), static fn (?string $e): bool => $e !== null)));

        if ($this->shownEnv === '' || ! in_array($this->shownEnv, $envs, true)) {
            $this->shownEnv = $envs[0] ?? '';
        }

        if ($this->missingIn !== null && ! in_array($this->missingIn, $ids, true)) {
            $this->missingIn = null;
        }
    }

    /** @return list<MatrixColumn> */
    private function shownColumns(): array
    {
        return array_values(array_filter(
            $this->matrix->columns(),
            fn (MatrixColumn $c): bool => $this->shownAll || $c->env === null || $c->env === $this->shownEnv,
        ));
    }

    private function column(string $id): MatrixColumn
    {
        foreach ($this->matrix->columns() as $column) {
            if ($column->id === $id) {
                return $column;
            }
        }

        throw new VaultException('Vault: unknown column.');
    }

    /** @return list<MatrixColumn> columns whose file the editor can change */
    private function editableColumns(): array
    {
        return array_values(array_filter($this->matrix->columns(), static fn (MatrixColumn $c): bool => $c->editable));
    }

    /** @return array<string, ?string> name => section: the rows of the matrix, then names that only exist in the queue */
    private function names(): array
    {
        // PHP turns keys like "123" into ints; callers cast them back with nameList() or (string).
        $names = [];

        foreach ($this->matrix->rows() as $row) {
            $names[$row->name] = $row->section;
        }

        foreach ($this->queue as $change) {
            if ($change['op'] === 'set' && ! array_key_exists($change['name'], $names)) {
                $names[$change['name']] = $change['section'] ?? null;
            }
        }

        return $names;
    }

    private function cell(string $name, string $column): ?MatrixCell
    {
        foreach ($this->matrix->rows() as $row) {
            if ($row->name === $name) {
                return $this->matrix->cell($name, $column);
            }
        }

        return null;
    }

    /** @return ?array<string, string|null> */
    private function pending(string $column, string $name): ?array
    {
        foreach ($this->queue as $change) {
            if (in_array($change['op'], ['set', 'remove'], true) && $change['column'] === $column && $change['name'] === $name) {
                return $change;
            }
        }

        return null;
    }

    /** @return ?array<string, string|null> the queued comment change of the cell (its "comment" is null when it removes the comment) */
    private function pendingComment(string $column, string $name): ?array
    {
        foreach ($this->queue as $change) {
            if ($change['op'] === 'comment' && $change['column'] === $column && $change['name'] === $name) {
                return $change;
            }
        }

        return null;
    }

    /** @param  array<string, string|null>  $change */
    private function enqueue(array $change): void
    {
        foreach ($this->queue as $i => $existing) {
            $sameCell = ($existing['column'] ?? null) === $change['column'] && ($existing['name'] ?? null) === $change['name'];
            $sameVariable = $sameCell && in_array($existing['op'], ['set', 'remove'], true) && in_array($change['op'], ['set', 'remove'], true);
            $sameKind = $sameCell && $existing['op'] === $change['op'];
            $commentOfRemoved = $sameCell && $change['op'] === 'remove' && $existing['op'] === 'comment'; // a removed entry takes its comment along

            if ($sameVariable || $sameKind || $commentOfRemoved) {
                $this->wipe($i);
                unset($this->queue[$i]);
            }
        }

        $this->queue = array_values($this->queue);
        $this->queue[] = $change;
    }

    private function wipe(int $index): void
    {
        if (isset($this->queue[$index]['value'])) {
            $this->queue[$index]['value'] = '';
        }
    }

    private function discard(): void
    {
        foreach (array_keys($this->queue) as $i) {
            $this->wipe($i);
        }

        $this->queue = [];
    }

    private function confirmDiscard(): void
    {
        if ($this->queue === []) {
            note('There are no pending changes.');

            return;
        }

        if (confirm(sprintf('Discard %d pending change(s)?', count($this->queue)), default: false)) {
            $this->discard();
            info('Discarded.');
        }
    }

    /** @return list<string> */
    private function nameList(): array
    {
        return array_map('strval', array_keys($this->names()));
    }

    // ---------- display ----------

    private function render(): void
    {
        $columns = $this->shownColumns();
        $width = max(60, (new Terminal)->getWidth());
        $nameWidth = min(28, max(8, ...array_map('strlen', $this->nameList() ?: ['NAME'])));
        $cellWidth = max(8, intdiv($width - $nameWidth - 3 * (count($columns) + 1) - 2, max(1, count($columns))));

        $groups = [];

        foreach ($this->names() as $name => $section) {
            $name = (string) $name;

            if ($this->missingIn !== null && ! $this->isMissing($name, $this->missingIn)) {
                continue;
            }
            $groups[$section ?? ''][] = $name;
        }

        $rows = [];

        foreach ($this->sectionOrder(array_keys($groups)) as $section) {
            if (count($groups) > 1 || $section !== '') {
                $rows[] = array_merge([$this->clip('§ '.($section === '' ? '(no section)' : $section), $nameWidth + 2)], array_fill(0, count($columns), ''));
            }

            foreach ($groups[$section] as $name) {
                $row = [$this->clip($name, $nameWidth)];

                foreach ($columns as $column) {
                    $row[] = $this->cellText($name, $column->id, $cellWidth);
                }
                $rows[] = $row;
            }
        }

        $headers = array_merge(['Name'], array_map(fn (MatrixColumn $c): string => $this->clip($c->id.($c->editable ? '' : ' (read-only)'), $cellWidth), $columns));

        if ($rows === []) {
            note($this->missingIn !== null ? 'No variable is missing in '.OutputSafe::message($this->missingIn).'.' : 'The vault has no variables yet.');
        } else {
            table($headers, $rows);
        }

        $pending = count($this->queue);
        note(($pending > 0 ? $pending.' pending change(s), marked with *. ' : 'No pending changes. ').($this->missingIn !== null ? 'Filter: missing in '.OutputSafe::message($this->missingIn).'.' : ''));

        foreach ($this->queue as $change) {
            if (in_array($change['op'], ['add-section', 'remove-section'], true)) {
                note('Pending: '.OutputSafe::message($this->changeLabel($change)));
            }
        }

        foreach ($columns as $column) {
            if (! $column->editable) {
                note(OutputSafe::message($column->id.' is read-only: '.($column->reason ?? 'no reason given')));
            }
        }
    }

    /**
     * @param  list<int|string>  $keys
     * @return list<string>
     */
    private function sectionOrder(array $keys): array
    {
        $ordered = [];

        foreach ($this->matrix->sections() as $section) {
            if (in_array((string) $section, array_map('strval', $keys), true) && ! in_array((string) $section, $ordered, true)) {
                $ordered[] = (string) $section;
            }
        }

        foreach ($keys as $key) {
            if (! in_array((string) $key, $ordered, true)) {
                $ordered[] = (string) $key;
            }
        }

        return $ordered;
    }

    private function isMissing(string $name, string $column): bool
    {
        foreach ($this->inheritanceChain($column) as $id) {
            $pending = $this->pending($id, $name);

            if ($pending !== null) {
                if ($pending['op'] === 'set') {
                    return false;
                }

                continue;
            }

            $cell = $this->cell($name, $id);

            if ($cell !== null && in_array($cell->state, [CellState::Plain, CellState::Encrypted], true)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> the column itself, then the layers it inherits from (variant -> env -> default) */
    private function inheritanceChain(string $column): array
    {
        foreach ($this->matrix->columns() as $c) {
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

    private function cellText(string $name, string $column, int $width): string
    {
        $pending = $this->pending($column, $name);

        if ($pending !== null) {
            $text = match (true) {
                $pending['op'] === 'remove' => 'x removed',
                $pending['mode'] === 'secret' => "\u{1F512} new secret",
                $pending['value'] === '' => '(empty)',
                default => $this->clip($pending['value'], max(1, $width - 2)),
            };

            return $this->clip($text, max(1, $width - 2)).' *';
        }

        $cell = $this->cell($name, $column);
        $commentMark = $this->pendingComment($column, $name) !== null ? ' *' : '';
        $width = max(1, $width - strlen($commentMark));

        $text = match ($cell?->state) {
            CellState::Plain => $cell->binary ? '(not UTF-8)' : (($cell->value ?? '') === '' ? '(empty)' : $cell->value),
            CellState::Encrypted => "\u{1F512} ".$cell->kid.' '.$cell->fingerprint,
            CellState::Inherited => "\u{2191} ".$cell->inheritedFrom.($cell->binary ? ' (not UTF-8)' : ''),
            default => '',
        };

        return $this->clip($text, $width).$commentMark;
    }

    /** Display-only: no control characters, no console formatting tags, at most $width columns. */
    private function clip(string $text, int $width): string
    {
        $text = strtr(OutputSafe::clean($text, ' ', false), ['<' => "\u{2039}", '>' => "\u{203A}"]);

        return self::truncate($text, $width);
    }

    /** Cuts to at most $width display columns with an ellipsis; built only on mb_ functions that symfony/polyfill-mbstring provides. */
    public static function truncate(string $text, int $width): string
    {
        if (mb_strwidth($text, 'UTF-8') <= $width) {
            return $text;
        }

        $ellipsis = "\u{2026}";
        $room = $width - mb_strwidth($ellipsis, 'UTF-8');

        if ($room < 0) {
            return '';
        }

        $out = '';
        $used = 0;

        for ($i = 0, $n = mb_strlen($text, 'UTF-8'); $i < $n; $i++) {
            $char = mb_substr($text, $i, 1, 'UTF-8');
            $w = mb_strwidth($char, 'UTF-8');

            if ($used + $w > $room) {
                break;
            }
            $out .= $char;
            $used += $w;
        }

        return $out.$ellipsis;
    }

    /** Short, readable description of a cell for pickers. */
    private function describe(string $name, MatrixColumn $column): string
    {
        $text = $this->cellText($name, $column->id, 30);

        return $column->id.': '.($text === '' ? 'missing' : $text);
    }

    // ---------- actions ----------

    private function editVariable(): void
    {
        $names = $this->nameList();

        if ($names === []) {
            note('The vault has no variables yet; use "Add a variable".');

            return;
        }

        $name = (string) search('Variable', static fn (string $query): array => array_values(array_filter(
            array_map('strval', $names),
            static fn (string $candidate): bool => $query === '' || stripos($candidate, $query) !== false,
        )), placeholder: 'Type to search by name', scroll: 8);

        $column = $this->pickColumn($name);

        if ($column === null) {
            return;
        }

        $this->editCell($name, $column);
    }

    private function pickColumn(string $name): ?MatrixColumn
    {
        $columns = $this->editableColumns();

        if ($columns === []) {
            error('No layer file can be edited here (see the read-only columns).');

            return null;
        }

        $options = [];

        foreach ($columns as $column) {
            $options[$column->id] = $this->describe($name, $column);
        }

        return $this->column((string) select('Column', $options, scroll: 10));
    }

    private function editCell(string $name, MatrixColumn $column): void
    {
        $cell = $this->cell($name, $column->id);
        $state = $cell->state ?? CellState::Missing;
        $options = [];

        if ($state === CellState::Plain && $cell?->binary === true) {
            note(OutputSafe::message($this->clip($name, 60)).' in '.OutputSafe::message($column->id).' is not valid UTF-8; edit the file by hand.');

            return;
        }

        $this->noteComment($name, $column, $cell);

        $pendingValue = $this->pending($column->id, $name);

        if ($pendingValue !== null) {
            $options['undo'] = 'Undo the pending change';
        }

        if ($this->pendingComment($column->id, $name) !== null) {
            $options['undo-comment'] = 'Undo the pending comment change';
        }

        $options['value'] = $state === CellState::Plain ? 'Change the plain value' : 'Set a plain value';

        if ($column->env !== null && ! $this->vault()->isPublicName($name)) {
            $options['secret'] = $state === CellState::Encrypted ? 'Replace the secret' : 'Set a secret';
        }

        if ($state === CellState::Plain || $state === CellState::Encrypted) {
            $options['remove'] = 'Remove from this layer';
        }

        $revealIn = $this->revealColumn($column, $cell);

        if ($revealIn !== null) {
            $options['reveal'] = $revealIn === $column->id ? 'Reveal the secret (shown once)' : 'Reveal the secret in '.$revealIn.' (shown once)';
        }

        if ($this->canComment($name, $column, $cell)) {
            $hasComment = $this->currentComment($name, $column, $cell) !== null;
            $options['comment'] = $hasComment ? 'Change the comment' : 'Add a comment';

            if ($hasComment) {
                $options['uncomment'] = 'Remove the comment';
            }
        }

        $options['back'] = 'Back';

        $action = select($name.' in '.$column->id, $options);

        match ($action) {
            'undo' => $this->undo($column->id, $name),
            'undo-comment' => $this->undoComment($column->id, $name),
            'comment' => $this->askComment($name, $column, $cell),
            'uncomment' => $this->enqueue(['op' => 'comment', 'column' => $column->id, 'name' => $name, 'comment' => null]),
            'value' => $this->askPlain($name, $column, $cell),
            'secret' => $this->askSecret($name, $column, $cell),
            'remove' => $this->enqueue(['op' => 'remove', 'column' => $column->id, 'name' => $name]),
            'reveal' => $this->reveal((string) $revealIn, $name),
            default => null,
        };
    }

    /** A comment can go on a variable the layer file defines (or is about to define), unless the entry is being removed. */
    private function canComment(string $name, MatrixColumn $column, ?MatrixCell $cell): bool
    {
        $pending = $this->pending($column->id, $name);

        if ($pending !== null) {
            return $pending['op'] === 'set';
        }

        return in_array($cell?->state, [CellState::Plain, CellState::Encrypted], true);
    }

    /** The comment the entry has in this layer file once the queue is applied (null: none). */
    private function currentComment(string $name, MatrixColumn $column, ?MatrixCell $cell): ?string
    {
        $queued = $this->pendingComment($column->id, $name);

        if ($queued !== null) {
            return $queued['comment'];
        }

        return in_array($cell?->state, [CellState::Plain, CellState::Encrypted], true) ? $cell->comment : null;
    }

    private function noteComment(string $name, MatrixColumn $column, ?MatrixCell $cell): void
    {
        $queued = $this->pendingComment($column->id, $name);

        if ($queued !== null) {
            note($queued['comment'] === null ? 'Comment: will be removed (pending).' : 'Comment (pending): '.OutputSafe::message($queued['comment']));

            return;
        }

        if ($cell?->comment === null) {
            return;
        }

        $from = $cell->state === CellState::Inherited && $cell->inheritedFrom !== null && $cell->inheritedFrom !== $column->id ? ' (from '.OutputSafe::message($cell->inheritedFrom).')' : '';
        note('Comment'.$from.': '.OutputSafe::message($cell->comment));
    }

    private function askComment(string $name, MatrixColumn $column, ?MatrixCell $cell): void
    {
        $default = $this->currentComment($name, $column, $cell) ?? '';
        $hint = 'Public text, never put secrets here. Up to '.CommentText::MAX_LINES.' lines.';

        if (OutputSafe::isUnsafe($default)) {
            // Prompts renders a default through the console formatter: replace only the unsafe characters.
            $safe = str_replace('<', '?', OutputSafe::clean(mb_scrub($default)));

            if ($safe !== $default) {
                note('The field differs from the stored comment (unsafe characters shown as "?"); saving it replaces the stored text. Current comment: '.OutputSafe::message($default));
            }
            $default = $safe;
        }

        $comment = textarea(
            'Comment on '.$name.' in '.$column->id,
            default: $default,
            required: 'Enter a comment, or use "Remove the comment".',
            validate: static function (string $v): ?string {
                try {
                    CommentText::prepare($v);
                } catch (VaultException $e) {
                    return OutputSafe::message($e->getMessage());
                }

                return null;
            },
            hint: $hint,
        );

        $this->enqueue(['op' => 'comment', 'column' => $column->id, 'name' => $name, 'comment' => CommentText::prepare($comment)]);
    }

    private function undoComment(string $column, string $name): void
    {
        foreach ($this->queue as $i => $change) {
            if ($change['op'] === 'comment' && $change['column'] === $column && $change['name'] === $name) {
                array_splice($this->queue, $i, 1);

                return;
            }
        }
    }

    private function revealColumn(MatrixColumn $column, ?MatrixCell $cell): ?string
    {
        if ($this->revealer === null || $cell === null) {
            return null;
        }

        return match ($cell->state) {
            CellState::Encrypted => $column->id,
            CellState::Inherited => $cell->kid !== null ? $cell->inheritedFrom : null,
            default => null,
        };
    }

    private function undo(string $column, string $name): void
    {
        foreach ($this->queue as $i => $change) {
            if (in_array($change['op'], ['set', 'remove'], true) && $change['column'] === $column && $change['name'] === $name) {
                $this->dropAt($i);

                return;
            }
        }
    }

    /** Takes a change out of the queue; undoing the set of a variable the layer does not define also drops its pending comment (there would be nothing to comment on). */
    private function dropAt(int $index): void
    {
        $change = $this->queue[$index];
        $this->wipe($index);
        array_splice($this->queue, $index, 1);

        if ($change['op'] === 'set' && ! in_array($this->cell((string) $change['name'], (string) $change['column'])?->state, [CellState::Plain, CellState::Encrypted], true)) {
            $this->undoComment((string) $change['column'], (string) $change['name']);
        }
    }

    /** @param  array<string, string|null>  $change */
    private function changeLabel(array $change): string
    {
        return match ($change['op']) {
            'set' => ($change['mode'] === 'secret' ? 'Set a secret ' : 'Set ').$change['name'].' in '.$change['column'],
            'remove' => 'Remove '.$change['name'].' from '.$change['column'],
            'add-section' => 'Add section '.$change['name'].' in '.$change['column'],
            'remove-section' => 'Remove section '.$change['name'].' from '.$change['column'],
            'comment' => ($change['comment'] === null ? 'Remove the comment on ' : 'Comment on ').$change['name'].' in '.$change['column'],
            default => $change['op'],
        };
    }

    private function undoPending(): void
    {
        if ($this->queue === []) {
            note('There are no pending changes.');

            return;
        }

        $options = [];

        foreach ($this->queue as $i => $change) {
            $options['c'.$i] = $this->clip($this->changeLabel($change), 80);
        }
        $options['back'] = 'Back';

        $picked = (string) select('Undo which change', $options, scroll: 10);

        if ($picked !== 'back') {
            $this->dropAt((int) substr($picked, 1));
        }
    }

    private function askPlain(string $name, MatrixColumn $column, ?MatrixCell $cell): void
    {
        $pending = $this->pending($column->id, $name);
        $current = $pending['value'] ?? ($cell?->state === CellState::Plain ? ($cell->value ?? '') : '');

        $default = ($pending['mode'] ?? '') === 'secret' ? '' : $current;
        $hint = '';

        if (OutputSafe::isUnsafe($default)) {
            // Prompts renders a default through the console formatter; show it sanitised and start empty instead.
            note('Current value: '.OutputSafe::message($this->clip($default, 80)));
            $default = '';
            $hint = 'Enter the new value (the current one cannot be edited in place)';
        }

        $value = text(
            'Value of '.$name.' in '.$column->id,
            default: $default,
            hint: $hint,
            validate: static fn (string $v): ?string => Vault::isEncrypted($v) ? 'A plain value cannot start with "vault:" (that prefix marks encrypted values).' : null,
        );

        $mode = 'literal';

        if (str_contains($value, '${')) {
            $mode = (string) select('Treat the value as', [
                'literal' => 'Literal text',
                'expression' => 'Expression (${VAR} is expanded when loaded)',
            ], default: $pending !== null ? (($pending['mode'] ?? '') === 'expression' ? 'expression' : 'literal') : ($cell?->expression === true ? 'expression' : 'literal'));
        }

        $this->queueSet($name, $column, $cell, $value, $mode);
    }

    private function askSecret(string $name, MatrixColumn $column, ?MatrixCell $cell): void
    {
        $value = password('Secret for '.$name.' in '.$column->id, hint: 'Hidden; encrypted with the public key of '.$column->env, required: true);

        $this->queueSet($name, $column, $cell, $value, 'secret');
    }

    private function queueSet(string $name, MatrixColumn $column, ?MatrixCell $cell, #[\SensitiveParameter] string $value, string $mode, ?string $section = null): void
    {
        $change = ['op' => 'set', 'column' => $column->id, 'name' => $name, 'value' => $value, 'mode' => $mode];
        $section ??= ($cell === null || $cell->state === CellState::Missing || $cell->state === CellState::Inherited) ? ($this->names()[$name] ?? null) : null;

        if ($section !== null) {
            $change['section'] = $section;
        }

        $this->enqueue($change);
    }

    private function reveal(string $columnId, string $name): void
    {
        if ($this->revealer === null) {
            return;
        }

        $env = ChangeSet::columns($this->vault())[$columnId][0] ?? null;

        if ($env !== null) {
            $this->noteKeyResolution($env);
        }

        $value = $this->revealer->reveal($columnId, $name);

        // The value is printed once and not kept; control characters and console tags are made harmless.
        note(OutputSafe::message($value));

        if (($replaced = OutputSafe::replaced($value)) > 0) {
            warning($replaced.' control character(s) are shown as ?; use export for the exact value.');
        }

        warning(OutputSafe::message($name.' in '.$columnId).' is shown above, once. It stays in the terminal scrollback until you clear it.');
        unset($value);
    }

    private function addVariable(): void
    {
        $name = text('Name of the new variable', placeholder: 'e.g. MAIL_HOST', validate: fn (string $v): ?string => match (true) {
            ! Vault::isValidVariableName($v) => 'Use A-Z, 0-9 and _ (not starting with a digit).',
            array_key_exists($v, $this->names()) => 'It exists already; use "Edit a variable".',
            default => null,
        });

        $column = $this->pickColumn($name);

        if ($column === null) {
            return;
        }

        $sections = array_map(static fn (array $s): string => (string) $s['name'], $column->sections);

        foreach ($this->queue as $change) {
            if (($change['column'] ?? null) !== $column->id) {
                continue;
            }

            if ($change['op'] === 'remove-section') {
                $sections = array_values(array_filter($sections, static fn (string $s): bool => $s !== $change['name']));

                continue;
            }

            $queued = match ($change['op']) {
                'set' => $change['section'] ?? null,
                'add-section' => $change['name'],
                default => null,
            };

            if ($queued !== null && ! in_array($queued, $sections, true)) {
                $sections[] = $queued;
            }
        }
        $options = ['none' => '(no section)', 'new' => 'New section...'];

        foreach ($sections as $i => $section) {
            $options['s'.$i] = $this->clip($section, 40);
        }

        $choice = (string) select('Section', $options, scroll: 10);
        $section = match (true) {
            $choice === 'none' => null,
            $choice === 'new' => $this->askSectionName(),
            default => $sections[(int) substr($choice, 1)],
        };

        $kinds = ['plain' => 'Plain value'];

        if ($column->env !== null && ! $this->vault()->isPublicName($name)) {
            $kinds['secret'] = 'Secret (encrypted)';
        }

        $kind = count($kinds) > 1 ? (string) select('Kind of value', $kinds) : 'plain';

        if ($kind === 'secret') {
            $value = password('Secret for '.$name.' in '.$column->id, hint: 'Hidden; encrypted with the public key of '.$column->env, required: true);
            $this->queueSet($name, $column, null, $value, 'secret', $section);
            $this->askOptionalComment($name, $column);

            return;
        }

        $value = text('Value of '.$name.' in '.$column->id, validate: static fn (string $v): ?string => Vault::isEncrypted($v) ? 'A plain value cannot start with "vault:" (that prefix marks encrypted values).' : null);
        $mode = str_contains($value, '${') ? (string) select('Treat the value as', ['literal' => 'Literal text', 'expression' => 'Expression (${VAR} is expanded when loaded)']) : 'literal';
        $this->queueSet($name, $column, null, $value, $mode, $section);
        $this->askOptionalComment($name, $column);
    }

    /** The optional comment of a variable that is being added; empty means none. */
    private function askOptionalComment(string $name, MatrixColumn $column): void
    {
        $comment = text(
            'Comment on '.$name.' in '.$column->id.' (optional)',
            hint: 'Public text, never put secrets here; leave empty for none',
            validate: static function (string $v): ?string {
                try {
                    CommentText::prepare($v);
                } catch (VaultException $e) {
                    return OutputSafe::message($e->getMessage());
                }

                return null;
            },
        );
        $text = CommentText::prepare($comment);

        if ($text !== null) {
            $this->enqueue(['op' => 'comment', 'column' => $column->id, 'name' => $name, 'comment' => $text]);
        }
    }

    private function askSectionName(): string
    {
        return trim(text('Section name', validate: static fn (string $v): ?string => match (true) {
            trim($v) === '' => 'Give the section a name.',
            strlen($v) > 200 || preg_match('/[\x00-\x1F\x7F]/', $v) === 1 || str_contains($v, '==') => 'Invalid section name (no control characters, no "==", at most 200 bytes).',
            default => null,
        }));
    }

    private function sections(): void
    {
        $action = (string) select('Sections', ['add' => 'Add a section to a layer file', 'remove' => 'Remove an empty section from a layer file', 'back' => 'Back']);

        if ($action === 'back') {
            return;
        }

        $columns = $this->editableColumns();

        if ($columns === []) {
            error('No layer file can be edited here (see the read-only columns).');

            return;
        }

        $options = [];

        foreach ($columns as $column) {
            $options[$column->id] = $this->clip($column->id.' ('.$column->file.')', 80);
        }
        $column = $this->column((string) select('Layer file', $options, scroll: 10));

        if ($action === 'add') {
            $this->enqueue(['op' => 'add-section', 'column' => $column->id, 'name' => $this->askSectionName()]);

            return;
        }

        $vault = $this->vault();
        $path = $column->env === null ? $vault->defaultPath() : $vault->layerPath($column->env, $column->variant);
        $existing = is_file($path) && ! is_link($path) ? LayerDocument::read($path)->sections() : [];

        if ($existing === []) {
            note(OutputSafe::message($column->file).' has no sections.');

            return;
        }

        $sections = array_values($existing);
        $choices = [];

        foreach ($sections as $i => $section) {
            $choices['s'.$i] = $this->clip($section, 40);
        }
        $picked = (string) select('Section to remove (it must be empty)', $choices, scroll: 10);
        $this->enqueue(['op' => 'remove-section', 'column' => $column->id, 'name' => $sections[(int) substr($picked, 1)]]);
    }

    private function chooseColumns(): void
    {
        $envs = array_values(array_unique(array_filter(array_map(static fn (MatrixColumn $c): ?string => $c->env, $this->matrix->columns()), static fn (?string $e): bool => $e !== null)));

        if ($envs === []) {
            note('There are no environments yet; only default.env is shown.');

            return;
        }

        $options = ['__all' => 'All columns (wide)'];

        foreach ($envs as $env) {
            $options['e:'.$env] = 'default + '.$env.' and its variants';
        }

        $choice = (string) select('Columns', $options, default: $this->shownAll ? '__all' : 'e:'.$this->shownEnv, scroll: 10);
        $this->shownAll = $choice === '__all';

        if (! $this->shownAll) {
            $this->shownEnv = substr($choice, 2);
        }
    }

    private function chooseFilter(): void
    {
        $options = ['' => 'No filter'];

        foreach ($this->matrix->columns() as $column) {
            $options['c:'.$column->id] = 'Missing in '.$column->id;
        }

        $choice = (string) select('Show only variables that are', $options, default: $this->missingIn !== null ? 'c:'.$this->missingIn : '', scroll: 10);
        $this->missingIn = $choice === '' ? null : substr($choice, 2);
    }

    // ---------- review and save ----------

    /** @return array{0: array<string, ?string>, 1: list<array<string, string|null>>} */
    private function payload(): array
    {
        $etags = [];

        foreach ($this->queue as $change) {
            $column = $this->column($change['column']);
            $etags[$column->file] = $column->exists ? $column->etag : null;
        }

        return [$etags, $this->queue];
    }

    private function review(): void
    {
        if ($this->queue === []) {
            note('There are no pending changes.');

            return;
        }

        [$etags, $changes] = $this->payload();
        $vault = $this->vault();

        try {
            $set = ChangeSet::parse($changes, $vault);
            $plan = new SavePlan($vault);
            $preview = $plan->preview($etags, $set);
        } catch (SaveConflict $e) {
            $this->conflict($e);

            return;
        } catch (SaveRejected $e) {
            $this->problems($e->messages);

            return;
        }

        if ($preview->files === []) {
            note('The pending changes would not change any file.');
        }

        foreach ($preview->files as $file) {
            info(OutputSafe::message($file['file']));

            foreach (explode("\n", rtrim($file['diff'], "\n")) as $line) {
                $this->output->writeln(OutputSafe::clean($line), OutputInterface::OUTPUT_RAW);
            }
        }

        foreach (array_diff($preview->problems, $preview->newProblems) as $problem) {
            warning('Existing problem: '.OutputSafe::message($problem));
        }

        if ($preview->newProblems !== []) {
            $this->problems($preview->newProblems);
            error('Saving is blocked until the changes no longer cause these problems.');

            return;
        }

        if ($preview->files === [] || ! confirm('Save these changes?', default: false)) {
            return;
        }

        try {
            $saved = $this->persist($plan, $etags, $set);
        } catch (SaveConflict $e) {
            $this->conflict($e);

            return;
        } catch (SaveRejected $e) {
            $this->problems($e->messages);

            return;
        }

        $this->discard();
        $this->load();
        info('Saved: '.OutputSafe::message(implode(', ', $saved)));
    }

    /**
     * @param  array<string, ?string>  $etags
     * @return list<string> the files written
     */
    protected function persist(SavePlan $plan, array $etags, ChangeSet $set): array
    {
        return $plan->save($etags, $set)->saved;
    }

    /** @param  list<string>  $messages */
    private function problems(array $messages): void
    {
        foreach ($messages as $message) {
            error(OutputSafe::message($message));
        }
    }

    private function conflict(SaveConflict $e): void
    {
        error('Files changed on disk since they were read: '.OutputSafe::message(implode(', ', $e->files)).'. Nothing was written. The vault is reloaded; your pending changes are kept, review them again.');
        $this->load();
    }
}
