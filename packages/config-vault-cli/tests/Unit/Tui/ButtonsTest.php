<?php

declare(strict_types=1);

use App\Commands\TuiCancelled;
use App\Editor\CellRevealer;
use App\Editor\KeyTtl;
use App\Tui\Frame;
use App\Tui\MatrixView;
use App\Tui\Screen;
use App\Tui\SecretReveal;
use App\Tui\TextInput;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use Tests\Tui\Browser as B;
use Tests\Tui\Clock;
use Tests\Tui\FakeTty;
use Tests\Tui\Sgr;
use Tests\Tui\TuiSession as S;
use Tests\Tui\TuiVault;

/*
 * Buttons (App\Tui\Buttons) on a FakeTty with synthetic SGR reports: the footer of the matrix, the Actions menu, the buttons of the
 * modals, the PIN-free reveal view, the safety rules for clicks on them, and whole sessions made with the mouse alone.
 */

afterEach(function (): void {
    TuiVault::cleanup();
    gc_collect_cycles();
});

/**
 * Runs $fn with a Screen (mouse on unless $mouse is false, controlled clock) on a FakeTty playing $script.
 *
 * @return array{0: mixed, 1: FakeTty}
 */
function buttonScreen(array $script, Closure $fn, bool $mouse = true, int $columns = 100, int $rows = 24): array
{
    $tty = new FakeTty($script, $columns, $rows);
    $tty->start();
    $screen = new Screen($tty, (new Clock)(...));
    $screen->setMouse($mouse);

    try {
        return [$fn($screen), $tty];
    } catch (TuiCancelled) {
        return ['cancelled', $tty];
    }
}

/** A script step: the next read clicks the cell of variable $row in column $column as the screen shows them then. */
function buttonCell(string $row, string $column): Closure
{
    return static function (FakeTty $tty) use ($row, $column): void {
        $screen = $tty->screen();
        $tty->next(Sgr::click(Sgr::find($screen, '│ '.$column.' ')[0] + 2, Sgr::find($screen, $row.' ')[1]));
    };
}

/** A script step: the next read holds the presses on $texts (in that order) and $tail, all in one read. */
function oneRead(array $texts, string $tail = ''): Closure
{
    return static function (FakeTty $tty) use ($texts, $tail): void {
        $tty->next(implode('', array_map(static fn (string $t): string => Sgr::on($tty, $t), $texts)).$tail);
    };
}

/** A session with one queued change (MAIL_HOST in staging = "x"), typed. */
function buttonQueued(S $s): array
{
    return [...$s->open('MAIL_HOST', 'staging'), ...S::choose('plain value'), S::CTRL_U, 'x', B::ENTER];
}

/** The bottom row of the last frame, trailing blanks removed. */
function footerOf(FakeTty $tty): string
{
    $screen = $tty->screen();

    return rtrim((string) end($screen));
}

// ---------- the footer ----------

it('shows the footer buttons with the mouse on, the key out of the reverse bar and the label in it', function (): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $b->tty->type('q');
    $b->run();
    $frame = $b->tty->frames()[array_key_last($b->tty->frames())];
    $footer = substr($frame->diff(null), (int) strpos($frame->diff(null), "\e[24;1H"));

    expect(footerOf($b->tty))->toStartWith(' Enter open  a add  s save  u undo  D discard  / find  ? help  Tab menu  q quit')
        ->and($footer)->toContain("\e[0;1mEnter")->toContain("\e[0;7m open")->toContain("\e[0;1mq\e[0;7m");
});

it('triggers the action of every footer button as its key does', function (string $button, string $expected): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $snap = null;
    $b->tty->type(Sgr::at($button), static function () use ($b, &$snap): void {
        $snap = $b->screen();
    }, ...B::ESC);
    $b->tty->type('q');
    $result = $b->run();

    if (str_starts_with($expected, 'screen:')) {
        expect($result)->toBe(MatrixView::QUIT)->and($snap)->toContain(substr($expected, 7));
    } else {
        expect($result)->toBe($expected);
    }
})->with([
    'Enter open' => ['Enter open', MatrixView::OPEN],
    'a add' => ['a add', MatrixView::ADD],
    's save' => ['s save', MatrixView::SAVE],
    'u undo' => ['u undo', MatrixView::UNDO],
    'D discard' => ['D discard', MatrixView::DISCARD],
    'q quit' => ['q quit', MatrixView::QUIT],
    '/ find' => ['/ find', 'screen:Find a variable'],
    '? help' => ['? help', 'screen:Keys'],
    'Tab menu' => ['Tab menu', 'screen:Actions'],
]);

