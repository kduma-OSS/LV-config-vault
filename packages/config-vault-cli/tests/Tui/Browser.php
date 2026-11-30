<?php

declare(strict_types=1);

namespace Tests\Tui;

use App\Tui\InputClosed;
use App\Tui\MatrixModel;
use App\Tui\MatrixView;
use App\Tui\Screen;

/**
 * A Screen with a MatrixView as its base view on a FakeTty, the way the controller sets it up. Add keys with $browser->tty->type().
 */
final readonly class Browser
{
    /** Keys as the terminal sends them. ESC is followed by a quiet read, otherwise the next item would be decoded as Alt+key. */
    public const string UP = "\e[A";

    public const string DOWN = "\e[B";

    public const string RIGHT = "\e[C";

    public const string LEFT = "\e[D";

    public const string HOME = "\e[H";

    public const string END = "\e[F";

    public const string PAGE_UP = "\e[5~";

    public const string PAGE_DOWN = "\e[6~";

    public const string DELETE = "\e[3~";

    public const string BACKSPACE = "\x7f";

    public const string ENTER = "\r";

    public const string CTRL_C = "\x03";

    public const array ESC = ["\e", null];

    public function __construct(
        public FakeTty $tty,
        public Screen $screen,
        public MatrixModel $model,
        public MatrixView $view,
        public Clock $clock = new Clock,
    ) {}

    /** @param  bool  $mouse  mouse reporting on (as `tui` starts by default) */
    public static function open(string $dir, int $columns = 100, int $rows = 24, bool $mouse = false): self
    {
        $clock = new Clock;
        $tty = new FakeTty([], $columns, $rows);
        $tty->start();
        $model = new MatrixModel(TuiVault::matrix($dir));
        $view = new MatrixView($model);
        $screen = new Screen($tty, $clock(...));
        $screen->setBase($view, $model->footer(...));

        if ($mouse) {
            $screen->setMouse(true);
        }

        return new self($tty, $screen, $model, $view, $clock);
    }

    /** One run of the matrix: the action returned, or "closed" when the script ran out. */
    public function run(): string
    {
        try {
            return (string) $this->screen->run($this->view);
        } catch (InputClosed) {
            return 'closed';
        }
    }

    /** The cursor as "name/column" ("-" when there is none). */
    public function cursor(): string
    {
        $nav = $this->model->nav;

        return $nav->name === null ? '-' : $nav->name.'/'.$nav->column;
    }

    /** The rows of the last frame with trailing blanks removed. */
    public function screen(): string
    {
        return implode("\n", array_map(rtrim(...), $this->tty->screen()));
    }
}
