<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use App\Matrix\CellState;
use App\Matrix\MatrixColumn;

/**
 * The matrix of variables x layers with a cell cursor: a read-only browser. It moves, scrolls, searches, chooses columns and the
 * "missing in" filter itself; every key that would change something is returned to the controller as an action (see BINDINGS),
 * because editing is sequential controller code, not view state. It is the base view: it stays on the stack between runs, so the
 * matrix keeps being drawn under whatever the controller opens next, and its cursor and scroll position survive.
 *
 *     $model = new MatrixModel(VaultMatrix::build($vault));
 *     $matrix = new MatrixView($model);
 *     $screen->setBase($matrix, $model->footer(...));
 *     do {
 *         $action = $screen->run($matrix);                  // Enter, a, S, u, D, s, q or Ctrl+C was pressed
 *         try {
 *             $quit = match ($action) {
 *                 MatrixView::OPEN => $this->openCell($screen, $model),  // cell: $model->nav->name, $model->nav->column
 *                 MatrixView::SAVE => $this->review($screen, $model),    // $model->replace(VaultMatrix::build($vault))
 *                 MatrixView::QUIT, MatrixView::INTERRUPT => $this->quit($screen, $model),
 *                 default => false,                         // every helper returns false unless the editor should end
 *             };
 *         } catch (TuiCancelled) {                          // Esc / Ctrl+C inside a modal: back on the matrix
 *             $quit = false;
 *         }
 *     } while (! $quit);
 *
 * OPEN is only returned while there is a cursor ($model->nav->name and ->column are then set).
 *
 * Mouse (while on, see Screen::setMouse(); M toggles it): a click on a data cell moves the cursor there, on a variable name selects
 * that row in the current column, on a column header that column in the current row; a double click on a data cell also returns OPEN
 * (what Enter does). The wheel moves the cursor three rows (like j/k), Shift + wheel or a tilt one column (like h/l). Section rows,
 * the rule, the info line and empty space ignore clicks. Hit-testing uses the geometry of the last draw().
 *
 * @internal
 */
final class MatrixView implements MouseView
{
    public const string OPEN = 'open';

    public const string ADD = 'add';

    public const string SECTIONS = 'sections';

    public const string UNDO = 'undo';

    public const string DISCARD = 'discard';

    public const string SAVE = 'save';

    public const string QUIT = 'quit';

    public const string INTERRUPT = 'interrupt';

    /**
     * Every key of the matrix, in the order of the help screen. "keys" are Key names, or "char:<c>" for a typed character; a
     * binding with an "action" ends run() with that action, the others are handled here (see handle()). Later stages add rows here.
     */
    public const array BINDINGS = [
        ['keys' => [Key::UP, Key::DOWN, Key::LEFT, Key::RIGHT, 'char:k', 'char:j', 'char:h', 'char:l'], 'label' => '↑ ↓ ← →  k j h l', 'help' => 'Move between cells', 'action' => null],
        ['keys' => [Key::PAGE_UP, Key::PAGE_DOWN], 'label' => 'PgUp PgDn', 'help' => 'One screen up or down', 'action' => null],
        ['keys' => [Key::HOME, Key::END], 'label' => 'Home End', 'help' => 'First or last column', 'action' => null],
        ['keys' => ['char:g', 'char:G'], 'label' => 'g G', 'help' => 'First or last variable', 'action' => null],
        ['keys' => ['char:/'], 'label' => '/', 'help' => 'Find a variable by name', 'action' => null],
        ['keys' => ['char:c'], 'label' => 'c', 'help' => 'Columns: all, or default + one environment', 'action' => null],
        ['keys' => ['char:m'], 'label' => 'm', 'help' => 'Show only the variables missing in a column', 'action' => null],
        ['keys' => [Key::ENTER], 'label' => 'Enter', 'help' => 'Open the cell: change, remove, comment, reveal', 'action' => self::OPEN],
        ['keys' => ['char:a'], 'label' => 'a', 'help' => 'Add a variable', 'action' => self::ADD],
        ['keys' => ['char:S'], 'label' => 'S', 'help' => 'Sections: add or remove a section in a layer file', 'action' => self::SECTIONS],
        ['keys' => ['char:u'], 'label' => 'u', 'help' => 'Undo a pending change', 'action' => self::UNDO],
        ['keys' => ['char:D'], 'label' => 'D', 'help' => 'Discard all pending changes', 'action' => self::DISCARD],
        ['keys' => ['char:s'], 'label' => 's', 'help' => 'Review the pending changes and save them', 'action' => self::SAVE],
        ['keys' => ['char:q'], 'label' => 'q', 'help' => 'Quit (asks first when changes are pending)', 'action' => self::QUIT],
        ['keys' => ['ctrl-c'], 'label' => 'Ctrl+C', 'help' => 'Quit; pressed again after a declined quit, discards and quits', 'action' => self::INTERRUPT],
        ['keys' => ['char:M'], 'label' => 'M', 'help' => 'Mouse on or off (while on, hold Shift to select text)', 'action' => null],
        ['keys' => ['char:?'], 'label' => '?', 'help' => 'This help', 'action' => null],
        ['keys' => [], 'label' => 'Esc', 'help' => 'Step back in a panel or field (nothing on the matrix)', 'action' => null],
    ];