it('opens the review on s save, the discard question on D discard, and quits on q quit with nothing queued', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $review = $discard = null;
    $s->keys(buttonQueued($s), Sgr::at('s save'), $s->snap($review), B::ESC, Sgr::at('D discard'), $s->snap($discard), B::ESC);
    $s->keys(S::UNDO, B::ENTER, Sgr::at('q quit'));

    expect($s->run())->toBe(0)
        ->and($review)->toContain(' Review ')->toContain('+MAIL_HOST=x')->toContain('[ Save… ]  [ Back ]')
        ->and($discard)->toContain('Discard 1 pending change(s)?')
        ->and($s->queue()->isEmpty())->toBeTrue();
});

it('drops the footer buttons that do not fit, by priority, and always keeps the menu and quit', function (int $columns, string $footer, array $dropped): void {
    $b = B::open(TuiVault::sample(), $columns, 24, mouse: true);
    $b->tty->type(Sgr::at('Tab menu'), static function () use ($b, &$menu): void {
        $menu = $b->screen();
    }, ...B::ESC);
    $b->tty->type(Sgr::at('q quit'));
    $result = $b->run();
    $last = footerOf($b->tty);

    expect($result)->toBe(MatrixView::QUIT)
        ->and($last)->toStartWith($footer)
        ->and($last)->toEndWith($b->model->footer())
        ->and($menu)->toContain(' Actions ');

    foreach ($dropped as $label) {
        expect($last)->not->toContain($label);
    }
})->with([
    '60 columns' => [60, ' Enter open  s save  Tab menu  q quit', ['a add', 'u undo', 'D discard', '/ find', '? help']],
    '40 columns' => [40, ' Tab menu  q quit', ['Enter open', 's save']],
]);

it('keeps the footer of today with the mouse off: the hints in the reverse bar, nothing clickable', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type(...array_map(static fn (int $x): string => Sgr::click($x, 23), [1, 8, 15, 25, 35, 45, 60]));
    $b->tty->type('q');

    expect($b->run())->toBe(MatrixView::QUIT);

    $hints = '↑↓←→ move  Enter open  / find  ? help  q quit';
    $right = $b->model->footer();
    $frame = $b->tty->frames()[array_key_last($b->tty->frames())];
    $row = substr($frame->diff(null), (int) strpos($frame->diff(null), "\e[24;1H"));

    expect($frame->lines()[23])->toBe(' '.$hints.str_repeat(' ', 100 - 2 - mb_strwidth($hints) - mb_strwidth($right)).$right.' ')
        // one style for the whole row: the reverse bar, nothing bold in it
        ->and(preg_match_all('/\e\[0;[0-9;]*m/', $row, $styles))->toBe(1)->and($styles[0])->toBe(["\e[0;7m"])
        ->and($b->cursor())->toBe('API_TOKEN/default');
});

// ---------- the Actions menu ----------

it('builds the Actions menu from BINDINGS: every binding with a menu entry, every action but Ctrl+C, each with its key', function (): void {
    $entries = MatrixView::menuEntries();
    $withMenu = array_filter(MatrixView::BINDINGS, static fn (array $b): bool => $b['menu'] !== null);

    expect(count($entries))->toBe(count($withMenu))->and(count($entries))->toBe(17);

    foreach (MatrixView::BINDINGS as $i => $binding) {
        if ($binding['action'] !== null && $binding['action'] !== MatrixView::INTERRUPT) {
            expect($binding['menu'])->not->toBeNull($binding['label']);
        }

        if ($binding['menu'] !== null) {
            expect($entries['b'.$i])->toStartWith($binding['menu'])->toEndWith('  '.$binding['label']);
        }
    }

    // changes first, then views, Quit last
    expect(array_map(static fn (string $e): string => trim(explode('  ', $e)[0]), array_values($entries)))->toBe([
        'Open the cell', 'Add a variable', 'Layout', 'Edit description', 'Move variable to section', 'Enable or disable cell', 'Convert commented definition', 'Undo a pending change', 'Discard all pending changes', 'Review and save', 'Sign',
        'Find a variable', 'Choose the columns', 'Show only missing variables', 'Mouse on or off', 'Help: every key', 'Quit',
    ]);
});

