<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use App\Editor\Change;
use App\Editor\ChangeSet;
use App\Editor\SaveConflict;
use App\Editor\SavePlan;
use App\Editor\SaveRejected;
use App\Editor\SaveResult;
use App\Matrix\CellState;
use App\Matrix\MatrixCell;
use App\Matrix\MatrixColumn;
use App\Matrix\VaultMatrix;
use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layout\Layout;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * The terminal editor's controller: the loop over the actions MatrixView returns and every editing flow, written as sequential
 * code on the Screen's modal helpers (the flows of the old Laravel Prompts loop in TuiCommand, almost line by line). Esc or Ctrl+C
 * in any modal is a step back to the matrix; whatever was queued before stays queued.
 *
 * The caller owns the terminal (Tty::start/stop) and prints messages() after leaving the alternate screen. The queue is discarded,
 * secrets blanked, on every way out of run().
 *
 * @internal
 */
final class TuiEditor
{
    private const string NOT_EDITABLE = 'No layer file can be edited here (see the read-only columns).';

    private const string VAULT_PREFIX = 'A plain value cannot start with "vault:" (that prefix marks encrypted values).';

    private readonly MatrixModel $model;

    private readonly MatrixView $view;

    /** A quit was declined: the next Ctrl+C on the matrix discards the queue and quits. */
    private bool $armed = false;

    private int $nextLayoutId = 0;

    /** @var list<array{level: string, text: string}> */
    private array $messages = [];

    /**
     * @param  \Closure(SavePlan, array<string, ?string>, ChangeSet): (SaveResult|list<string>)  $persist  writes the plan (TuiCommand::persist())
     * @param  ?\Closure(string, string, ?string, bool): void  $reveal  reveals one secret: column, name, environment of the column; null: no reveal action
     */
    public function __construct(
        private readonly Screen $screen,
        private readonly Vault $vault,
        private readonly \Closure $persist,
        private readonly ?\Closure $reveal = null,
    ) {
        $this->model = new MatrixModel(VaultMatrix::build($vault));
        $this->view = new MatrixView($this->model);
    }

    /** The matrix, the queue and the cursor the editor works on. */
    public function model(): MatrixModel
    {
        return $this->model;
    }

    /**
     * What to print after the alternate screen is left (the input closed, a double Ctrl+C discarded the queue).
     *
     * @return list<array{level: string, text: string}> level is one of the Screen constants
     */
    public function messages(): array
    {
        return $this->messages;
    }

    /** Runs the editor until the user quits (0) or the input is gone (1). */
    public function run(): int
    {
        $queue = $this->model->queue;
        $this->screen->setBase($this->view, $this->model->footer(...));

        try {
            while (true) {
                $presses = $this->screen->presses();
                $action = (string) $this->screen->run($this->view);

                // any other key on the matrix (a move, a filter, an action) ends the "press Ctrl+C again" state
                if ($action !== MatrixView::INTERRUPT || $this->screen->presses() - $presses > 1) {
                    $this->armed = false;
                }

                if ($action === MatrixView::INTERRUPT && $this->armed && ! $queue->isEmpty()) {
                    $this->messages[] = ['level' => Screen::WARNING, 'text' => sprintf('%d pending change(s) were discarded.', $queue->count())];

                    return 0;
                }

                try {
                    $quit = match ($action) {
                        MatrixView::OPEN => $this->openCell(),
                        MatrixView::ADD => $this->addVariable(),
                        MatrixView::SECTIONS => $this->layoutMenu(),
                        MatrixView::DESCRIPTION => $this->rowLayoutAction('description'),
                        MatrixView::MOVE => $this->rowLayoutAction('move'),
                        MatrixView::LAYER_STATE => $this->openCell(true),
                        MatrixView::UNDO => $this->undoPending(),
                        MatrixView::DISCARD => $this->confirmDiscard(),
                        MatrixView::SAVE => $this->review(),
                        MatrixView::QUIT, MatrixView::INTERRUPT => $this->confirmQuit(),
                        default => false,
                    };
                } catch (TuiCancelled) {
                    $quit = false;
                } catch (VaultException $e) {
                    $this->screen->status(OutputSafe::clean($e->getMessage()), Screen::ERROR);
                    $quit = false;
                }

                if ($quit) {
                    return 0;
                }
            }
        } catch (InputClosed) {
            $this->messages[] = ['level' => Screen::WARNING, 'text' => sprintf('Input closed; %d pending change(s) were discarded, nothing was written.', $queue->count())];

            return 1;
        } finally {
            $queue->discard();
        }
    }

    private function confirmQuit(): bool
    {
        $queue = $this->model->queue;

        if ($queue->isEmpty()) {
            return true;
        }

        try {
            if ($this->screen->confirm(sprintf('Discard %d pending change(s) and quit?', $queue->count()))) {
                return true;
            }
        } catch (TuiCancelled) {
        }

        $this->armed = true;
        $this->screen->status('Press Ctrl+C again to discard the changes and quit.');

        return false;
    }

    // ---------- the cell panel ----------

