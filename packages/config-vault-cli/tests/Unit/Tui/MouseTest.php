<?php

declare(strict_types=1);

use App\Commands\TuiCancelled;
use App\Tui\MatrixView;
use App\Tui\Screen;
use Tests\Tui\Browser as B;
use Tests\Tui\Clock;
use Tests\Tui\FakeTty;
use Tests\Tui\Sgr;
use Tests\Tui\TuiSession as S;
use Tests\Tui\TuiVault;

/*
 * Mouse support on a FakeTty with synthetic SGR reports (Tests\Tui\Sgr): Screen routing, the matrix, the widgets, the editor.
 */

afterEach(fn () => TuiVault::cleanup());

/** default.env with V01..V$count, and environments e1..e$envs that only have a key (every cell inherits). */
function mouseVault(int $count, int $envs): string
{
    $lines = '';

    for ($i = 1; $i <= $count; $i++) {
        $lines .= sprintf("V%02d=value%d\n", $i, $i);
    }

    return TuiVault::make(['default.env' => $lines], array_map(static fn (int $i): string => 'e'.$i, range(1, $envs)));
}

/**
 * A script step: the next read clicks the cell of variable $row in column $column as the screen shows them at that moment ($row
 * null: the column header; $column null: the name). $times clicks in one read (2: a double click).
 */
function clickCell(?string $row, ?string $column, int $times = 1): Closure
{
    return static function (FakeTty $tty) use ($row, $column, $times): void {
        $screen = $tty->screen();
        $x = $column === null ? 1 : Sgr::find($screen, '│ '.$column.' ')[0] + 2;
        $y = $row === null ? 0 : Sgr::find($screen, $row.' ')[1];
        $tty->next(str_repeat(Sgr::click($x, $y), $times));
    };
}

/** A double click as a person makes it: two presses in two reads (see clickCell() for both in one read, which is a paste). */
function doubleClick(?string $row, ?string $column): array
{
    return [clickCell($row, $column), clickCell($row, $column)];
}

/** A script step that records the browser's cursor. */
function mouseCursor(B $b, array &$log): Closure
{
    return static function () use ($b, &$log): void {
        $log[] = $b->cursor();
    };
}

/**
 * Runs $fn with a Screen (mouse on unless $mouse is false, controlled clock) on a FakeTty playing $script.
 *
 * @return array{0: mixed, 1: FakeTty}
 */
function mouseScreen(array $script, Closure $fn, bool $mouse = true, int $columns = 80, int $rows = 24): array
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

// ---------- the matrix ----------

it('selects the clicked cell, row name and column header, and ignores section rows, the rule and empty space', function (): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $log = [];
    $b->tty->type(
        clickCell('MAIL_HOST', 'staging'), mouseCursor($b, $log),
        clickCell('EMPTY', null), mouseCursor($b, $log),           // the name: that row, same column
        clickCell(null, 'production'), mouseCursor($b, $log),      // the header: that column, same row
        Sgr::click(2, 2), mouseCursor($b, $log),                   // "§ App"
        Sgr::click(30, 2), mouseCursor($b, $log),                  // the section row under a column
        Sgr::click(30, 1), mouseCursor($b, $log),                  // the rule
        Sgr::click(30, 18), mouseCursor($b, $log),                 // below the last variable
        Sgr::click(5, 21), mouseCursor($b, $log),                  // the info line
        Sgr::click(0, 23), mouseCursor($b, $log),                  // the footer, left of its first button
        'q',
    );

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($log)->toBe([
            'MAIL_HOST/staging',
            'EMPTY/staging',
            'EMPTY/production',
            'EMPTY/production', 'EMPTY/production', 'EMPTY/production', 'EMPTY/production', 'EMPTY/production', 'EMPTY/production',
        ]);
});