it('opens the Actions menu with Tab and with its footer button, lists every entry, and Esc closes it', function (bool $mouse): void {
    $b = B::open(TuiVault::sample(), mouse: $mouse);
    $snap = $after = null;
    $b->tty->type($mouse ? Sgr::at('Tab menu') : "\t", static function () use ($b, &$snap): void {
        $snap = $b->screen();
    }, ...B::ESC);
    $b->tty->type(static function () use ($b, &$after): void {
        $after = $b->screen();
    }, 'q');

    expect($b->run())->toBe(MatrixView::QUIT)->and($snap)->toContain(' Actions ')->and($after)->not->toContain(' Actions ');

    foreach (MatrixView::menuEntries() as $label) {
        expect($snap)->toContain($label);
    }

    expect(str_contains((string) $snap, '[ Choose ]  [ Cancel ]'))->toBe($mouse);
})->with(['keyboard' => [false], 'mouse' => [true]]);

it('does what the key does for the chosen menu entry', function (array $choose, string $expected): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $b->tty->type("\t", ...$choose);

    expect($b->run())->toBe($expected);
})->with([
    'Review and save by its label' => [S::choose('Review'), MatrixView::SAVE],
    'Review and save by two clicks' => [[Sgr::at('Review and save'), Sgr::at('Review and save')], MatrixView::SAVE],
    'Review and save by a click and Choose' => [[Sgr::at('Review and save'), Sgr::at('[ Choose ]')], MatrixView::SAVE],
    'Open the cell by Choose (the first entry)' => [[Sgr::at('[ Choose ]')], MatrixView::OPEN],
    'Quit' => [S::choose('Quit'), MatrixView::QUIT],
    'Discard' => [S::choose('Discard'), MatrixView::DISCARD],
]);

it('runs the views of the menu like their keys: help, columns, the mouse switch', function (): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $help = null;
    $b->tty->type(...["\t", ...S::choose('Help'), static function () use ($b, &$help): void {
        $help = $b->screen();
    }, B::ENTER, "\t", ...S::choose('Choose the columns')]);
    $b->tty->type(...S::choose('staging'));
    $b->tty->type(...["\t", ...S::choose('Mouse')]);
    $b->tty->type('q');

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($help)->toContain(' Keys ')->toContain('Previous or next section')
        ->and($b->model->nav->shownEnv)->toBe('staging')
        ->and($b->tty->mouseSwitches())->toBe([true, false]);
});

it('reviews from the menu in the editor as s does', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $review = null;
    $s->keys(buttonQueued($s), "\t", Sgr::at('Review and save'), Sgr::at('[ Choose ]'), $s->snap($review), B::ESC, S::QUIT, S::YES);

    expect($s->run())->toBe(0)->and($review)->toContain(' Review ')->toContain('+MAIL_HOST=x');
});

// ---------- buttons of the modals ----------

it('submits a text field with [ OK ] and cancels it with [ Cancel ]', function (string $button, mixed $expected): void {
    $snap = null;
    [$result] = buttonScreen(['a', 'b', static function (FakeTty $t) use (&$snap): void {
        $snap = implode("\n", $t->screen());
    }, Sgr::at($button)], static fn (Screen $s): string => $s->text('Value', 'x'));

    expect($result)->toBe($expected)->and($snap)->toContain('│ [ OK ]  [ Cancel ]');
})->with([
    'OK' => ['[ OK ]', 'xab'],
    'Cancel' => ['[ Cancel ]', 'cancelled'],
]);

it('steps back from a field of the editor with [ Cancel ]: nothing queued, back on the matrix', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $after = null;
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('plain value'), 'z', Sgr::at('[ Cancel ]'), $s->snap($after), S::QUIT);

    expect($s->run())->toBe(0)->and($s->queue()->isEmpty())->toBeTrue()->and($after)->toContain('Tab menu')->and($after)->not->toContain('Value of');
});