    private int $top = 0;

    private int $left = 0;

    /** Variable rows per screen at the last draw (PgUp/PgDn). */
    private int $page = 1;

    /** Rows the wheel moves the cursor per report. */
    private const int WHEEL_ROWS = 3;

    /** What the help adds while the mouse is on. */
    private const array MOUSE_HELP = [
        ['label' => 'Click', 'help' => 'Select a cell; on a name: that row, on a column header: that column'],
        ['label' => 'Double click', 'help' => 'Open the cell (like Enter)'],
        ['label' => 'Wheel', 'help' => 'Move 3 rows; Shift + wheel or tilt: one column'],
    ];

    /**
     * Geometry of the last draw, for hit-testing clicks.
     *
     * @var ?array{layout: MatrixLayout, lines: list<array{header: bool, name: string}>, ids: list<string>, last: int, width: int}
     */
    private ?array $drawn = null;

    public function __construct(
        private readonly MatrixModel $model,
    ) {}

    public function draw(Frame $frame, int $rows): void
    {
        $model = $this->model;
        $model->reconcile();
        $nav = $model->nav;
        $columns = $nav->columns($model->matrix);
        $lines = $nav->rows($model->matrix, $model->queue);
        $names = array_values(array_filter(array_map(static fn (array $l): ?string => $l['header'] ? null : $l['name'], $lines), is_string(...)));

        $longestCell = 0;

        foreach ($columns as $column) {
            $longestCell = max($longestCell, Text::width(self::header($column)));

            foreach ($names as $name) {
                $longestCell = max($longestCell, Text::width($model->cellText($name, $column->id, 24)));
            }
        }

        $ids = array_map(static fn (MatrixColumn $c): string => $c->id, $columns);
        $cursorRow = $this->position($lines, $nav->name);
        $cursorColumn = $nav->column === null ? 0 : (int) array_search($nav->column, $ids, true);
        $layout = MatrixLayout::fit(
            $frame->width,
            $rows,
            max([4, ...array_map(Text::width(...), $names)]),
            $longestCell,
            count($columns),
            count($lines),
            $cursorRow,
            $cursorColumn,
            $this->top,
            $this->left,
            $cursorRow > 0 && $lines[$cursorRow - 1]['header'],
        );
        [$this->top, $this->left] = [$layout->top, $layout->left];
        $this->page = max(1, $layout->rows - 1);
        $last = min(count($columns), $layout->left + $layout->columns + 1);
        $this->drawn = ['layout' => $layout, 'lines' => array_slice($lines, $layout->top, $layout->rows), 'ids' => $ids, 'last' => $last, 'width' => $frame->width];

        // header and rule
        $frame->put(0, 0, 'Name', Style::BOLD);
        $frame->put(1, 0, str_repeat('─', $frame->width), Style::DIM);

        for ($i = $layout->left; $i < $last; $i++) {
            $x = $layout->x($i);
            $style = Style::BOLD | ($columns[$i]->editable ? 0 : Style::DIM) | ($i === $cursorColumn && $nav->name !== null ? Style::UNDERLINE : 0);
            $frame->put(0, $x, '│', Style::DIM);
            $frame->put(0, $x + 2, Text::clip(self::header($columns[$i]), $layout->cellWidth), $style);
            $frame->put(1, $x, '┼', Style::DIM);
        }

        if ($layout->left > 0) {
            $frame->put(0, $layout->nameWidth - 1, '‹', Style::BOLD);
        }

        if ($layout->left + $layout->columns < count($columns)) {
            $frame->put(0, $frame->width - 1, '›', Style::BOLD);
        }

        if ($lines === []) {
            $frame->put(2, 1, $nav->emptyMessage(), Style::DIM);
        }

        foreach (array_slice($lines, $layout->top, $layout->rows) as $offset => $line) {
            $y = 2 + $offset;

            if ($line['header']) {
                $frame->put($y, 0, '§ '.($line['name'] === '' ? '(no section)' : $line['name']), Style::BOLD | Style::CYAN);

                continue;
            }

            $name = $line['name'];
            $selectedRow = $name === $nav->name;
            $frame->put($y, 0, Text::clip($name, $layout->nameWidth), $selectedRow ? Style::BOLD | Style::UNDERLINE : Style::PLAIN);

            for ($i = $layout->left; $i < $last; $i++) {
                $x = $layout->x($i);
                $id = $columns[$i]->id;
                $style = $this->cellStyle($name, $columns[$i]) | ($selectedRow && $id === $nav->column ? Style::REVERSE : 0);
                $frame->put($y, $x, '│', Style::DIM);
                $frame->put($y, $x + 1, ' '.Text::cell($model->cellText($name, $id, $layout->cellWidth), $layout->cellWidth).' ', $style);
            }
        }

        $this->info($frame, $rows - 1, $columns);
    }