it('hits the right cell after scrolling both ways and after a resize', function (): void {
    $b = B::open(mouseVault(40, 9), 60, 16, mouse: true);
    $log = [];
    $b->tty->type(
        'G', B::END, null,
        clickCell('V35', 'e7'), mouseCursor($b, $log),
        clickCell('V38', null), mouseCursor($b, $log),
        'g', B::HOME, null,
        clickCell('V04', 'e2'), mouseCursor($b, $log),
        static fn (FakeTty $t) => $t->resize(100, 30), null,
        'G', B::END, null,
        clickCell('V30', 'e6'), mouseCursor($b, $log),
        'q',
    );

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($log)->toBe(['V35/e7', 'V38/e7', 'V04/e2', 'V30/e6']);
});

it('opens the cell on a double click, not on a slow second click or a double click on a name', function (): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $b->tty->type(
        clickCell('APP_DEBUG', 'staging'), $b->clock->after(0.5), clickCell('APP_DEBUG', 'staging'),   // too slow
        $b->clock->after(0.1), clickCell('LONG', null), clickCell('LONG', null),   // a name
        clickCell('EMPTY', 'default'), $b->clock->after(0.3), clickCell('EMPTY', 'default'),
    );

    expect($b->run())->toBe(MatrixView::OPEN)->and($b->cursor())->toBe('EMPTY/default');

    // both presses in one read are a paste: they select, they do not open
    $b->tty->type(clickCell('MAIL_PORT', 'staging', 2), 'q');

    expect($b->run())->toBe(MatrixView::QUIT)->and($b->cursor())->toBe('MAIL_PORT/staging');

    // the paste selected the cell; a click from a later read on it is the second press of a double click
    $b->tty->type(clickCell('MAIL_PORT', 'staging', 2), clickCell('MAIL_PORT', 'staging'));

    expect($b->run())->toBe(MatrixView::OPEN);
});

it('moves the cursor three rows per wheel report, and a column with Shift or a tilt', function (): void {
    $b = B::open(mouseVault(20, 4), mouse: true);
    $log = [];
    $b->tty->type(
        Sgr::wheel('down'), mouseCursor($b, $log),
        Sgr::wheel('down').Sgr::wheel('down').Sgr::wheel('down'), mouseCursor($b, $log),   // one read, nothing dropped
        Sgr::wheel('up'), mouseCursor($b, $log),
        Sgr::wheel('right'), mouseCursor($b, $log),
        Sgr::wheel('down', shift: true), mouseCursor($b, $log),
        Sgr::wheel('up', shift: true), mouseCursor($b, $log),
        Sgr::wheel('left'), mouseCursor($b, $log),
        'q',
    );

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($log)->toBe(['V04/default', 'V13/default', 'V10/default', 'V10/e1', 'V10/e2', 'V10/e1', 'V10/default']);
});

it('ignores releases, other buttons and every report while the mouse is off', function (): void {
    $b = B::open(TuiVault::sample());
    $log = [];
    $b->tty->type(
        clickCell('MAIL_HOST', 'staging'), clickCell('MAIL_HOST', 'staging'), Sgr::wheel('down'), "\e[M !!", mouseCursor($b, $log),
        static fn () => $b->screen->setMouse(true),
        Sgr::release(30, 11), Sgr::press(30, 11, 2), Sgr::press(30, 11, 1), mouseCursor($b, $log),
        'q',
    );

    expect($b->run())->toBe(MatrixView::QUIT)->and($log)->toBe(['API_TOKEN/default', 'API_TOKEN/default']);
});

it('keeps the paste guard: a read of typed keys and a click is dropped whole, a click with one key is not', function (): void {
    $b = B::open(TuiVault::sample(), mouse: true);
    $log = [];
    $b->tty->type(
        'jj'.Sgr::click(30, 11), mouseCursor($b, $log),           // "jj" repeats a key: fine, and the click lands
        Sgr::click(30, 4).'aq', mouseCursor($b, $log),            // looks pasted: neither the keys nor the click count
        'j'.Sgr::click(30, 5), mouseCursor($b, $log),
        'q',
    );

    expect($b->run())->toBe(MatrixView::QUIT)->and($log)->toBe(['MAIL_PORT/default', 'MAIL_PORT/default', 'APP_NAME/default']);
});