it('keeps a secret field secret with its buttons: [ OK ] returns the value, [ Cancel ] blanks the buffer as Esc does', function (): void {
    [$result, $tty] = buttonScreen(['Q', 'J', '7', '3', Sgr::at('[ OK ]')], static fn (Screen $s): string => $s->secret('Secret'));

    expect($result)->toBe('QJ73')
        ->and($tty->transcript())->toContain('> ••••')->toContain('[ OK ]  [ Cancel ]')
        ->and($tty->transcript())->not->toMatch('/[QJ73]/');

    foreach (['button' => Sgr::at('[ Cancel ]'), 'key' => "\e"] as $way => $step) {
        $field = new TextInput('Secret', masked: true);
        [$result] = buttonScreen(['z', 'q', $step, null], static fn (Screen $s): mixed => $s->run($field));
        $chars = (new ReflectionProperty(TextInput::class, 'chars'))->getValue($field);

        expect($result)->toBe('cancelled', $way)->and($chars)->toBe([], $way);
    }
});

it('saves a text area with [ Save ] and cancels it with [ Cancel ]', function (string $button, mixed $expected): void {
    $snap = null;
    [$result] = buttonScreen(['a', B::ENTER, 'b', static function (FakeTty $t) use (&$snap): void {
        $snap = implode("\n", $t->screen());
    }, Sgr::at($button)], static fn (Screen $s): string => $s->textarea('Comment', 'x'));

    expect($result)->toBe($expected)->and($snap)->toContain('│ [ Save ]  [ Cancel ]');
})->with([
    'Save' => ['[ Save ]', "xa\nb"],
    'Cancel' => ['[ Cancel ]', 'cancelled'],
]);

it('chooses the selected entry of a list with [ Choose ] and cancels with [ Cancel ]', function (array $script, mixed $expected): void {
    [$result] = buttonScreen($script, static fn (Screen $s): string => $s->pick('Pick', ['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma'], 'b'));

    expect($result)->toBe($expected);
})->with([
    'the preselected entry' => [[Sgr::at('[ Choose ]')], 'b'],
    'a clicked entry' => [[Sgr::at('Gamma'), Sgr::at('[ Choose ]')], 'c'],
    'an entry moved to' => [[B::UP, Sgr::at('[ Choose ]')], 'a'],
    'cancel' => [[Sgr::at('Gamma'), Sgr::at('[ Cancel ]')], 'cancelled'],
]);

it('does not choose the preselected entry of a deliberate list with one click on [ Choose ]', function (): void {
    [$result, $tty] = buttonScreen([Sgr::at('[ Choose ]'), Sgr::at('[ Choose ]'), Sgr::at('Alpha'), Sgr::at('[ Choose ]')],
        static fn (Screen $s): string => $s->pick('Undo which change', ['a' => 'Alpha', 'back' => 'Back'], deliberate: true));

    expect($result)->toBe('a')->and($tty->transcript())->toContain('Click an entry first, then Choose (or click the entry twice).');

    // the keyboard is not touched: Enter takes the preselected entry at once
    [$result] = buttonScreen([B::ENTER], static fn (Screen $s): string => $s->pick('Undo which change', ['a' => 'Alpha', 'back' => 'Back'], deliberate: true));

    expect($result)->toBe('a');
});

it('does not undo a pending change on one click on [ Choose ] of the cell panel or the undo list', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $counts = [];
    $count = $s->step(static function (S $s) use (&$counts): void {
        $counts[] = $s->queue()->count();
    });
    $s->keys(buttonQueued($s), B::ENTER, Sgr::at('[ Choose ]'), $count, B::ESC, S::UNDO, Sgr::at('[ Choose ]'), $count, B::ESC);
    // a click on the entry first: then Choose takes it
    $s->keys(S::UNDO, Sgr::at('Set MAIL_HOST'), Sgr::at('[ Choose ]'), $count, S::QUIT);

    expect($s->run())->toBe(0)->and($counts)->toBe([1, 1, 0]);
});

