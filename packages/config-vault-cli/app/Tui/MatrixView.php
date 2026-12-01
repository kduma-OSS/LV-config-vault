<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use App\Matrix\CellState;
use App\Matrix\MatrixColumn;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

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
 * the rule, the info line and empty space ignore clicks. Hit-testing uses the geometry of the last draw(). The footer is a row of
 * buttons (footerButtons(), laid out by Screen), each handled as the key it shows.
 *
 * Tab (or the footer button "Tab menu") opens the Actions menu: every binding with a "menu" entry, built from BINDINGS, with its key;
 * choosing one is handled as that key (handle() gets the key itself), so the menu does exactly what the key does.
 *
 * @internal
 */
final class MatrixView implements FooterButtons
{
    public const string OPEN = 'open';

    public const string ADD = 'add';

    public const string SECTIONS = 'sections';

    public const string UNDO = 'undo';

    public const string DISCARD = 'discard';

    public const string SAVE = 'save';

    public const string SIGN = 'sign';

    public const string QUIT = 'quit';

    public const string INTERRUPT = 'interrupt';

    /**
     * Every key of the matrix, in the order of the help screen. "keys" are Key names, or "char:<c>" for a typed character; a
     * binding with an "action" ends run() with that action, the others are handled here (see handle()). Later stages add rows here.
     * "menu" is the entry of the binding in the Actions menu (Tab; its first key is what the entry presses), null for none: every
     * binding that returns an action or opens something has one, moves and Ctrl+C (Quit is there) do not.
     */
    public const string DESCRIPTION = 'description';

    public const string MOVE = 'move-layout';

    public const string LAYER_STATE = 'layer-state';

    public const string CONVERT = 'convert-commented';