it('does not hit rows a long status message covers', function (): void {
    $b = B::open(mouseVault(40, 1), 60, 24, mouse: true);
    $log = [];
    $b->tty->type(
        static fn () => $b->screen->status(str_repeat('a long message that wraps ', 6)), null,
        Sgr::click(1, 20), mouseCursor($b, $log),
        Sgr::click(1, 19), mouseCursor($b, $log),
        'q',
    );

    expect($b->run())->toBe(MatrixView::QUIT)->and($log)->toBe(['V01/default', 'V18/default']);
});

it('toggles mouse reporting with M, says so and switches the hints and the help', function (): void {
    $b = B::open(TuiVault::sample(), rows: 28, mouse: true);
    $snaps = [];
    $snap = static function () use ($b, &$snaps): void {
        $snaps[] = $b->screen();
    };
    $b->tty->type($snap, 'M', $snap, '?', $snap, 'q', 'M', $snap, '?', 'G', $snap, 'q', 'q');   // G: the end of the help

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($b->tty->mouseSwitches())->toBe([true, false, true])
        ->and($snaps[0])->toContain('Enter open  a add  s save')->toContain('Tab menu  q quit')
        ->and($snaps[1])->toContain('Mouse off.', '↑↓←→ move  Enter open  / find  ? help  q quit')->and($snaps[1])->not->toContain('Tab menu')
        ->and($snaps[2])->toContain('Mouse on or off')->and($snaps[2])->not->toContain('Double click')
        ->and($snaps[3])->toContain('Mouse on: hold Shift (Option on macOS) to select text.')->toContain('Tab menu  q quit')
        ->and($snaps[4])->toContain('Double click')->toContain('Open the cell (like Enter)')->toContain('Click a button, or use the key shown next to it.');
});

// ---------- lists, scroll views, fields ----------

it('selects a picker entry on the first click and chooses it on a second click, however late', function (): void {
    $b = B::open(TuiVault::sample(), rows: 28, mouse: true);
    $snaps = [];
    $b->tty->type(
        'c',
        Sgr::at('default + staging'), static function () use ($b, &$snaps): void {
            $snaps[] = $b->screen();
        },
        Sgr::click(0, 0), Sgr::click(2, 22), $b->clock->after(5.0),   // outside the box: nothing
        Sgr::at('default + staging'), 'q',
    );

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($snaps[0])->toContain('│   All columns')->toContain('│ › default + staging and its variants')
        ->and($b->model->nav->shownAll)->toBeFalse()->and($b->model->nav->shownEnv)->toBe('staging');
});

it('never chooses the entry selected by default or by the keyboard on one click', function (): void {
    [$result, $tty] = mouseScreen([
        Sgr::at('No'), Sgr::at('Yes'), B::UP, Sgr::at('No'), B::DOWN, Sgr::at('Yes'), Sgr::at('Yes'),
    ], static fn (Screen $s): string => $s->confirm('Discard?') ? 'yes' : 'no');

    // "No" (default) clicked: selected again, not chosen; "Yes" clicked, then the keyboard forgets the click
    expect($result)->toBe('yes')->and($tty->transcript())->toContain('› Yes');
});

it('moves the picker selection with the wheel', function (): void {
    [$result] = mouseScreen([Sgr::wheel('down'), Sgr::wheel('down'), Sgr::wheel('down'), Sgr::wheel('up'), B::ENTER],
        static fn (Screen $s): string => $s->pick('Pick', ['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma', 'd' => 'Delta']));

    expect($result)->toBe('c');
});