it('goes on to the save question with [ Save… ] of the review and back with [ Back ], the queue intact', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $confirm = $back = null;
    $s->keys(buttonQueued($s), S::SAVE, Sgr::at('[ Save… ]'), $s->snap($confirm), B::ESC, S::SAVE, Sgr::at('[ Back ]'), $s->snap($back), S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($confirm)->toContain('Save these changes?')->toContain('[ Choose ]  [ Cancel ]')
        ->and($back)->not->toContain(' Review ')->and($back)->toContain('1 pending change(s)')
        ->and($s->file('staging.env'))->toContain('MAIL_HOST=smtp.example.com');
});

it('closes the help with [ Close ]', function (): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $help = $after = null;
    $b->tty->type('?', static function () use ($b, &$help): void {
        $help = $b->screen();
    }, Sgr::at('[ Close ]'), static function () use ($b, &$after): void {
        $after = $b->screen();
    }, 'q');

    expect($b->run())->toBe(MatrixView::QUIT)->and($help)->toContain(' Keys ')->toContain('[ Close ]')->and($after)->not->toContain(' Keys ');
});

it('hides a revealed value with [ Hide ]: the value is in no later frame', function (): void {
    $dir = TuiVault::sample();
    $key = TuiVault::pair($dir)->secretKey();
    $keys = new KeyResolver($dir, static fn (string $name): ?string => $name === 'VAULT_DECRYPTION_KEY_STAGING' ? $key : null, 120);
    $s = new S($dir, reveal: static function (Screen $screen) use ($dir, $keys): Closure {
        $clock = new KeyTtl;

        return (new SecretReveal($screen, new CellRevealer(new Vault($dir), $keys, $clock->touch(...)), $keys, $clock, 300, static fn (string $env): string => 'Resolving '.$env))->reveal(...);
    }, mouse: true);
    $open = null;
    $hidden = 0;
    $s->keys($s->open('API_TOKEN', 'staging'), S::choose('Reveal'), $s->snap($open), $s->step(static function (S $s) use (&$hidden): void {
        $hidden = count($s->tty->frames());
    }), Sgr::at('[ Hide ]'), S::QUIT);

    expect($s->run())->toBe(0)->and($open)->toContain(TuiVault::SECRET)->toContain('[ Hide ]');

    foreach (array_slice($s->tty->frames(), $hidden) as $i => $frame) {
        expect(implode("\n", $frame->lines()))->not->toContain(TuiVault::SECRET, "frame {$i}");
    }

    expect($s->screen())->toContain('was shown once and is hidden again.');
});

// ---------- safety ----------

it('does not press a button with a press that shares its read with a key, a paste, the wheel or another press', function (string $tail): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $b->tty->type(oneRead(['D discard'], $tail), oneRead(['q quit'], $tail), 'q');

    expect($b->run())->toBe(MatrixView::QUIT)->and($b->tty->transcript())->not->toContain('Discard');
})->with([
    'a key' => ['j'],
    'a paste' => ["\e[200~x\e[201~"],
    'the wheel' => [Sgr::wheel('down')],
    'a press elsewhere' => [Sgr::click(50, 1)],
]);

it('does not press a button of a modal with a press that shares its read with anything else', function (): void {
    // the key acts as itself: "x" is typed, [ Cancel ] is not pressed
    [$result] = buttonScreen([oneRead(['[ Cancel ]'], 'x'), oneRead(['[ OK ]'], Sgr::wheel('up')), B::ENTER], static fn (Screen $s): string => $s->text('Value', 'ab'));

    expect($result)->toBe('abx');

    // the wheel selects "Yes", the press on [ Choose ] in the same read does nothing
    [$result, $tty] = buttonScreen([oneRead(['[ Choose ]'], Sgr::wheel('down')), "\e", null], static fn (Screen $s): bool => $s->confirm('Discard?'));

    expect($result)->toBe('cancelled')->and($tty->transcript())->toContain('› Yes');
});

