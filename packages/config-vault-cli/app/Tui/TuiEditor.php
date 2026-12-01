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
use App\Editor\SaveWatch;
use App\Matrix\CellState;
use App\Matrix\Matrix;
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
     * @param  \Closure(SavePlan, array<string, ?string>, ChangeSet, ?SaveWatch=): (SaveResult|list<string>)  $persist  writes the plan (TuiCommand::persist())
     * @param  ?\Closure(string, string, ?string, bool): void  $reveal  reveals one secret: column, name, environment of the column; null: no reveal action
     * @param  ?SignAction  $sign  signs after editing (the V key, the offer after a save, the footer state); null: signing is off
     */
    public function __construct(
        private readonly Screen $screen,
        private readonly Vault $vault,
        private readonly \Closure $persist,
        private readonly ?\Closure $reveal = null,
        private readonly ?SignAction $sign = null,
        /** @var ?\Closure(): void called between building the matrix and re-reading the manifest hashes (a seam for tests: a change that lands right then) */
        private readonly ?\Closure $betweenLoads = null,
    ) {
        $this->model = new MatrixModel($this->load());
        $this->view = new MatrixView($this->model);

        if ($sign !== null) {
            $this->model->showSigning($sign->footer(...));
        }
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
                        MatrixView::CONVERT => $this->convertCommented(),
                        MatrixView::UNDO => $this->undoPending(),
                        MatrixView::DISCARD => $this->confirmDiscard(),
                        MatrixView::SAVE => $this->review(),
                        MatrixView::SIGN => $this->signNow(),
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

    /** The V key: signs the environments this session changed (SignAction). */
    private function signNow(): bool
    {
        if ($this->sign === null) {
            $this->screen->status('Signing is off in this session (--no-sign).');
        } elseif ($this->sign->run($this->screen, ! $this->model->queue->isEmpty())) {
            $this->reload(); // the vault changed on disk: show what is there now, then the user decides again
        }

        return false;
    }

    private function confirmQuit(): bool
    {
        $queue = $this->model->queue;

        if ($queue->isEmpty()) {
            return $this->confirmUnsigned();
        }

        try {
            if ($this->screen->confirm(sprintf('Discard %d pending change(s) and quit?', $queue->count()))) {
                return $this->confirmUnsigned();
            }
        } catch (TuiCancelled) {
        }

        $this->armed = true;
        $this->screen->status('Press Ctrl+C again to discard the changes and quit.');

        return false;
    }

    /** Quitting with environments this session's save made unsigned asks first (the pending-changes question comes before). */
    private function confirmUnsigned(): bool
    {
        if ($this->sign === null) {
            return true;
        }

        $this->sign->refreshState();
        $envs = $this->sign->sessionUnsigned();

        if ($envs === []) {
            return true;
        }

        try {
            if ($this->screen->confirm(sprintf('%s %s unsigned since your save; quit anyway?', implode(', ', $envs), count($envs) === 1 ? 'is' : 'are'))) {
                return true;
            }
        } catch (TuiCancelled) {
        }

        $this->screen->status('Press V to sign.');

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
        $editable = $column->editable && ! $binary;
        $defined = $queue->defines($this->model->matrix, $columnId, $name);
        $active = $state === CellState::Plain || $state === CellState::Encrypted;
        $options = [];

        // a queued change can always be undone, even when a reload made the column read-only meanwhile
        if ($queue->pending($columnId, $name) !== null) {
            $options['undo'] = 'Undo the pending change';
        }

        if ($queue->pendingComment($columnId, $name) !== null) {
            $options['undo-comment'] = 'Undo the pending layer note change';
        }

        if ($editable) {
            $options['value'] = $state === CellState::Plain ? 'Change the plain value' : 'Set a plain value';

            if ($column->env !== null && ! $this->vault->isPublicName($name)) {
                $options['secret'] = $state === CellState::Encrypted ? 'Replace the secret' : 'Set a secret';
            }

            if ($active && ($queue->pending($columnId, $name)['op'] ?? null) !== Change::REMOVE) {
                $options['remove'] = 'Remove from this layer';
            }
        }

        $revealIn = $this->revealColumn($column, $cell);

        if ($revealIn !== null) {
            $options['reveal'] = $revealIn === $columnId ? 'Reveal the secret (shown once)' : 'Reveal the secret in '.$revealIn.' (shown once)';
        }

        if ($editable && $defined) {
            $hasComment = $this->currentComment($name, $column, $cell) !== null;
            $options['comment'] = $hasComment ? 'Change the layer note' : 'Add a layer note';

            if ($hasComment) {
                $options['uncomment'] = 'Remove the layer note';
            }
        }

        if (! $stateOnly && $this->canRemoveEverywhere($name)) {
            $options['remove-everywhere'] = 'Remove from every layer';
        }

        $layerState = [];
        if ($disabledOperation !== null) {
            $layerState['undo-state'] = 'Undo pending '.$disabledOperation;
        }
        if ($column->editable) {
            if ($cell?->disabled !== null) {
                if (! $active && $disabledOperation !== Change::ENABLE) {
                    $layerState['enable'] = 'Enable in this layer';
                }
                if ($disabledOperation !== Change::REMOVE_DISABLED) {
                    $layerState['remove-disabled'] = 'Remove disabled definition';
                }
            } elseif ($active && $disabledOperation !== Change::DISABLE) {
                $layerState['disable'] = 'Disable in this layer';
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
            if ($active && $cell?->comment !== null && $cell->comment !== $this->model->row($name)?->description) {
                $options['copy-description'] = 'Use the layer note as the description';
            }
        }

        $options['back'] = 'Back';

        // deliberate: the first entry may undo a change or reveal a secret, which one click on [ Choose ] must not do
        $action = $this->screen->pick($name.' in '.$columnId, $options, null, $this->cellNote($name, $column, $cell), deliberate: true);

        match ($action) {
            'remove-everywhere' => $this->removeEverywhere($name),
            'description', 'move' => $this->rowLayoutAction($action),
            'copy-description' => $this->rowLayoutAction($action, $cell?->comment),
            'disable', 'enable', 'remove-disabled', 'convert-commented' => $queue->enqueue(['op' => $action, 'column' => $columnId, 'name' => $name]),
            'reveal-disabled' => $this->revealSecret($columnId, $name, true),
            'undo-state' => $queue->undoState($this->model->matrix, $columnId, $name),
            'undo' => $queue->undo($this->model->matrix, $columnId, $name),
            'undo-comment' => $queue->undoComment($columnId, $name),
            'comment' => $this->askComment($name, $column, $cell),
            'uncomment' => $queue->enqueue(['op' => Change::COMMENT, 'column' => $columnId, 'name' => $name, 'comment' => null]),
            'value' => $this->askPlain($name, $column, $cell),
            'secret' => $this->askSecret($name, $column),
            'remove' => $queue->enqueue(['op' => Change::REMOVE, 'column' => $columnId, 'name' => $name]),
            'reveal' => $this->revealSecret((string) $revealIn, $name),
            default => null,
        };

        return false;
    }

    private function convertCommented(): bool
    {
        $columns = [];
        $labels = [];
        foreach ($this->model->matrix->columns() as $column) {
            if ($column->editable && $column->commentedCandidates !== []) {
                $columns['column:'.$column->id] = $column;
                $labels['column:'.$column->id] = $column->file;
            }
        }
        if ($columns === []) {
            $this->screen->status('No commented definitions can be converted.');

            return false;
        }

        $column = $columns[$this->screen->pick('Layer with commented definitions', $labels)];
        $options = [];
        foreach ($column->commentedCandidates as $name) {
            if ($this->model->queue->disabledOperation($column->id, $name) !== Change::CONVERT_COMMENTED) {
                $options['key:'.$name] = $name;
            }
        }
        if ($options === []) {
            $this->screen->status('Conversions are already queued for this layer.');

            return false;
        }

        $name = substr($this->screen->pick('Convert a commented definition to disabled', $options), 4);
        $this->model->queue->enqueue(['op' => Change::CONVERT_COMMENTED, 'column' => $column->id, 'name' => $name]);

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

        }

        return $found;
    }

    private function removeEverywhere(string $name): void
    {
        if (! $this->screen->confirm('Remove '.$name.' from every layer?')) {
            return;
        }

        $model = $this->model;
        foreach ($model->matrix->columns() as $column) {
            $cell = $model->cell($name, $column->id);
            if (in_array($cell?->state, [CellState::Plain, CellState::Encrypted], true)) {
                $model->queue->enqueue(['op' => Change::REMOVE, 'column' => $column->id, 'name' => $name]);
            }
            if ($cell?->disabled !== null) {
                $model->queue->enqueue(['op' => 'remove-disabled', 'column' => $column->id, 'name' => $name]);
            }
        }
    }

    /** Hands the reveal to the stage that owns the key and the value view; the environment picks the key. */
    private function revealSecret(string $column, string $name, bool $disabled = false): void
    {
        if ($this->reveal !== null) {
            ($this->reveal)($column, $name, ChangeSet::columns($this->vault)[$column][0] ?? null, $disabled);
        }
    }

    /** What the panel says above its actions: the value, a queued change, the layer note and why the cell cannot be edited. */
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

    /** The layer note line of the panel; control characters become "?". */
    private function commentNotice(string $name, MatrixColumn $column, ?MatrixCell $cell): ?string
    {
        $queued = $this->model->queue->pendingComment($column->id, $name);

        if ($queued !== null) {
            return $queued['comment'] === null ? 'Layer note: will be removed (pending).' : 'Layer note (pending): '.OutputSafe::clean((string) $queued['comment']);
        }

        if ($cell?->comment === null) {
            return null;
        }

        $from = $cell->state === CellState::Inherited && $cell->inheritedFrom !== null && $cell->inheritedFrom !== $column->id ? ' (from '.$cell->inheritedFrom.')' : '';

        return 'Layer note'.$from.': '.OutputSafe::clean(mb_scrub($cell->comment, 'UTF-8'));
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

    /** The layer note the entry has in this layer file once the queue is applied (null: none). */
    private function currentComment(string $name, MatrixColumn $column, ?MatrixCell $cell): ?string
    {
        $queued = $this->model->queue->pendingComment($column->id, $name);

        if ($queued !== null) {
            return $queued['comment'];
        }

        return in_array($cell?->state, [CellState::Plain, CellState::Encrypted], true) ? $cell->comment : null;
    }

    // ---------- values and layer notes ----------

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

        $this->queueSet($name, $column, $value, $mode);
    }

    private function askMode(?string $default = null): string
    {
        return $this->screen->pick('Treat the value as', [
            Change::LITERAL => 'Literal text',
            Change::EXPRESSION => 'Expression (${VAR} is expanded when loaded)',
        ], $default);
    }

    private function askSecret(string $name, MatrixColumn $column): void
    {
        $this->queueSet($name, $column, $this->secretField($name, $column), Change::SECRET);
    }

    private function secretField(string $name, MatrixColumn $column): string
    {
        return $this->screen->secret(
            'Secret for '.$name.' in '.$column->id,
            static fn (#[\SensitiveParameter] string $v): ?string => $v === '' ? 'Required.' : null,
            'Hidden; encrypted with the public key of '.$column->env,
        );
    }

    private function queueSet(string $name, MatrixColumn $column, #[\SensitiveParameter] string $value, string $mode): void
    {
        $this->model->queue->enqueue(['op' => Change::SET, 'column' => $column->id, 'name' => $name, 'value' => $value, 'mode' => $mode]);
    }

    private function askComment(string $name, MatrixColumn $column, ?MatrixCell $cell): void
    {
        $default = $this->currentComment($name, $column, $cell) ?? '';
        $note = null;
        $safe = OutputSafe::clean(mb_scrub($default, 'UTF-8'), ' ', false);

        if ($safe !== $default) {
            $note = "The field differs from the stored note (unsafe characters shown as spaces);\nsaving it replaces the stored text. Current note:\n".$safe;
            $default = $safe;
        }

        $comment = $this->screen->text(
            'Layer note on '.$name.' in '.$column->id,
            $default,
            static fn (string $v): ?string => $v === '' ? 'Enter a note, or use "Remove the layer note".' : self::commentProblem($v),
            'One line of public text, never put secrets here.',
            $note,
        );

        $this->model->queue->enqueue(['op' => Change::COMMENT, 'column' => $column->id, 'name' => $name, 'comment' => CommentText::prepare($comment)]);
    }

    private static function commentProblem(string $comment): ?string
    {
        try {
            if (str_contains((string) CommentText::prepare($comment), "\n")) {
                return 'A layer note is a single line.';
            }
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

        $kinds = ['plain' => 'Plain value'];

        if ($column->env !== null && ! $this->vault->isPublicName($name)) {
            $kinds['secret'] = 'Secret (encrypted)';
        }

        $kind = count($kinds) > 1 ? $this->screen->pick('Kind of value', $kinds) : 'plain';

        if ($kind === 'secret') {
            $this->queueSet($name, $column, $this->secretField($name, $column), Change::SECRET);
        } else {
            $value = $this->screen->text('Value of '.$name.' in '.$column->id, '', static fn (string $v): ?string => Vault::isEncrypted($v) ? self::VAULT_PREFIX : null);
            $mode = str_contains($value, '${') ? $this->askMode() : Change::LITERAL;
            $this->queueSet($name, $column, $value, $mode);
        }

        if ($newSection !== null) {
            $this->queueLayout(['op' => 'layout-add', 'id' => $placement, 'text' => $newSection, 'draft' => $name, 'label' => 'Add layout group '.$newSection]);
        }
        if ($section !== null) {
            $this->queueLayout(['op' => 'layout-move', 'id' => $placement, 'name' => $name, 'label' => 'Place '.$name.' in '.$section]);
        }

        // the variable is queued: the cursor goes to it, and a cancelled comment step keeps it (as before)
        $model->nav->select($model->matrix, $model->queue, $name, $column->id);
        $this->askOptionalComment($name, $column);

        return false;
    }

    /** The optional layer note of a variable that is being added; empty means none. */
    private function askOptionalComment(string $name, MatrixColumn $column): void
    {
        $comment = $this->screen->text(
            'Layer note on '.$name.' in '.$column->id.' (optional)',
            '',
            self::commentProblem(...),
            'One line of public text, never put secrets here; leave empty for none',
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
                'remove' => 'Remove an empty section or subsection', 'copy' => 'Copy layer notes to descriptions', ...$options];
        }

        $reason = $matrix->layout()['reason'] ?? null;
        $action = $this->screen->pick('Structure', $options, note: is_string($reason) ? OutputSafe::clean($reason) : null);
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
        $draft = $this->model->queue->draft($matrix);
        $groups = $draft->groups($action === 'subsection');
        if ($action !== 'add' && $groups === []) {
            $this->screen->status('There are no sections.');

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

    /**
     * Imports the layer notes as descriptions where it loses nothing: a variable without a shared description whose notes are the
     * same text in every layer that has one gets it. Variables whose notes differ are only counted.
     */
    private function copyDescriptions(): void
    {
        $model = $this->model;
        $positions = $model->queue->positions($model->matrix);
        $candidates = $model->matrix->layout()['inlineCandidates'] ?? [];
        $count = 0;
        $invalid = 0;
        $differ = 0;

        foreach ($model->matrix->rows() as $row) {
            if (($positions[$row->name]['description'] ?? null) !== null) {
                continue;
            }

            if (! isset($candidates[$row->name])) {
                $differ += (int) array_any($model->matrix->columns(), static fn (MatrixColumn $column): bool => $model->matrix->cell($row->name, $column->id)->comment !== null
                    && in_array($model->matrix->cell($row->name, $column->id)->state, [CellState::Plain, CellState::Encrypted], true));

                continue;
            }

            if (self::descriptionProblem($candidates[$row->name]) !== null) {
                $invalid++;

                continue;
            }

            $this->queueLayout(['op' => 'layout-description', 'name' => $row->name, 'text' => $candidates[$row->name], 'label' => 'Copy a layer note for '.$row->name]);
            $count++;
        }

        $this->screen->status('Queued descriptions: '.$count.'. Skipped invalid notes: '.$invalid.'. Variables whose notes differ between layers: '.$differ.'.');
    }

    private function rowLayoutAction(string $action, ?string $copied = null): bool
    {
        $model = $this->model;
        $name = $model->nav->name;
        if ($name === null || ! ($model->matrix->layout()['writable'] ?? false)) {
            return false;
        }

        $draft = $model->queue->draft($model->matrix);
        $id = '';
        if ($action === 'move' || ! isset($model->queue->positions($model->matrix)[$name])) {
            $groups = $draft->groups();
            if ($groups === []) {
                $this->screen->status('Create a section in Layout first.');

                return false;
            }
            $id = $this->screen->pick('Place '.$name.' in section', $groups);
        }

        $before = null;
        if ($action === 'move') {
            $options = ['end' => 'End of group'];
            foreach ($draft->keysIn($id) as $key) {
                if ($key !== $name) {
                    $options['before:'.$key] = 'Before '.$key;
                }
            }
            if (count($options) > 1) {
                $target = $this->screen->pick('Position in '.$draft->groups()[$id], $options);
                $before = $target === 'end' ? null : substr($target, 7);
            }
        }

        $text = match ($action) {
            'description' => $this->askDescription($name, $model->queue->positions($model->matrix)[$name]['description'] ?? ''),
            'copy-description' => $copied ?? '',
            default => '',
        };
        if ($action === 'copy-description' && ($problem = self::descriptionProblem($text)) !== null) {
            $this->screen->status($problem, Screen::ERROR);

            return false;
        }

        $op = $action === 'copy-description' ? 'description' : $action;
        $this->queueLayout(['op' => 'layout-'.$op, 'name' => $name, 'id' => $id, 'parent' => $draft->parent($id), 'text' => $text, 'before' => $before, 'label' => ucfirst($op).' '.$name.' in layout']);

        return false;
    }

    /** One line: a description with several lines can be edited in the web editor. */
    private function askDescription(string $name, string $current): string
    {
        $multi = str_contains($current, "\n");

        return $this->screen->text(
            'Description for '.$name,
            $multi ? '' : $current,
            self::descriptionProblem(...),
            $multi ? 'A single line replaces the description of several lines; leave it empty to remove it.' : null,
            $multi ? "The description has several lines (shown with ' / '):\n".OutputSafe::clean(str_replace("\n", ' / ', $current), ' ', false) : null,
        );
    }

    private static function descriptionProblem(string $description): ?string
    {
        try {
            Layout::validateDescription($description);

            return null;
        } catch (VaultException $e) {
            return $e->getMessage();
        }
    }

    /** @param array<string, string|null> $edit */
    private function queueLayout(array $edit): void
    {
        if (in_array($edit['op'], ['layout-description', 'layout-move'], true)) {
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

        $rejected = $queue->pruneLayout($this->model->matrix, compareExpected: false);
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
            // "changed in this session" means changed by this save: the signing session watches the files the write touches, under the vault lock
            $result = $this->sign !== null ? $this->sign->session()->trackSave(fn (SaveWatch $watch) => ($this->persist)($plan, $etags, $set, $watch)) : ($this->persist)($plan, $etags, $set);
        } catch (SaveConflict $e) {
            $this->conflict($e);

            return false;
        } catch (SaveRejected $e) {
            $this->problems($e->messages);

            return false;
        }

        $saved = $result instanceof SaveResult ? $result->saved : $result;
        $queue->discard();
        $this->reload();
        $this->screen->status('Saved: '.OutputSafe::clean(implode(', ', $saved)));
        $this->offerToSign();

        return false;
    }

    /** After a save: this session's save made environments unsigned; offers to sign them now (an offer, never automatic). */
    private function offerToSign(): void
    {
        if ($this->sign === null) {
            return;
        }

        if (! $this->sign->canOffer()) {
            return;
        }

        try {
            if ($this->screen->confirm($this->sign->offerQuestion().' [Y/n]', true)) {
                if ($this->sign->run($this->screen, false)) {
                    $this->reload();
                }

                return;
            }
        } catch (TuiCancelled) {
        }

        $this->screen->status('Press V to sign later.');
    }

    /** @param  list<string>  $messages */
    private function problems(array $messages): void
    {
        $this->screen->show('Problems', array_map(static fn (string $m): string => OutputSafe::clean($m), $messages), null, array_fill(0, count($messages), Style::RED));
    }

    /** Reloads the matrix from disk, and with it what a signature would cover (the signing hashes are those of this load). */
    private function reload(): void
    {
        $previous = $this->model->matrix->layout();
        $this->model->replace($this->load());
        $current = $this->model->matrix->layout();
        $changed = ($previous['etag'] ?? null) !== ($current['etag'] ?? null)
            || ($previous['document'] ?? null) !== ($current['document'] ?? null);
        $rejected = $this->model->queue->pruneLayout($this->model->matrix, compareExpected: $changed);
        $this->model->queue->rebaselineLayout($this->model->matrix);
        if ($rejected !== []) {
            $this->problems($rejected);
        }
    }

    /**
     * Builds the matrix and, with a SignAction, hands it the manifest hashes of the same files: the hashes are read before and after the
     * build and the build is repeated while they differ (a few times). The hashes kept are the ones read before, so even when the files
     * keep changing the grid is at least as new as the hashes, and a later sign finds a conflict instead of vouching for content never shown.
     */
    private function load(): Matrix
    {
        if ($this->sign === null) {
            return VaultMatrix::build($this->vault);
        }

        for ($attempt = 1; ; $attempt++) {
            $before = $this->sign->currentHashes();
            $matrix = VaultMatrix::build($this->vault);

            if ($this->betweenLoads !== null) {
                ($this->betweenLoads)();
            }

            if ($attempt >= 3 || $before === $this->sign->currentHashes()) {
                break;
            }
        }

        $this->sign->refresh($before);

        return $matrix;
    }

    private function conflict(SaveConflict $e): void
    {
        $this->reload();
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