it('scrolls a scroll view with the wheel', function (): void {
    $lines = array_map(static fn (int $i): string => sprintf('line %02d', $i), range(1, 60));
    $first = [];
    // the first line shown in the box
    $snap = static function (FakeTty $t) use (&$first): void {
        $first[] = substr($t->screen()[Sgr::find($t->screen(), 'line ')[1]], (int) strpos($t->screen()[Sgr::find($t->screen(), 'line ')[1]], 'line '), 7);
    };
    mouseScreen([$snap, Sgr::wheel('down'), Sgr::wheel('down'), $snap, Sgr::wheel('up'), $snap, Sgr::click(30, 5), $snap, B::ENTER],
        static fn (Screen $s): bool => $s->show('Long', $lines));

    expect($first)->toBe(['line 01', 'line 07', 'line 04', 'line 04']);
});

it('moves the cursor of a field to the clicked character, wide glyphs and a scrolled field included', function (string $default, string $at, int $dx, string $expected): void {
    [$result] = mouseScreen([Sgr::at($at, $dx), 'X', B::ENTER], static fn (Screen $s): string => $s->text('Value', $default));

    expect($result)->toBe($expected);
})->with([
    'ascii' => ['abcdef', 'abcdef', 2, 'abXcdef'],
    'past the end' => ['abc', 'abc', 20, 'abcX'],
    'wide glyph, its second cell' => ['日本語ab', '日本語ab', 3, '日X本語ab'],
    'scrolled field' => [str_repeat('x', 100).'TAIL', 'TAIL', 1, str_repeat('x', 100).'TXAIL'],
]);

it('ignores clicks outside the field and the wheel in it, and never types a report', function (bool $mouse): void {
    [$result, $tty] = mouseScreen([
        Sgr::click(0, 0), Sgr::wheel('up', 30, 11), Sgr::press(30, 11, 2), "\e[M !!", 'x', B::ENTER,
    ], static fn (Screen $s): string => $s->text('Value', 'ab'), $mouse);

    expect($result)->toBe('abx')->and($tty->transcript())->not->toMatch('/<0|!!/');
})->with(['mouse on' => [true], 'mouse off' => [false]]);

it('keeps a secret field secret: a click moves the cursor, no report reaches a frame', function (): void {
    [$result, $tty] = mouseScreen([
        'Q', 'W', 'J', 'K', Sgr::at('••••', 1), 'Z', Sgr::wheel('down', 30, 11), Sgr::click(0, 0), B::ENTER,
    ], static fn (Screen $s): string => $s->secret('Secret'));

    expect($result)->toBe('QZWJK')
        ->and(str_replace('[ OK ]', '', $tty->transcript()))->not->toMatch('/[QZJK<]|65;/')
        ->and($tty->transcript())->toContain('•••••');
});

it('moves the cursor of a text area to the clicked line and column, or by the wheel', function (): void {
    [$result] = mouseScreen([
        Sgr::at('two', 1), 'X', Sgr::wheel('down'), 'Y', Sgr::wheel('up'), Sgr::at('one', 10), 'Z',
        Sgr::wheel('down'), Sgr::wheel('down'), "\x13",
    ], static fn (Screen $s): string => $s->textarea('Comment', "one\ntwo\nthree"));

    expect($result)->toBe("oneZ\ntXwo\nthYree");
});

// ---------- the editor ----------

it('does nothing on a click outside a confirmation, selects on the first click, discards only on the second', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $snaps = [];
    $s->keys(
        [...$s->open('MAIL_HOST', 'staging'), ...S::choose('plain value'), S::CTRL_U, 'x', B::ENTER],
        S::DISCARD,
        Sgr::click(0, 0), Sgr::click(1, 3), Sgr::click(119, 27),
        $s->step(static function (S $s) use (&$snaps): void {
            $snaps[] = [$s->queue()->count(), S::entries($s->screen())];
        }),
        Sgr::at('Yes'),
        $s->step(static function (S $s) use (&$snaps): void {
            $snaps[] = [$s->queue()->count(), S::entries($s->screen())];
        }),
        $s->clock->after(3.0), Sgr::at('Yes'),
        $s->step(static function (S $s) use (&$snaps): void {
            $snaps[] = [$s->queue()->count(), $s->screen()];
        }),
        S::QUIT,
    );

    expect($s->run())->toBe(0)
        ->and($snaps[0])->toBe([1, ['› No', 'Yes']])
        ->and($snaps[1])->toBe([1, ['No', '› Yes']])
        ->and($snaps[2][0])->toBe(0)->and($snaps[2][1])->toContain('Discarded.');
});