it('never answers Yes with two presses in one read: No then Yes, Yes then Choose', function (array $texts, string $question): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $snap = null;
    $count = null;
    $s->keys(buttonQueued($s), $question === 'save' ? [S::SAVE, B::ENTER] : S::DISCARD);
    $s->keys(Sgr::at('Yes'), oneRead($texts), $s->snap($snap), $s->step(static function (S $s) use (&$count): void {
        $count = $s->queue()->count();
    }), B::ESC, S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($snap)->toContain($question === 'save' ? 'Save these changes?' : 'Discard 1 pending change(s)?')
        ->and($count)->toBe(1)
        ->and($s->file('staging.env'))->toContain('MAIL_HOST=smtp.example.com');
})->with([
    'No, Yes (discard)' => [['No', 'Yes'], 'discard'],
    'Yes, Choose (discard)' => [['Yes', '[ Choose ]'], 'discard'],
    'Yes, Yes (discard)' => [['Yes', 'Yes'], 'discard'],
    'No, Yes (save)' => [['No', 'Yes'], 'save'],
    'Yes, Choose (save)' => [['Yes', '[ Choose ]'], 'save'],
]);

it('answers No to discard, quit and save on a single click on [ Choose ]', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $snaps = [];
    $snap = $s->step(static function (S $s) use (&$snaps): void {
        $snaps[] = [$s->queue()->count(), $s->screen()];
    });
    $s->keys(buttonQueued($s), Sgr::at('D discard'), Sgr::at('[ Choose ]'), $snap);
    $s->keys(Sgr::at('q quit'), Sgr::at('[ Choose ]'), $snap);
    $s->keys(Sgr::at('s save'), Sgr::at('[ Save… ]'), Sgr::at('[ Choose ]'), $snap);
    $s->keys(S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and(array_column($snaps, 0))->toBe([1, 1, 1])
        ->and($snaps[0][1])->not->toContain('Discarded.')
        ->and($snaps[1][1])->toContain('Press Ctrl+C again to discard the changes and quit.')
        ->and($snaps[2][1])->not->toContain('Saved:')
        ->and($s->file('staging.env'))->toContain('MAIL_HOST=smtp.example.com');
});

it('takes no click with the mouse off, on the footer or on where a modal button would be', function (): void {
    $s = new S(TuiVault::seed());
    $count = null;
    $s->keys(buttonQueued($s), S::DISCARD);
    // where [ Choose ] and Yes are with the mouse on: the box has no button row now, so click every row of it, twice
    $rows = array_map(static fn (int $y): string => Sgr::click(56, $y), range(8, 18));
    $s->keys(...$rows, ...$rows, ...array_map(static fn (int $x): string => Sgr::click($x, 29), [1, 10, 20, 40, 60]));
    $s->keys($s->step(static function (S $s) use (&$count): void {
        $count = $s->queue()->count();
    }), B::ESC, S::QUIT, S::YES);

    expect($s->run())->toBe(0)->and($count)->toBe(1)
        ->and($s->tty->transcript())->not->toContain('[ Choose ]')
        ->and($s->tty->transcript())->not->toContain('Discarded.');
});

it('drops a click on a button read after a resize and before the repaint', function (): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $old = [0, 0];
    $b->tty->type(static function (FakeTty $t) use (&$old): void {
        $old = Sgr::find($t->screen(), 'D discard');
        $t->resizeOnRead(60, 24);
    }, static function (FakeTty $t) use (&$old): void {
        $t->next(Sgr::click($old[0], $old[1]));
    }, null, Sgr::at('q quit'));

    expect($b->run())->toBe(MatrixView::QUIT)->and(footerOf($b->tty))->toStartWith(' Enter open  s save  Tab menu  q quit');
});

// ---------- the mouse alone ----------

it('edits, saves and quits with the mouse alone, typing only the value', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $script = [
        buttonCell('MAIL_HOST', 'staging'), $s->clock->after(1.0),
        buttonCell('MAIL_HOST', 'staging'), buttonCell('MAIL_HOST', 'staging'),   // a double click: the panel
        Sgr::at('Change the plain value'), Sgr::at('[ Choose ]'),
        ...S::chars('.new'),
        Sgr::at('[ OK ]'),
        Sgr::at('s save'), Sgr::at('[ Save… ]'),
        Sgr::at('Yes'), Sgr::at('[ Choose ]'),
        Sgr::at('q quit'),
    ];
    $s->keys($script);

    // nothing but clicks (closures that put a report into the next read) and the typed characters
    foreach ($script as $item) {
        expect($item instanceof Closure || in_array($item, ['.', 'n', 'e', 'w'], true))->toBeTrue();
    }

    expect($s->run())->toBe(0)
        ->and($s->file('staging.env'))->toContain("MAIL_HOST=smtp.example.com.new\n")
        ->and($s->queue()->isEmpty())->toBeTrue();
});