    public const array BINDINGS = [
        ['keys' => [Key::UP, Key::DOWN, Key::LEFT, Key::RIGHT, 'char:k', 'char:j', 'char:h', 'char:l'], 'label' => '↑ ↓ ← →  k j h l', 'help' => 'Move between cells', 'action' => null, 'menu' => null],
        ['keys' => [Key::PAGE_UP, Key::PAGE_DOWN], 'label' => 'PgUp PgDn', 'help' => 'One screen up or down', 'action' => null, 'menu' => null],
        ['keys' => [Key::HOME, Key::END], 'label' => 'Home End', 'help' => 'First or last column', 'action' => null, 'menu' => null],
        ['keys' => ['char:g', 'char:G'], 'label' => 'g G', 'help' => 'First or last variable', 'action' => null, 'menu' => null],
        ['keys' => ['char:/'], 'label' => '/', 'help' => 'Find a variable by name or description', 'action' => null, 'menu' => 'Find a variable'],
        ['keys' => ['char:[', 'char:]'], 'label' => '[ ]', 'help' => 'Previous or next section', 'action' => null, 'menu' => null],
        ['keys' => ['char:c'], 'label' => 'c', 'help' => 'Columns: all, or default + one environment', 'action' => null, 'menu' => 'Choose the columns'],
        ['keys' => ['char:m'], 'label' => 'm', 'help' => 'Show only the variables missing in a column', 'action' => null, 'menu' => 'Show only missing variables'],
        ['keys' => [Key::ENTER], 'label' => 'Enter', 'help' => 'Open the cell: change, remove, comment, reveal', 'action' => self::OPEN, 'menu' => 'Open the cell'],
        ['keys' => ['char:a'], 'label' => 'a', 'help' => 'Add a variable', 'action' => self::ADD, 'menu' => 'Add a variable'],
        ['keys' => ['char:S'], 'label' => 'S', 'help' => 'Choose or edit a layout section', 'action' => self::SECTIONS, 'menu' => 'Layout'],
        ['keys' => ['char:d'], 'label' => 'd', 'help' => 'Edit the selected variable description', 'action' => self::DESCRIPTION, 'menu' => 'Edit description'],
        ['keys' => ['char:v'], 'label' => 'v', 'help' => 'Move the selected variable to a section', 'action' => self::MOVE, 'menu' => 'Move variable to section'],
        ['keys' => ['char:x'], 'label' => 'x', 'help' => 'Enable or disable the selected cell', 'action' => self::LAYER_STATE, 'menu' => 'Enable or disable cell'],
        ['keys' => ['char:C'], 'label' => 'C', 'help' => 'Convert a commented definition for a layer', 'action' => self::CONVERT, 'menu' => 'Convert commented definition'],
        ['keys' => ['char:u'], 'label' => 'u', 'help' => 'Undo a pending change', 'action' => self::UNDO, 'menu' => 'Undo a pending change'],
        ['keys' => ['char:D'], 'label' => 'D', 'help' => 'Discard all pending changes', 'action' => self::DISCARD, 'menu' => 'Discard all pending changes'],
        ['keys' => ['char:s'], 'label' => 's', 'help' => 'Review the pending changes and save them', 'action' => self::SAVE, 'menu' => 'Review and save'],
        ['keys' => ['char:V'], 'label' => 'V', 'help' => 'Sign the environments changed in this session', 'action' => self::SIGN, 'menu' => 'Sign'],
        ['keys' => ['char:q'], 'label' => 'q', 'help' => 'Quit (asks first when changes are pending)', 'action' => self::QUIT, 'menu' => 'Quit'],
        ['keys' => ['ctrl-c'], 'label' => 'Ctrl+C', 'help' => 'Quit; pressed again after a declined quit, discards and quits', 'action' => self::INTERRUPT, 'menu' => null],
        ['keys' => ['char:M'], 'label' => 'M', 'help' => 'Mouse on or off (while on, hold Shift to select text)', 'action' => null, 'menu' => 'Mouse on or off'],
        ['keys' => [Key::TAB], 'label' => 'Tab', 'help' => 'Actions menu: every action, with its key', 'action' => null, 'menu' => null],
        ['keys' => ['char:?'], 'label' => '?', 'help' => 'This help', 'action' => null, 'menu' => 'Help: every key'],
        ['keys' => [], 'label' => 'Esc', 'help' => 'Step back in a panel or field (nothing on the matrix)', 'action' => null, 'menu' => null],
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

    /** The line under the help table while the mouse is on. */
    private const string BUTTON_HELP = 'Click a button, or use the key shown next to it.';

    /**
     * Geometry of the last draw, for hit-testing clicks.
     *
     * @var ?array{layout: MatrixLayout, lines: list<array{header: bool, name: string, subsection?: bool, heading?: bool, separator?: bool}>, ids: list<string>, last: int, width: int}
     */
    private ?array $drawn = null;

    /** @var list<array{from:int,to:int,name:string}> */
    private array $tabs = [];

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
        $description = $frame->width < 80 && $nav->name !== null ? $model->description($nav->name) : '';
        $layout = MatrixLayout::fit(
            $frame->width,
            $rows,
            max([4, ...array_map(static fn (array $line): int => $line['header'] ? 0 : (isset($line['subsection']) ? 2 : 0) + Text::width($line['name']), $lines)]),
            $longestCell,
            count($columns),
            count($lines),
            $cursorRow,
            $cursorColumn,
            $this->top,
            $this->left,
            $cursorRow > 0 && $lines[$cursorRow - 1]['header'],
            $description !== '',
            array_any($names, static fn (string $name): bool => $model->description($name) !== ''),
        );
        [$this->top, $this->left] = [$layout->top, $layout->left];
        $this->page = max(1, $layout->rows - 1);
        $last = min(count($columns), $layout->left + $layout->columns + 1);
        $this->drawn = ['layout' => $layout, 'lines' => array_slice($lines, $layout->top, $layout->rows), 'ids' => $ids, 'last' => $last, 'width' => $frame->width];

        // header and rule
        $frame->put(0, 0, 'Name', Style::BOLD);
        if ($layout->descriptionWidth > 0) {
            $frame->put(0, $layout->nameWidth + 1, 'Description', Style::BOLD);
        }
        $frame->put(1, 0, str_repeat('─', $frame->width), Style::DIM);

        for ($i = $layout->left; $i < $last; $i++) {
            $x = $layout->x($i);
            $style = Style::BOLD | ($columns[$i]->editable ? 0 : Style::DIM) | ($i === $cursorColumn && $nav->name !== null ? Style::UNDERLINE : 0);
            $frame->put(0, $x, '│', Style::DIM);
            $frame->put(0, $x + 2, Text::clip(self::header($columns[$i]), $layout->cellWidth), $style);
            $frame->put(1, $x, '┼', Style::DIM);
        }

        $this->drawTabs($frame, $names);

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

            if (isset($line['separator'])) { // a thin rule between the variables of a group
                $frame->put($y, 0, str_repeat('╌', min(40, max(1, $layout->nameWidth - 2))), Style::DIM);

                continue;
            }

            if (isset($line['heading'])) { // a heading inside a group: a dim line, no cursor stop
                $frame->put($y, 0, Text::clip('  · '.OutputSafe::clean(mb_scrub($line['name'], 'UTF-8'), ' ', false), max(1, $frame->width - 1)), Style::DIM | Style::BOLD);

                continue;
            }

            if ($line['header']) {
                $title = (isset($line['subsection']) ? '  └ ' : '§ ').($line['name'] === '' ? 'Unassigned' : $line['name']);
                $frame->put($y, 0, $title, Style::BOLD | Style::CYAN);

                if (isset($line['note']) && ($room = $frame->width - Text::width($title) - 4) > 4) { // the first line of the note, plain text
                    $first = explode("\n", $line['note'])[0];
                    $frame->put($y, Text::width($title) + 3, Text::clip(OutputSafe::clean(mb_scrub($first, 'UTF-8'), ' ', false), $room), Style::DIM);
                }

                continue;
            }

            $name = $line['name'];
            $selectedRow = $name === $nav->name;
            $frame->put($y, 0, Text::clip((isset($line['subsection']) ? '  ' : '').$name, $layout->nameWidth), $selectedRow ? Style::BOLD | Style::UNDERLINE : Style::PLAIN);

            if ($layout->descriptionWidth > 0) {
                $style = $model->hasDescription($name) ? Style::PLAIN : Style::DIM;
                $frame->put($y, $layout->nameWidth + 1, Text::clip($model->description($name), $layout->descriptionWidth - 1), $style);
            }

            for ($i = $layout->left; $i < $last; $i++) {
                $x = $layout->x($i);
                $id = $columns[$i]->id;
                $style = $this->cellStyle($name, $columns[$i]) | ($selectedRow && $id === $nav->column ? Style::REVERSE : 0);
                $frame->put($y, $x, '│', Style::DIM);
                $frame->put($y, $x + 1, ' '.Text::cell($model->cellText($name, $id, $layout->cellWidth), $layout->cellWidth).' ', $style);
            }
        }