    private function openCell(bool $stateOnly = false): bool
    {
        $name = $this->model->nav->name;
        $columnId = $this->model->nav->column;

        if ($name === null || $columnId === null) {
            return false;
        }

        $column = $this->column($columnId);
        $cell = $this->model->cell($name, $columnId);
        $state = $cell->state ?? CellState::Missing;
        $queue = $this->model->queue;
        $binary = $state === CellState::Plain && $cell?->binary === true;
        $disabledOperation = $queue->disabledOperation($columnId, $name);
        $editable = $column->editable && ! $binary && ! in_array($disabledOperation, ['disable', 'enable'], true);
        $options = [];

        // a queued change can always be undone, even when a reload made the column read-only meanwhile
        if ($queue->pending($columnId, $name) !== null) {
            $options['undo'] = 'Undo the pending change';
        }

        if ($queue->pendingComment($columnId, $name) !== null) {
            $options['undo-comment'] = 'Undo the pending comment change';
        }

        if ($editable) {
            $options['value'] = $state === CellState::Plain ? 'Change the plain value' : 'Set a plain value';

            if ($column->env !== null && ! $this->vault->isPublicName($name)) {
                $options['secret'] = $state === CellState::Encrypted ? 'Replace the secret' : 'Set a secret';
            }

            if ($state === CellState::Plain || $state === CellState::Encrypted) {
                $options['remove'] = 'Remove from this layer';
            }
        }

        $revealIn = $this->revealColumn($column, $cell);

        if ($revealIn !== null) {
            $options['reveal'] = $revealIn === $columnId ? 'Reveal the secret (shown once)' : 'Reveal the secret in '.$revealIn.' (shown once)';
        }

        if ($editable && $this->canComment($name, $column, $cell)) {
            $hasComment = $this->currentComment($name, $column, $cell) !== null;
            $options['comment'] = $hasComment ? 'Change the comment' : 'Add a comment';

            if ($hasComment) {
                $options['uncomment'] = 'Remove the comment';
            }
        }

        if (! $stateOnly && $this->canRemoveEverywhere($name)) {
            $options['remove-everywhere'] = 'Remove from every layer';
        }

        $layerState = [];
        if ($column->editable && $disabledOperation === null && $queue->pending($columnId, $name) === null && $queue->pendingComment($columnId, $name) === null) {
            if ($cell?->disabled !== null) {
                if ($state === CellState::Missing || $state === CellState::Inherited) {
                    $layerState['enable'] = 'Enable in this layer';
                }
                $layerState['remove-disabled'] = 'Remove disabled definition';
            } elseif ($state === CellState::Plain || $state === CellState::Encrypted) {
                $layerState['disable'] = 'Disable in this layer';
            } elseif ($cell?->commentedCandidate) {
                $layerState['convert-commented'] = 'Convert commented definition to disabled';
            }
        }

        if ($this->reveal !== null && ($cell?->disabled['encrypted'] ?? false)) {
            $layerState['reveal-disabled'] = 'Reveal disabled secret (shown once)';
        }

        if ($stateOnly && $layerState === []) {
            $this->screen->status('There are no enable, disable or conversion actions for this cell.');

            return false;
        }

        $options = $stateOnly ? $layerState : [...$options, ...$layerState];
        if (! $stateOnly && ($this->model->matrix->layout()['writable'] ?? false)) {
            $options['description'] = 'Edit variable description';
            $options['move'] = 'Move variable to section';
            if ($this->model->row($name)?->descriptionHint !== null) {
                $options['copy-description'] = 'Copy comment to description';
            }
            if ($this->model->queue->positions($this->model->matrix)[$name] ?? null) {
                $options['forget'] = 'Remove from layout';
            }
        }

        $options['back'] = 'Back';

        // deliberate: the first entry may undo a change or reveal a secret, which one click on [ Choose ] must not do
        $action = $this->screen->pick($name.' in '.$columnId, $options, null, $this->cellNote($name, $column, $cell), deliberate: true);

        match ($action) {
            'remove-everywhere' => $this->removeEverywhere($name),
            'description', 'move', 'copy-description', 'forget' => $this->rowLayoutAction($action),
            'disable', 'enable', 'remove-disabled', 'convert-commented' => $queue->enqueue(['op' => $action, 'column' => $columnId, 'name' => $name]),
            'reveal-disabled' => $this->revealSecret($columnId, $name, true),
            'undo' => $queue->undo($this->model->matrix, $columnId, $name),
            'undo-comment' => $queue->undoComment($columnId, $name),
            'comment' => $this->askComment($name, $column, $cell),
            'uncomment' => $queue->enqueue(['op' => Change::COMMENT, 'column' => $columnId, 'name' => $name, 'comment' => null]),
            'value' => $this->askPlain($name, $column, $cell),
            'secret' => $this->askSecret($name, $column, $cell),
            'remove' => $queue->enqueue(['op' => Change::REMOVE, 'column' => $columnId, 'name' => $name]),
            'reveal' => $this->revealSecret((string) $revealIn, $name),
            default => null,
        };

        return false;
    }