it('opens the cell panel on a double click in the editor', function (): void {
    $s = new S(TuiVault::seed(), mouse: true);
    $snap = null;
    $s->keys(doubleClick('MAIL_HOST', 'staging'), $s->snap($snap), B::ESC, S::QUIT);

    expect($s->run())->toBe(0)->and($snap)->toContain('MAIL_HOST in staging')->toContain('Change the plain value');
});

// ---------- two presses in one read (a paste) ----------

/** A script step: the next read holds a click on $text $times over, as one paste of reports would. */
function clicksTogether(string $text, int $times = 2, string $before = ''): Closure
{
    return static function (FakeTty $tty) use ($text, $times, $before): void {
        $tty->next($before.str_repeat(Sgr::on($tty, $text), $times));
    };
}

it('never chooses a picker entry with two presses of one read, with or without a paste in front', function (string $before): void {
    // 1) the guard of a modal over a base view, 2) the picker alone: its own read check
    $s = new S(TuiVault::seed(), mouse: true);
    $snap = null;
    $count = null;
    $s->keys(
        [...$s->open('MAIL_HOST', 'staging'), ...S::choose('plain value'), S::CTRL_U, 'x', B::ENTER],
        S::DISCARD,
        clicksTogether('Yes', 2, $before), $s->snap($snap),
        $s->step(static function (S $s) use (&$count): void {
            $count = $s->queue()->count();
        }),
        B::ESC, S::QUIT,
    );

    $s->run();

    expect($snap)->toContain('Discard')->and($count)->toBe(1);

    [$result, $tty] = mouseScreen([clicksTogether('Yes', 2, $before), "\e", null], static fn (Screen $s): bool => $s->confirm('Discard?'));

    expect($result)->toBe('cancelled')->and($tty->transcript())->toContain('› Yes');
})->with(['two presses' => [''], 'after a paste' => ["\e[200~y\e[201~"]]);

it('chooses a picker entry with presses of two reads', function (): void {
    [$result] = mouseScreen([Sgr::at('Yes'), Sgr::at('Yes')], static fn (Screen $s): bool => $s->confirm('Discard?'));

    expect($result)->toBeTrue();

    // the first press of a read selects, the next read's press chooses: a press that was ignored for being a second one does not count
    [$result] = mouseScreen([clicksTogether('Yes'), Sgr::at('Yes')], static fn (Screen $s): bool => $s->confirm('Discard?'));

    expect($result)->toBeTrue();
});

it('opens the cell that was the cursor before the double click, not the neighbour a scroll moved under the pointer', function (): void {
    $b = B::open(mouseVault(5, 12), 60, 16, mouse: true);
    $log = [];
    // the column cut off by the right edge ("e11" at 60 columns): its first click scrolls it into view, the same cell then shows another (the second click is at the same x, y)
    $x = null;
    $clickPartly = static function (FakeTty $tty) use (&$x): void {
        $x ??= Sgr::find($tty->screen(), '│ e11')[0] + 2;
        $tty->next(Sgr::click($x, 3));
    };
    $b->tty->type($clickPartly, mouseCursor($b, $log), $clickPartly, mouseCursor($b, $log), 'q');

    expect($b->run())->toBe(MatrixView::QUIT)->and($log)->toBe(['V02/e11', 'V02/e12']);
});