    public function handle(Key $key, Screen $screen): ?Done
    {
        $id = $key->name === Key::CHAR ? 'char:'.$key->text : $key->name;

        foreach (self::BINDINGS as $binding) {
            if ($binding['action'] !== null && in_array($id, $binding['keys'], true)) {
                return $binding['action'] === self::OPEN && $this->model->nav->name === null ? null : new Done($binding['action']);
            }
        }

        $model = $this->model;
        $nav = $model->nav;

        match ($id) {
            Key::UP, 'char:k' => $nav->moveRow($model->matrix, $model->queue, -1),
            Key::DOWN, 'char:j' => $nav->moveRow($model->matrix, $model->queue, 1),
            Key::LEFT, 'char:h' => $nav->moveColumn($model->matrix, $model->queue, -1),
            Key::RIGHT, 'char:l' => $nav->moveColumn($model->matrix, $model->queue, 1),
            Key::PAGE_UP => $nav->moveRow($model->matrix, $model->queue, -$this->page),
            Key::PAGE_DOWN => $nav->moveRow($model->matrix, $model->queue, $this->page),
            Key::HOME => $nav->moveColumn($model->matrix, $model->queue, PHP_INT_MIN >> 1),
            Key::END => $nav->moveColumn($model->matrix, $model->queue, PHP_INT_MAX >> 1),
            'char:g' => $nav->moveRow($model->matrix, $model->queue, PHP_INT_MIN >> 1),
            'char:G' => $nav->moveRow($model->matrix, $model->queue, PHP_INT_MAX >> 1),
            'char:/' => $this->modal(fn () => $this->search($screen)),
            'char:c' => $this->modal(fn () => $this->chooseColumns($screen)),
            'char:m' => $this->modal(fn () => $this->chooseFilter($screen)),
            'char:M' => $this->toggleMouse($screen),
            'char:?' => $screen->show('Keys', self::help($screen->mouseOn())),
            default => null,
        };

        return null;
    }

    public function mouse(Mouse $event, Screen $screen): ?Done
    {
        $model = $this->model;
        $nav = $model->nav;

        if ($event->wheel()) {
            if ($event->vertical() !== 0) {
                $nav->moveRow($model->matrix, $model->queue, $event->vertical() * self::WHEEL_ROWS);
            } elseif ($event->sideways() !== 0) {
                $nav->moveColumn($model->matrix, $model->queue, $event->sideways());
            }

            return null;
        }

        [$name, $column] = $this->hit($event->x, $event->y);

        if ($name === null && $column === null) {
            return null;
        }

        // a partly visible column scrolls into view on the first click, so the second one may land on its neighbour: open only the
        // cell that was the cursor before this click
        $wasCursor = $name !== null && $column !== null && $nav->name === $name && $nav->column === $column;
        $nav->select($model->matrix, $model->queue, $name ?? $nav->name ?? '', $column);

        return $event->double && $wasCursor ? new Done(self::OPEN) : null;
    }

    public function hints(): string
    {
        return '↑↓←→ move  Enter open  / find  ? help  q quit';
    }

    public function mouseHints(): string
    {
        return 'click select  double-click open  / find  ? help  M mouse off  q quit';
    }

    public function takesText(): bool
    {
        return false;
    }

    /** @return list<string> the help screen, from BINDINGS (and what the mouse does, while it is on) */
    public static function help(bool $mouse = false): array
    {
        $rows = $mouse ? [...self::BINDINGS, ...self::MOUSE_HELP] : self::BINDINGS;
        $width = max(array_map(static fn (array $b): int => Text::width($b['label']), $rows));

        return array_map(static fn (array $b): string => Text::cell($b['label'], $width).'  '.$b['help'], $rows);
    }

    private function toggleMouse(Screen $screen): void
    {
        $on = ! $screen->mouseOn();
        $screen->setMouse($on);
        $screen->status($on ? 'Mouse on: hold Shift (Option on macOS) to select text.' : 'Mouse off.');
    }