    private function canRemoveEverywhere(string $name): bool
    {
        $found = false;
        foreach ($this->model->matrix->columns() as $column) {
            $cell = $this->model->cell($name, $column->id);
            if ($cell?->disabled !== null || in_array($cell?->state, [CellState::Plain, CellState::Encrypted], true)) {
                if (! $column->editable) {
                    return false;
                }
                $found = true;
            }

            if ($this->model->queue->disabledOperation($column->id, $name) !== null || $this->model->queue->pending($column->id, $name) !== null) {
                return false;
            }
        }

        return $found;
    }

    private function removeEverywhere(string $name): void
    {
        if (! $this->screen->confirm('Remove '.$name.' from every layer?')) {
            return;
        }

        $model = $this->model;
        $forget = ($model->matrix->layout()['writable'] ?? false) && isset($model->queue->positions($model->matrix)[$name])
            && $this->screen->confirm('Also remove '.$name.' from the layout?');

        foreach ($model->matrix->columns() as $column) {
            $cell = $model->cell($name, $column->id);
            if (in_array($cell?->state, [CellState::Plain, CellState::Encrypted], true)) {
                $model->queue->enqueue(['op' => Change::REMOVE, 'column' => $column->id, 'name' => $name]);
            }
            if ($cell?->disabled !== null) {
                $model->queue->enqueue(['op' => 'remove-disabled', 'column' => $column->id, 'name' => $name]);
            }
        }

        if ($forget) {
            $this->queueLayout(['op' => 'layout-forget', 'name' => $name, 'label' => 'Remove '.$name.' from layout']);
        }
    }

    /** Hands the reveal to the stage that owns the key and the value view; the environment picks the key. */
    private function revealSecret(string $column, string $name, bool $disabled = false): void
    {
        if ($this->reveal !== null) {
            ($this->reveal)($column, $name, ChangeSet::columns($this->vault)[$column][0] ?? null, $disabled);
        }
    }

    /** What the panel says above its actions: the value, a queued change, the comment and why the cell cannot be edited. */
    private function cellNote(string $name, MatrixColumn $column, ?MatrixCell $cell): string
    {
        $lines = [match ($cell?->state) {
            CellState::Plain => 'Plain value: '.self::plainText($cell),
            CellState::Encrypted => "Secret: \u{1F512} ".$cell->kid.' '.$cell->fingerprint,
            CellState::Inherited => 'Inherited from '.$cell->inheritedFrom.': '.($cell->kid !== null ? "\u{1F512} ".$cell->kid.' '.$cell->fingerprint : self::plainText($cell)),
            default => 'Missing: not defined in this layer or a layer below it.',
        }];

        $pending = $this->model->queue->pending($column->id, $name);

        if ($pending !== null) {
            $lines[] = 'Pending: '.match (true) {
                $pending['op'] === Change::REMOVE => 'remove from this layer',
                ($pending['mode'] ?? null) === Change::SECRET => "\u{1F512} new secret",
                ($pending['value'] ?? '') === '' => '(empty)',
                default => Text::clip((string) $pending['value'], 60),
            };
        }

        if ($cell?->disabled !== null) {
            $lines[] = 'Disabled definition: '.MatrixLayout::disabledText($cell->disabled);
        }
        if (($disabledOperation = $this->model->queue->disabledOperation($column->id, $name)) !== null) {
            $lines[] = 'Pending: '.$disabledOperation;
        }

        $description = $this->model->description($name);
        if ($description !== '') {
            $lines[] = 'Description: '.$description;
        }

        $comment = $this->commentNotice($name, $column, $cell);

        if ($comment !== null) {
            $lines[] = $comment;
        }

        if (! $column->editable) {
            $lines[] = $column->id.' is read-only: '.($column->reason ?? 'no reason given');
        }

        if ($cell?->state === CellState::Plain && $cell->binary) {
            $lines[] = Text::clip($name, 60).' in '.$column->id.' is not valid UTF-8; edit the file by hand.';
        }

        return implode("\n", $lines);
    }

    private static function plainText(MatrixCell $cell): string
    {
        return match (true) {
            $cell->binary => '(not UTF-8)',
            ($cell->value ?? '') === '' => '(empty)',
            default => Text::clip((string) $cell->value, 60),
        };
    }

    /** The comment line of the panel (TuiCommand::noteComment()); a comment keeps its lines, control characters become "?". */
    private function commentNotice(string $name, MatrixColumn $column, ?MatrixCell $cell): ?string
    {
        $queued = $this->model->queue->pendingComment($column->id, $name);

        if ($queued !== null) {
            return $queued['comment'] === null ? 'Comment: will be removed (pending).' : 'Comment (pending): '.OutputSafe::clean((string) $queued['comment']);
        }

        $row = $this->model->row($name);
        if ($cell?->comment === null || (! $this->model->hasDescription($name) && $row?->descriptionHintColumn === $column->id)) {
            return null;
        }

        $from = $cell->state === CellState::Inherited && $cell->inheritedFrom !== null && $cell->inheritedFrom !== $column->id ? ' (from '.$cell->inheritedFrom.')' : '';

        return 'Comment'.$from.': '.OutputSafe::clean(mb_scrub($cell->comment, 'UTF-8'));
    }