it('discards with the mouse alone: D discard, Yes, Choose', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $after = null;
    $s->keys(buttonQueued($s), Sgr::at('D discard'), Sgr::at('Yes'), Sgr::at('[ Choose ]'), $s->snap($after), Sgr::at('q quit'));

    expect($s->run())->toBe(0)->and($after)->toContain('Discarded.')->and($s->queue()->isEmpty())->toBeTrue();
});

it('draws the buttons only on a frame for the mouse', function (): void {
    expect((new Frame(10, 2))->mouse)->toBeFalse()->and((new Frame(10, 2, true))->mouse)->toBeTrue();
});

// ---------- several keys in one read (a paste outside bracketed paste) ----------

it('drops a read of Down and Enter on the discard question: it stays open, nothing is discarded', function (): void {
    $s = new S(TuiVault::seed());
    $snap = null;
    $count = null;
    $s->keys(buttonQueued($s), S::DISCARD, "\e[B\r", $s->snap($snap), $s->step(static function (S $s) use (&$count): void {
        $count = $s->queue()->count();
    }), B::ESC, S::QUIT, S::YES);

    expect($s->run())->toBe(0)->and($snap)->toContain('Discard 1 pending change(s)?')->and(S::entries($snap))->toBe(['› No', 'Yes'])->and($count)->toBe(1);

    [$result] = buttonScreen(["\e[B\r", "\e", null], static fn (Screen $s): bool => $s->confirm('Discard?'), mouse: false);

    expect($result)->toBe('cancelled');
});

it('drops a read that holds Enter, Esc, Tab or a Ctrl key with any other key, itself included', function (string $read): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type('j', $read, null, 'q');

    expect($b->run())->toBe(MatrixView::QUIT)->and($b->cursor())->toBe('APP_NAME/default')->and($b->tty->transcript())->not->toContain(' Actions ');
})->with([
    'Enter Enter' => ["\r\r"],
    'Down Enter' => ["\e[B\r"],
    'Enter Down' => ["\r\e[B"],
    'Tab Tab' => ["\t\t"],
    'Tab Enter' => ["\t\r"],
    'Ctrl+C Ctrl+C' => ["\x03\x03"],
    'Down PgDn' => ["\e[B\e[6~"],
]);

it('does not open a cell and choose in its panel on Enter Enter in one read', function (): void {
    $s = new S(TuiVault::seed());
    $snap = null;
    $s->keys($s->at('MAIL_HOST', 'staging'), "\r\r", $s->snap($snap), S::QUIT);

    expect($s->run())->toBe(0)->and($snap)->not->toContain('MAIL_HOST in staging ')->and($snap)->not->toContain('Value of')->and($s->queue()->isEmpty())->toBeTrue();
});

it('still takes one moving key repeated in one read: Down Down in a list, jjj on the matrix', function (): void {
    [$result] = buttonScreen(["\e[B\e[B", B::ENTER], static fn (Screen $s): string => $s->pick('Pick', ['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma', 'd' => 'Delta']), mouse: false);

    expect($result)->toBe('c');

    $b = B::open(TuiVault::sample());
    $b->tty->type('jjj', 'q');

    expect($b->run())->toBe(MatrixView::QUIT)->and($b->cursor())->toBe('EMPTY/default');
});

it('lets a text field take a typed burst with Enter in one read, as before; keys after the Enter are dropped', function (bool $mouse): void {
    [$result] = buttonScreen(["abc\r"], static fn (Screen $s): string => $s->text('Value'), mouse: $mouse);

    expect($result)->toBe('abc');

    // in the editor: the value is queued, the "q" read with it does not quit
    $s = new S(TuiVault::seed(), mouse: $mouse);
    $snap = null;
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('plain value'), S::CTRL_U, "smtp.burst\rq", $s->snap($snap), S::QUIT, S::YES);

    expect($s->run())->toBe(0)->and($snap)->toContain('smtp.burst *')->and($snap)->toContain('1 pending change(s)');
})->with(['mouse off' => [false], 'mouse on' => [true]]);