    /**
     * What a click at frame cell ($x, $y) hits in the last drawn grid: [variable, column id]; a header cell gives only the column, a
     * name only the variable, anything else (section row, rule, info line, empty space) neither.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function hit(int $x, int $y): array
    {
        if ($this->drawn === null || $x < 0 || $x >= $this->drawn['width']) {
            return [null, null];
        }

        ['layout' => $layout, 'lines' => $lines, 'ids' => $ids, 'last' => $last] = $this->drawn;
        $column = null;

        if ($x >= $layout->x($layout->left)) {
            $index = $layout->left + intdiv($x - $layout->x($layout->left), $layout->cellWidth + 3);
            $column = $index < $last ? $ids[$index] : null;

            if ($column === null) {
                return [null, null];
            }
        }

        if ($y === 0) {
            return [null, $column];
        }

        $line = $lines[$y - 2] ?? null;

        if ($y < 2 || $line === null || $line['header']) {
            return [null, null];
        }

        return [$line['name'], $column];
    }

    private static function header(MatrixColumn $column): string
    {
        return $column->id.($column->editable ? '' : ' (read-only)');
    }

    /** @param  \Closure(): void  $fn  a chooser; Esc in it leaves everything as it was */
    private function modal(\Closure $fn): void
    {
        try {
            $fn();
        } catch (TuiCancelled) {
        }
    }

    private function search(Screen $screen): void
    {
        $model = $this->model;
        $names = $model->nav->names($model->matrix, $model->queue);

        if ($names === []) {
            return;
        }

        $options = [];

        foreach ($names as $name) {
            $options['n:'.$name] = $name;
        }

        $picked = $screen->pick('Find a variable', $options, $model->nav->name === null ? null : 'n:'.$model->nav->name);
        $model->nav->select($model->matrix, $model->queue, substr($picked, 2));
    }

    private function chooseColumns(Screen $screen): void
    {
        $model = $this->model;
        $envs = [];

        foreach ($model->matrix->columns() as $column) {
            if ($column->env !== null && ! in_array($column->env, $envs, true)) {
                $envs[] = $column->env;
            }
        }

        if ($envs === []) {
            $screen->status('There are no environments yet; only default.env is shown.');

            return;
        }

        $options = ['all' => 'All columns'];

        foreach ($envs as $env) {
            $options['e:'.$env] = 'default + '.$env.' and its variants';
        }

        $choice = $screen->pick('Columns', $options, $model->nav->shownAll ? 'all' : 'e:'.$model->nav->shownEnv);
        $model->nav->shownAll = $choice === 'all';
        $model->nav->shownEnv = $choice === 'all' ? '' : substr($choice, 2);
        $model->reconcile();
    }

    private function chooseFilter(Screen $screen): void
    {
        $model = $this->model;
        $options = ['none' => 'No filter'];

        foreach ($model->matrix->columns() as $column) {
            $options['c:'.$column->id] = 'Missing in '.$column->id;
        }

        $choice = $screen->pick('Show only variables that are', $options, $model->nav->missingIn === null ? 'none' : 'c:'.$model->nav->missingIn);
        $model->nav->missingIn = $choice === 'none' ? null : substr($choice, 2);
        $model->reconcile();
    }

    private function cellStyle(string $name, MatrixColumn $column): int
    {
        if ($this->model->isPending($name, $column->id)) {
            return Style::YELLOW | Style::BOLD;
        }

        $state = $this->model->cell($name, $column->id)?->state;

        return $state === null || $state === CellState::Inherited ? Style::DIM : Style::PLAIN;
    }

    /**
     * The line under the grid: the cursor cell in full, and why its column cannot be edited.
     *
     * @param  list<MatrixColumn>  $columns
     */
    private function info(Frame $frame, int $row, array $columns): void
    {
        $nav = $this->model->nav;

        if ($nav->name === null || $nav->column === null) {
            return;
        }

        $text = $this->model->cellText($nav->name, $nav->column, $frame->width);
        $line = $nav->name.' in '.$nav->column.': '.($text === '' ? 'missing' : $text);
        $frame->put($row, 1, $line);

        foreach ($columns as $column) {
            if ($column->id === $nav->column && ! $column->editable) {
                $frame->put($row, 1 + Text::width($line) + 3, $column->id.' is read-only: '.($column->reason ?? 'no reason given'), Style::YELLOW);
            }
        }
    }

    /** @param  list<array{header: bool, name: string}>  $lines */
    private function position(array $lines, ?string $name): int
    {
        foreach ($lines as $i => $line) {
            if (! $line['header'] && $line['name'] === $name) {
                return $i;
            }
        }

        return 0;
    }
}