        $this->info($frame, $rows - 1 - (int) ($description !== ''), $columns);
        if ($description !== '') {
            $frame->put($rows - 1, 1, $description, $model->hasDescription((string) $nav->name) ? Style::PLAIN : Style::DIM);
        }
    }

    /** @param list<string> $names visible variables in layout order */
    private function drawTabs(Frame $frame, array $names): void
    {
        $this->tabs = [];
        $model = $this->model;
        if ($model->nav->name === null) {
            return;
        }

        $sections = $model->queue->names($model->matrix);
        $active = $sections[$model->nav->name] ?? '';
        $starts = [];
        foreach ($names as $name) {
            $starts[$sections[$name] ?? ''] ??= $name;
        }
        if (count($starts) === 1 && $active === '') {
            return;
        }

        $labels = [];
        foreach ($starts as $section => $name) {
            $labels[$section] = ' '.Text::clip($section === '' ? 'Unassigned' : (string) $section, 22).' ';
        }
        if (Text::width(implode(' ', $labels)) > $frame->width) {
            $labels = [$active => $labels[$active]];
        }

        $frame->put(1, 0, str_repeat(' ', $frame->width));
        $at = 0;
        foreach ($labels as $section => $label) {
            $width = Text::width($label);
            $frame->put(1, $at, $label, (string) $section === $active ? Style::BOLD | Style::REVERSE : Style::DIM);
            $this->tabs[] = ['from' => $at, 'to' => $at + $width, 'name' => $starts[$section]];
            $at += $width + 1;
        }
    }

    public function handle(Key $key, Screen $screen): ?Done
    {
        $id = $key->name === Key::CHAR ? 'char:'.$key->text : $key->name;

        foreach (self::BINDINGS as $binding) {
            if ($binding['action'] !== null && in_array($id, $binding['keys'], true)) {
                return $binding['action'] === self::OPEN && $this->model->nav->name === null ? null : new Done($binding['action']);
            }
        }

        if ($id === Key::TAB) {
            return $this->menu($screen);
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
            'char:[' => $nav->moveSection($model->matrix, $model->queue, -1),
            'char:]' => $nav->moveSection($model->matrix, $model->queue, 1),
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

        if ($event->y === 1) {
            foreach ($this->tabs as $tab) {
                if ($event->x >= $tab['from'] && $event->x < $tab['to']) {
                    $nav->select($model->matrix, $model->queue, $tab['name']);

                    return null;
                }
            }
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

    public function footerButtons(): array
    {
        $sign = $this->model->needsSigning() ? [['key' => 'V', 'label' => 'sign', 'press' => new Key(Key::CHAR, 'V'), 'priority' => 2]] : [];

        return [
            ['key' => 'Enter', 'label' => 'open', 'press' => new Key(Key::ENTER), 'priority' => 3],
            ['key' => 'a', 'label' => 'add', 'press' => new Key(Key::CHAR, 'a'), 'priority' => 6],
            ['key' => 's', 'label' => 'save', 'press' => new Key(Key::CHAR, 's'), 'priority' => 2],
            ...$sign,
            ['key' => 'u', 'label' => 'undo', 'press' => new Key(Key::CHAR, 'u'), 'priority' => 5],
            ['key' => 'D', 'label' => 'discard', 'press' => new Key(Key::CHAR, 'D'), 'priority' => 4],
            ['key' => '/', 'label' => 'find', 'press' => new Key(Key::CHAR, '/'), 'priority' => 7],
            ['key' => '?', 'label' => 'help', 'press' => new Key(Key::CHAR, '?'), 'priority' => 8],
            ['key' => 'Tab', 'label' => 'menu', 'press' => new Key(Key::TAB), 'priority' => 0],
            ['key' => 'S', 'label' => 'layout', 'press' => new Key(Key::CHAR, 'S'), 'priority' => 9],
            ['key' => 'd', 'label' => 'description', 'press' => new Key(Key::CHAR, 'd'), 'priority' => 10],
            ['key' => 'v', 'label' => 'move', 'press' => new Key(Key::CHAR, 'v'), 'priority' => 11],
            ['key' => 'q', 'label' => 'quit', 'press' => new Key(Key::CHAR, 'q'), 'priority' => 1],
        ];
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
        $lines = array_map(static fn (array $b): string => Text::cell($b['label'], $width).'  '.$b['help'], $rows);

        return $mouse ? [...$lines, '', self::BUTTON_HELP] : $lines;
    }

    /**
     * The Actions menu, from BINDINGS: what changes something first, then what shows something, Quit last (in the order of BINDINGS
     * within each group), every entry with its key.
     *
     * @return array<string, string> option key ("b" + index into BINDINGS) => label
     */
    public static function menuEntries(): array
    {
        $entries = array_filter(self::BINDINGS, static fn (array $b): bool => $b['menu'] !== null);
        $group = static fn (array $b): int => match ($b['action']) {
            null => 1,
            self::QUIT => 2,
            default => 0,
        };
        $order = array_keys($entries);
        usort($order, static fn (int $a, int $b): int => [$group($entries[$a]), $a] <=> [$group($entries[$b]), $b]);
        $width = max(array_map(static fn (array $b): int => Text::width((string) $b['menu']), $entries));
        $options = [];

        foreach ($order as $i) {
            $options['b'.$i] = Text::cell((string) $entries[$i]['menu'], $width).'  '.$entries[$i]['label'];
        }

        return $options;
    }

    /** The key a binding's menu entry presses: its first key, as the terminal would have delivered it. */
    public static function bindingKey(int $index): Key
    {
        $id = self::BINDINGS[$index]['keys'][0];

        return str_starts_with($id, 'char:') ? new Key(Key::CHAR, substr($id, 5)) : new Key($id);
    }

    /** Opens the Actions menu and handles the chosen entry as its key; Esc closes the menu and changes nothing. */
    private function menu(Screen $screen): ?Done
    {
        try {
            $choice = $screen->pick('Actions', self::menuEntries());
        } catch (TuiCancelled) {
            return null;
        }

        return $this->handle(self::bindingKey((int) substr($choice, 1)), $screen);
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
            $description = $model->description($name);
            $options['n:'.$name] = $name.($description === '' ? '' : ' · '.$description);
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
        if ($this->model->row($name)?->disabledOnly) {
            return Style::DIM;
        }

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
        $cell = $this->model->cell($nav->name, $nav->column);
        if ($cell?->disabled !== null) {
            $line .= ' · disabled: '.MatrixLayout::disabledText($cell->disabled);
        }
        $frame->put($row, 1, $line);

        foreach ($columns as $column) {
            if ($column->id === $nav->column && ! $column->editable) {
                $frame->put($row, 1 + Text::width($line) + 3, $column->id.' is read-only: '.($column->reason ?? 'no reason given'), Style::YELLOW);
            }
        }
    }

    /** @param  list<array{header: bool, name: string, subsection?: bool, heading?: bool, separator?: bool}>  $lines */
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