    /** The column whose secret the reveal action shows: this one when encrypted, the defining one for an inherited secret. */
    private function revealColumn(MatrixColumn $column, ?MatrixCell $cell): ?string
    {
        if ($this->reveal === null || $cell === null) {
            return null;
        }

        return match ($cell->state) {
            CellState::Encrypted => $column->id,
            CellState::Inherited => $cell->kid !== null ? $cell->inheritedFrom : null,
            default => null,
        };
    }

    /** A comment can go on a variable the layer file defines (or is about to define), unless the entry is being removed. */
    private function canComment(string $name, MatrixColumn $column, ?MatrixCell $cell): bool
    {
        $pending = $this->model->queue->pending($column->id, $name);

        if ($pending !== null) {
            return $pending['op'] === Change::SET;
        }

        return in_array($cell?->state, [CellState::Plain, CellState::Encrypted], true);
    }

    /** The comment the entry has in this layer file once the queue is applied (null: none). */
    private function currentComment(string $name, MatrixColumn $column, ?MatrixCell $cell): ?string
    {
        $queued = $this->model->queue->pendingComment($column->id, $name);

        if ($queued !== null) {
            return $queued['comment'];
        }

        return in_array($cell?->state, [CellState::Plain, CellState::Encrypted], true) ? $cell->comment : null;
    }

    // ---------- values and comments ----------

    private function askPlain(string $name, MatrixColumn $column, ?MatrixCell $cell): void
    {
        $pending = $this->model->queue->pending($column->id, $name);
        $current = $pending['value'] ?? ($cell?->state === CellState::Plain ? ($cell->value ?? '') : '');
        $default = ($pending['mode'] ?? '') === Change::SECRET ? '' : $current;
        $hint = null;
        $note = null;

        if (self::unsafe($default)) {
            // a value with control characters cannot be shown as it is, so it is not edited in place
            $note = 'Current value: '.Text::clip($default, 80);
            $default = '';
            $hint = 'Enter the new value (the current one cannot be edited in place)';
        }

        $value = $this->screen->text(
            'Value of '.$name.' in '.$column->id,
            $default,
            static fn (string $v): ?string => Vault::isEncrypted($v) ? self::VAULT_PREFIX : null,
            $hint,
            $note,
        );

        $mode = Change::LITERAL;

        if (str_contains($value, '${')) {
            $mode = $this->askMode($pending !== null ? (($pending['mode'] ?? '') === Change::EXPRESSION ? Change::EXPRESSION : Change::LITERAL) : ($cell?->expression === true ? Change::EXPRESSION : Change::LITERAL));
        }

        $this->queueSet($name, $column, $cell, $value, $mode);
    }

    private function askMode(?string $default = null): string
    {
        return $this->screen->pick('Treat the value as', [
            Change::LITERAL => 'Literal text',
            Change::EXPRESSION => 'Expression (${VAR} is expanded when loaded)',
        ], $default);
    }

    private function askSecret(string $name, MatrixColumn $column, ?MatrixCell $cell): void
    {
        $this->queueSet($name, $column, $cell, $this->secretField($name, $column), Change::SECRET);
    }

    private function secretField(string $name, MatrixColumn $column): string
    {
        return $this->screen->secret(
            'Secret for '.$name.' in '.$column->id,
            static fn (#[\SensitiveParameter] string $v): ?string => $v === '' ? 'Required.' : null,
            'Hidden; encrypted with the public key of '.$column->env,
        );
    }

    /** @param ?array<string, ?string> $names variables in their layout order */
    private function queueSet(string $name, MatrixColumn $column, ?MatrixCell $cell, #[\SensitiveParameter] string $value, string $mode, ?string $section = null, ?array $names = null): void
    {
        $change = ['op' => Change::SET, 'column' => $column->id, 'name' => $name, 'value' => $value, 'mode' => $mode];
        if ($cell === null || $cell->state === CellState::Missing || $cell->state === CellState::Inherited) {
            $names ??= $this->model->queue->names($this->model->matrix);
            $section ??= $names[$name] ?? null;
            $previous = null;
            foreach (array_keys($names) as $key) {
                $key = (string) $key;
                if ($key === $name) {
                    break;
                }
                if (Vault::isValidVariableName($key)
                    && ! $this->model->queue->isMissing($this->model->matrix, $key, $column->id)
                    && ($this->model->queue->pending($column->id, $key)['op'] ?? null) === null
                    && $this->model->queue->disabledOperation($column->id, $key) !== 'disable'
                    && in_array($this->model->cell($key, $column->id)?->state, [CellState::Plain, CellState::Encrypted], true)) {
                    $previous = $key;
                }
            }

            if ($previous !== null) {
                $change['after'] = $previous;
            } elseif ($section !== null && in_array($section, $this->model->queue->sectionsFor($column), true)) {
                $change['section'] = $section;
            }
        }

        $this->model->queue->enqueue($change);
    }

    private function askComment(string $name, MatrixColumn $column, ?MatrixCell $cell): void
    {
        $default = $this->currentComment($name, $column, $cell) ?? '';
        $note = null;
        // a comment keeps its line breaks (and tabs); only other control characters and invalid UTF-8 cannot be edited in place
        $safe = OutputSafe::clean(mb_scrub($default, 'UTF-8'));

        if ($safe !== $default) {
            $note = "The field differs from the stored comment (unsafe characters shown as \"?\");\nsaving it replaces the stored text. Current comment:\n".$safe;
            $default = $safe;
        }

        $comment = $this->screen->textarea(
            'Comment on '.$name.' in '.$column->id,
            $default,
            static fn (string $v): ?string => $v === '' ? 'Enter a comment, or use "Remove the comment".' : self::commentProblem($v),
            'Public text, never put secrets here. Up to '.CommentText::MAX_LINES.' lines.',
            $note,
        );

        $this->model->queue->enqueue(['op' => Change::COMMENT, 'column' => $column->id, 'name' => $name, 'comment' => CommentText::prepare($comment)]);
    }

    private static function commentProblem(string $comment): ?string
    {
        try {
            CommentText::prepare($comment);
        } catch (VaultException $e) {
            return OutputSafe::clean($e->getMessage());
        }

        return null;
    }

    /**
     * Whether a value cannot be put into a field as it is: invalid UTF-8 or a control character (tab and line break included).
     * Unlike OutputSafe::isUnsafe() a "<" is fine: no console formatter renders the field.
     */
    private static function unsafe(string $value): bool
    {
        return ! mb_check_encoding($value, 'UTF-8') || OutputSafe::clean($value, ' ', false) !== $value;
    }

    // ---------- add a variable ----------

    private function addVariable(): bool
    {
        $model = $this->model;
        $name = $this->screen->text('Name of the new variable', '', fn (string $v): ?string => match (true) {
            ! Vault::isValidVariableName($v) => 'Use A-Z, 0-9 and _ (not starting with a digit).',
            array_key_exists($v, $model->queue->names($model->matrix)) => 'It exists already; open its cell to change it.',
            default => null,
        }, 'e.g. MAIL_HOST');

        $column = $this->pickColumn('Column');

        if ($column === null) {
            return false;
        }

        $draft = $model->queue->draft($model->matrix);
        $writable = (bool) ($model->matrix->layout()['writable'] ?? false);
        $placement = '';
        $section = null;
        $newSection = null;
        if ($writable) {
            $groups = $draft->groups(true);
            $placement = $this->screen->pick('Section', ['none' => '(no section)', 'new' => 'New section...', ...$groups], 'none');
            if ($placement === 'new') {
                $newSection = $this->askSectionName();
                $placement = 'new:'.++$this->nextLayoutId;
                $draft = $draft->withEdit(['op' => 'layout-add', 'id' => $placement, 'text' => $newSection]);
            }
            $section = $draft->groups(true)[$placement] ?? null;
        }

        $names = $model->queue->names($model->matrix);
        if ($section !== null) {
            $withNew = $draft->withEdit(['op' => 'layout-move', 'id' => $placement, 'name' => $name]);
            $positions = Layout::parse($withNew->document())->positions();
            $ordered = array_filter($names, static fn (?string $value): bool => $value === null);
            foreach ($positions as $key => $position) {
                if ($key === $name || array_key_exists($key, $names)) {
                    $ordered[$key] = $position['section'];
                }
            }
            $names = $ordered;
        } else {
            $names = array_filter($names, static fn (?string $value): bool => $value === null);
        }

        $kinds = ['plain' => 'Plain value'];

        if ($column->env !== null && ! $this->vault->isPublicName($name)) {
            $kinds['secret'] = 'Secret (encrypted)';
        }

        $kind = count($kinds) > 1 ? $this->screen->pick('Kind of value', $kinds) : 'plain';

        if ($kind === 'secret') {
            $this->queueSet($name, $column, null, $this->secretField($name, $column), Change::SECRET, $section, $names);
        } else {
            $value = $this->screen->text('Value of '.$name.' in '.$column->id, '', static fn (string $v): ?string => Vault::isEncrypted($v) ? self::VAULT_PREFIX : null);
            $mode = str_contains($value, '${') ? $this->askMode() : Change::LITERAL;
            $this->queueSet($name, $column, null, $value, $mode, $section, $names);
        }

        if ($newSection !== null) {
            $this->queueLayout(['op' => 'layout-add', 'id' => $placement, 'text' => $newSection, 'label' => 'Add layout group '.$newSection]);
        }
        if ($section !== null) {
            $this->queueLayout(['op' => 'layout-move', 'id' => $placement, 'name' => $name, 'label' => 'Place '.$name.' in '.$section]);
        }

        // the variable is queued: the cursor goes to it, and a cancelled comment step keeps it (as before)
        $model->nav->select($model->matrix, $model->queue, $name, $column->id);
        $this->askOptionalComment($name, $column);

        return false;
    }

    /** The optional comment of a variable that is being added; empty means none. */
    private function askOptionalComment(string $name, MatrixColumn $column): void
    {
        $comment = $this->screen->text(
            'Comment on '.$name.' in '.$column->id.' (optional)',
            '',
            self::commentProblem(...),
            'Public text, never put secrets here; leave empty for none',
        );
        $text = CommentText::prepare($comment);

        if ($text !== null) {
            $this->model->queue->enqueue(['op' => Change::COMMENT, 'column' => $column->id, 'name' => $name, 'comment' => $text]);
        }
    }

    private function askSectionName(): string
    {
        return trim($this->screen->text('Section name', '', static fn (string $v): ?string => match (true) {
            trim($v) === '' => 'Give the section a name.',
            strlen($v) > 200 || preg_match('/[\x00-\x1F\x7F]/', $v) === 1 || str_contains($v, '==') => 'Invalid section name (no control characters, no "==", at most 200 bytes).',
            default => null,
        }));
    }

    /** One of the columns whose file can be changed, the cursor's preselected when it is one of them; null (and an error) when there is none. */
    private function pickColumn(string $title, bool $withFile = false): ?MatrixColumn
    {
        $columns = array_values(array_filter($this->model->matrix->columns(), static fn (MatrixColumn $c): bool => $c->editable));

        if ($columns === []) {
            $this->screen->status(self::NOT_EDITABLE, Screen::ERROR);

            return null;
        }

        $options = [];

        foreach ($columns as $column) {
            $options['c:'.$column->id] = $withFile ? Text::clip($column->id.' ('.$column->file.')', 80) : $column->id;
        }

        $cursor = 'c:'.$this->model->nav->column;

        return $this->column(substr($this->screen->pick($title, $options, isset($options[$cursor]) ? $cursor : null), 2));
    }

    // ---------- sections ----------

    private function layoutMenu(): bool
    {
        $matrix = $this->model->matrix;
        $options = ['select' => 'Go to a section', 'headers' => 'Advanced: layer file headers', 'back' => 'Back'];
        if ($matrix->layout()['writable'] ?? false) {
            $options = ['select' => $options['select'], 'add' => 'New section', 'subsection' => 'New subsection',
                'rename' => 'Rename a section or subsection', 'reorder' => 'Reorder a section or subsection',
                'remove' => 'Remove an empty section or subsection', 'copy' => 'Copy comments to descriptions', ...$options];
            if (($matrix->layout()['stale'] ?? []) !== []) {
                $options['stale'] = 'Remove stale layout entries';
            }
        }

        $reason = $matrix->layout()['reason'] ?? null;
        $action = $this->screen->pick('Layout', $options, note: is_string($reason) ? OutputSafe::clean($reason) : null);
        if ($action === 'headers') {
            return $this->sections();
        }
        if ($action === 'select') {
            $names = $this->model->queue->names($matrix);
            $sections = [];
            foreach ($this->model->nav->names($matrix, $this->model->queue) as $name) {
                $sections['navigate:'.($names[$name] ?? '')] ??= ['label' => $names[$name] ?? 'Unassigned', 'name' => $name];
            }

            if ($sections !== []) {
                $picked = $this->screen->pick('Go to a section', array_map(static fn (array $s): string => $s['label'], $sections));
                $this->model->nav->select($matrix, $this->model->queue, $sections[$picked]['name']);
            }

            return false;
        }
        if ($action === 'back') {
            return false;
        }
        if ($action === 'copy') {
            $this->copyDescriptions();

            return false;
        }
        if ($action === 'stale') {
            if ($this->screen->confirm('Remove stale layout entries?')) {
                foreach ($matrix->layout()['stale'] as $name) {
                    $this->queueLayout(['op' => 'layout-forget', 'name' => $name, 'label' => 'Remove '.$name.' from layout']);
                }
            }

            return false;
        }

        $draft = $this->model->queue->draft($matrix);
        $groups = $draft->groups($action === 'subsection');
        if ($action !== 'add' && $groups === []) {
            $this->screen->status('There are no sections in the layout.');

            return false;
        }

        if ($action === 'add' || $action === 'subsection') {
            $parent = $action === 'subsection' ? $this->screen->pick('Parent section', $groups) : '';
            $name = $this->askSectionName();
            $this->queueLayout(['op' => 'layout-add', 'id' => 'new:'.++$this->nextLayoutId, 'parent' => $parent, 'text' => $name, 'label' => 'Add layout group '.$name]);

            return false;
        }

        $id = $this->screen->pick('Choose a layout group', $groups);
        $text = match ($action) {
            'rename' => $this->askSectionName(),
            'reorder' => $this->screen->pick('Move '.$groups[$id], ['-1' => 'Earlier', '1' => 'Later']),
            default => '',
        };

        $this->queueLayout(['op' => 'layout-'.$action, 'id' => $id, 'parent' => $draft->parent($id), 'text' => $text, 'label' => ucfirst($action).' layout group '.$groups[$id]]);

        return false;
    }

    private function copyDescriptions(): void
    {
        $model = $this->model;
        $positions = $model->queue->positions($model->matrix);
        $assigned = [];
        $unassigned = [];

        foreach ($model->matrix->rows() as $row) {
            $position = $positions[$row->name] ?? null;
            if ($row->descriptionHint === null || ($position['description'] ?? null) !== null) {
                continue;
            }
            $text = $model->description($row->name);
            if ($text === '' || mb_strlen($text) > 500) {
                continue;
            }

            if ($position === null) {
                $unassigned[$row->name] = $text;
            } else {
                $assigned[$row->name] = $text;
            }
        }

        $target = null;
        $draft = $model->queue->draft($model->matrix);
        if ($unassigned !== []) {
            $groups = $draft->groups();
            if ($groups !== []) {
                $target = $this->screen->pick('Section for unassigned variables', ['skip' => 'Skip unassigned variables', ...$groups]);
            }
        }

        foreach ($assigned as $name => $text) {
            $this->queueLayout(['op' => 'layout-description', 'name' => (string) $name, 'text' => $text, 'label' => 'Copy comment for '.$name]);
        }

        $count = count($assigned);
        if ($target !== null && $target !== 'skip') {
            foreach ($unassigned as $name => $text) {
                $this->queueLayout(['op' => 'layout-description', 'name' => (string) $name, 'text' => $text, 'id' => $target, 'parent' => $draft->parent($target), 'label' => 'Copy comment for '.$name]);
            }
            $count += count($unassigned);
        }

        $this->screen->status('Queued descriptions: '.$count.'.');
    }

    private function rowLayoutAction(string $action): bool
    {
        $model = $this->model;
        $name = $model->nav->name;
        if ($name === null || ! ($model->matrix->layout()['writable'] ?? false)) {
            return false;
        }

        $draft = $model->queue->draft($model->matrix);
        $id = '';
        if ($action === 'move' || ($action !== 'forget' && ! isset($model->queue->positions($model->matrix)[$name]))) {
            $groups = $draft->groups();
            if ($groups === []) {
                $this->screen->status('Create a section in Layout first.');

                return false;
            }
            $id = $this->screen->pick('Place '.$name.' in section', $groups);
        }

        $text = match ($action) {
            'description' => $this->screen->text('Description for '.$name, $model->queue->positions($model->matrix)[$name]['description'] ?? '', static fn (string $text): ?string => mb_strlen($text) > 500 || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $text) !== 0 ? 'Use one line of at most 500 characters.' : null),
            'copy-description' => OutputSafe::clean(mb_scrub($model->row($name)->descriptionHint ?? '', 'UTF-8'), ' ', false),
            default => '',
        };
        $op = $action === 'copy-description' ? 'description' : $action;
        $this->queueLayout(['op' => 'layout-'.$op, 'name' => $name, 'id' => $id, 'parent' => $draft->parent($id), 'text' => $text, 'label' => ucfirst($op).' '.$name.' in layout']);

        return false;
    }

    /** @param array<string, string|null> $edit */
    private function queueLayout(array $edit): void
    {
        if (in_array($edit['op'], ['layout-description', 'layout-move', 'layout-forget'], true)) {
            $position = $this->model->queue->positions($this->model->matrix)[(string) $edit['name']] ?? null;
            $edit['expected'] = PendingChanges::layoutField($edit, $position);
        }
        $this->model->queue->draft($this->model->matrix)->withEdit($edit);
        $this->model->queue->enqueue($edit);
        $this->model->reconcile();
    }

    private function sections(): bool
    {
        $action = $this->screen->pick('Sections', ['add' => 'Add a section to a layer file', 'remove' => 'Remove an empty section from a layer file', 'back' => 'Back']);

        if ($action === 'back') {
            return false;
        }

        $column = $this->pickColumn('Layer file', withFile: true);

        if ($column === null) {
            return false;
        }

        if ($action === 'add') {
            $this->model->queue->enqueue(['op' => Change::ADD_SECTION, 'column' => $column->id, 'name' => $this->askSectionName()]);

            return false;
        }

        $path = $column->env === null ? $this->vault->defaultPath() : $this->vault->layerPath($column->env, $column->variant);
        $sections = is_file($path) && ! is_link($path) ? array_values(LayerDocument::read($path)->sections()) : [];

        if ($sections === []) {
            $this->screen->status($column->file.' has no sections.');

            return false;
        }

        $choices = [];

        foreach ($sections as $i => $section) {
            $choices['s'.$i] = Text::clip($section, 40);
        }

        $picked = $this->screen->pick('Section to remove (it must be empty)', $choices);
        $this->model->queue->enqueue(['op' => Change::REMOVE_SECTION, 'column' => $column->id, 'name' => $sections[(int) substr($picked, 1)]]);

        return false;
    }

    // ---------- undo and discard ----------

    private function undoPending(): bool
    {
        $queue = $this->model->queue;

        if ($queue->isEmpty()) {
            $this->screen->status('There are no pending changes.');

            return false;
        }

        $options = [];

        foreach ($queue->all() as $i => $change) {
            $options['c'.$i] = Text::clip($queue->label($change), 80);
        }

        $options['back'] = 'Back';
        $picked = $this->screen->pick('Undo which change', $options, deliberate: true);

        if ($picked !== 'back') {
            $queue->dropAt((int) substr($picked, 1), $this->model->matrix);
        }

        return false;
    }

    private function confirmDiscard(): bool
    {
        $queue = $this->model->queue;

        if ($queue->isEmpty()) {
            $this->screen->status('There are no pending changes.');

            return false;
        }

        if ($this->screen->confirm(sprintf('Discard %d pending change(s)?', $queue->count()))) {
            $queue->discard();
            $this->screen->status('Discarded.');
        }

        return false;
    }

    // ---------- review and save ----------

    private function review(): bool
    {
        $queue = $this->model->queue;

        if ($queue->isEmpty()) {
            $this->screen->status('There are no pending changes.');

            return false;
        }

        $rejected = $queue->pruneLayout($this->model->matrix);
        if ($rejected !== []) {
            $this->problems($rejected);

            return false;
        }
        $etags = $queue->etags($this->model->matrix);
        $set = ChangeSet::parse($queue->payload($this->model->matrix), $this->vault);
        $plan = new SavePlan($this->vault);

        try {
            $preview = $plan->preview($etags, $set); // reports new problems instead of throwing SaveRejected
        } catch (SaveConflict $e) {
            $this->conflict($e);

            return false;
        }

        $lines = [];
        $styles = [];
        $add = static function (string $line, int $style = Style::PLAIN) use (&$lines, &$styles): void {
            $styles[count($lines)] = $style;
            $lines[] = $line;
        };

        if ($preview->files === []) {
            $add('The pending changes would not change any file.', Style::DIM);
        }

        foreach ($preview->files as $file) {
            $add($file['file'], Style::BOLD | Style::CYAN);

            foreach (explode("\n", rtrim($file['diff'], "\n")) as $line) {
                $add(OutputSafe::clean($line), match (true) {
                    str_starts_with($line, '+++') || str_starts_with($line, '---') => Style::BOLD,
                    str_starts_with($line, '+') => Style::GREEN,
                    str_starts_with($line, '-') => Style::RED,
                    str_starts_with($line, '@@') => Style::CYAN,
                    default => Style::PLAIN,
                });
            }
        }

        foreach (array_diff($preview->problems, $preview->newProblems) as $problem) {
            $add('Existing problem: '.OutputSafe::clean($problem), Style::YELLOW);
        }

        foreach ($preview->newProblems as $problem) {
            $add(OutputSafe::clean($problem), Style::RED | Style::BOLD);
        }

        $blocked = $preview->newProblems !== [];
        $asks = $preview->files !== [] && ! $blocked;

        if ($blocked) {
            $add('Saving is blocked until the changes no longer cause these problems.', Style::RED | Style::BOLD);
        }

        $goOn = $this->screen->show('Review', $lines, $asks ? 'Enter: save…  Esc: back to the matrix' : null, $styles, $asks ? ['Save…' => Key::ENTER, 'Back' => Key::ESC] : ['Close' => Key::ENTER]);

        if ($blocked) {
            $this->screen->status('Saving is blocked until the changes no longer cause these problems.', Screen::ERROR);

            return false;
        }

        if ($preview->files === []) {
            $this->screen->status('The pending changes would not change any file.');

            return false;
        }

        if (! $goOn || ! $this->screen->confirm('Save these changes?')) {
            return false;
        }

        try {
            $result = ($this->persist)($plan, $etags, $set);
        } catch (SaveConflict $e) {
            $this->conflict($e);

            return false;
        } catch (SaveRejected $e) {
            $this->problems($e->messages);

            return false;
        }

        $saved = $result instanceof SaveResult ? $result->saved : $result;
        $queue->discard();
        $this->model->replace(VaultMatrix::build($this->vault));
        $this->screen->status('Saved: '.OutputSafe::clean(implode(', ', $saved)));

        return false;
    }

    /** @param  list<string>  $messages */
    private function problems(array $messages): void
    {
        $this->screen->show('Problems', array_map(static fn (string $m): string => OutputSafe::clean($m), $messages), null, array_fill(0, count($messages), Style::RED));
    }

    private function conflict(SaveConflict $e): void
    {
        $this->model->replace(VaultMatrix::build($this->vault));
        $rejected = $this->model->queue->pruneLayout($this->model->matrix);
        if ($rejected !== []) {
            $this->problems($rejected);
        }
        $this->screen->status('Files changed on disk since they were read: '.OutputSafe::clean(implode(', ', $e->files)).'. Nothing was written. The vault is reloaded; your pending changes are kept, review them again.', Screen::ERROR);
    }

    private function column(string $id): MatrixColumn
    {
        foreach ($this->model->matrix->columns() as $column) {
            if ($column->id === $id) {
                return $column;
            }
        }

        throw new VaultException('Vault: unknown column.');
    }
}
