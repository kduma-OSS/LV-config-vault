<?php

declare(strict_types=1);

use App\Commands\TuiCancelled;
use App\Matrix\CellState;
use App\Matrix\MatrixCell;
use App\Tui\Frame;
use App\Tui\MatrixLayout;
use App\Tui\MatrixView;
use App\Tui\Style;
use KDuma\ConfigVault\Structure\StructureWriter;
use Tests\Tui\Browser as B;
use Tests\Tui\FakeTty;
use Tests\Tui\TuiVault;

afterEach(fn () => TuiVault::cleanup());

/** default.env with V01..V$count, and environments e1..e$envs that only have a key (every cell inherits). */
function wideVault(int $count, int $envs): string
{
    $lines = '';

    for ($i = 1; $i <= $count; $i++) {
        $lines .= sprintf("V%02d=value%d\n", $i, $i);
    }

    return TuiVault::make(['default.env' => $lines], array_map(static fn (int $i): string => 'e'.$i, range(1, $envs)));
}

function lastFrame(B $b): Frame
{
    $frames = $b->tty->frames();

    return $frames[count($frames) - 1];
}

/** A script item that records the cursor of the browser into $log. */
function cursorAt(B $b, array &$log): Closure
{
    return function () use ($b, &$log): void {
        $log[] = $b->cursor();
    };
}

it('moves the cursor in every direction, skips section headers and stops at the edges', function (): void {
    $b = B::open(TuiVault::sample());
    $log = [];
    $at = function () use ($b, &$log): Closure {
        return cursorAt($b, $log);
    };
    $b->tty->type(
        $at(),
        B::UP, B::LEFT, $at(),
        B::DOWN, B::DOWN, B::DOWN, $at(),
        B::DOWN, $at(),          // over "§ Unassigned"
        'j', $at(),              // over "§ Mail"
        'l', $at(),
        B::END, $at(),
        B::RIGHT, $at(),
        'h', $at(),
        B::HOME, $at(),
        'G', B::DOWN, $at(),
        'k', 'k', $at(),         // back over "§ Mail" and "§ Unassigned"
        'g', 'k', $at(),
        B::PAGE_DOWN, $at(),
        B::PAGE_UP, $at(),
        'q',
    );

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($log)->toBe([
            'API_TOKEN/default',
            'API_TOKEN/default',
            'EMPTY/default',
            'LONG/default',
            'MAIL_HOST/default',
            'MAIL_HOST/production',
            'MAIL_HOST/staging.web',
            'MAIL_HOST/staging.web',
            'MAIL_HOST/staging',
            'MAIL_HOST/default',
            'MAIL_PORT/default',
            'LONG/default',
            'API_TOKEN/default',
            'MAIL_PORT/default',
            'API_TOKEN/default',
        ]);
});

it('shows every variable grouped by section with the read-only marker, the cell line and the footer', function (): void {
    $dir = TuiVault::sample();
    file_put_contents($dir.'/staging.web.env', "# == Mail ==\nMAIL_HOST=\"two\nlines\"\n");
    $b = B::open($dir, 120);
    $b->tty->type(B::END, 'q');
    $b->run();

    $screen = $b->screen();
    expect($screen)->toContain('Name')
        ->toContain('│ default')
        ->toContain('│ staging.web (read')
        ->toContain('§ App')
        ->toContain('§ Unassigned')
        ->toContain('§ Mail')
        ->toContain('staging.web is read-only: ')
        ->toContain('Structure read-only: staging.web.env')
        ->toContain('No pending changes')
        ->toContain('q quit')
        ->and($b->tty->screen()[0])->toStartWith('Name');
});

it('keeps the name column and the header row while scrolling both ways', function (): void {
    $b = B::open(wideVault(30, 8), 80, 12);
    $b->tty->type('G', B::END, 'q');
    $b->run();
    $lines = $b->tty->screen();

    expect($b->cursor())->toBe('V30/e8')
        ->and($lines[0])->toStartWith('Name')->toContain('e8')->and($lines[0])->not->toContain('default')
        ->and($lines[0])->toContain('‹')
        ->and($lines[2])->not->toStartWith('V01')
        ->and($lines[8])->toStartWith('V30')->toContain('↑ default')
        ->and($lines[9])->toContain('V30 in e8: ↑ default');

    // and back: the first row and the first column come into view again
    $b->tty->type('g', B::HOME, 'q');
    $b->run();
    $lines = $b->tty->screen();

    expect($b->cursor())->toBe('V01/default')
        ->and($lines[0])->toContain('│ default')->toContain('›')
        ->and($lines[2])->toStartWith('V01');
});

it('scrolls sideways one column at a time to keep the cursor cell whole on a narrow terminal', function (): void {
    $b = B::open(wideVault(3, 8), 40, 12);
    $headers = [];
    $record = function () use ($b, &$headers): void {
        $headers[] = trim(preg_replace('/\s+/', ' ', str_replace(['│', '‹', '›'], ' ', substr($b->tty->screen()[0], strlen('Name')))));
    };
    $b->tty->type($record, 'l', $record, 'l', $record, 'l', $record, B::END, $record, 'h', 'h', 'h', $record, 'q');
    $b->run();

    // two whole columns fit (the cursor's is always whole), the view moves only when the cursor would leave it
    expect($headers)->toBe(['default e1', 'default e1', 'e1 e2', 'e2 e3', 'e7 e8', 'e5 e6'])
        ->and($b->cursor())->toBe('V01/e5');
});

it('keeps the selected cell through a resize, also with a modal open over the matrix', function (): void {
    $b = B::open(TuiVault::sample());
    $seen = [];
    $snap = function (string $label) use ($b, &$seen): Closure {
        return function () use ($b, &$seen, $label): void {
            $last = lastFrame($b);
            $seen[$label] = [$last->width.'x'.$last->height, $b->screen()];
        };
    };
    $b->tty->type(
        'G', 'k', B::END, $snap('wide'),
        fn (FakeTty $t) => $t->resize(40, 10), $snap('narrow'),
        'c', fn (FakeTty $t) => $t->resize(70, 20), $snap('picker'),
        ...B::ESC,
    );
    $b->tty->type($snap('closed'), 'q');
    $b->run();

    expect($b->cursor())->toBe('MAIL_HOST/staging.web')
        ->and($seen['wide'][0])->toBe('100x24')
        ->and($seen['narrow'][0])->toBe('40x10')
        ->and($seen['narrow'][1])->toContain('│ staging.web')->toContain('MAIL_HOST in staging.web')->and($seen['narrow'][1])->not->toContain('│ production')
        // the matrix under the picker was laid out again for 70x20: the cursor column is still in view
        ->and($seen['picker'][0])->toBe('70x20')
        ->and($seen['picker'][1])->toContain('All columns')->toContain('MAIL_HOST in staging.web')->toContain('staging.web')
        ->and($seen['closed'][0])->toBe('70x20')
        ->and($seen['closed'][1])->not->toContain('All columns');
});

it('writes every kind of cell text', function (?MatrixCell $cell, ?array $pending, bool $comment, string $text): void {
    expect(MatrixLayout::cellText($cell, $pending, $comment, 24))->toBe($text);
})->with([
    'plain' => [new MatrixCell(CellState::Plain, 'smtp'), null, false, 'smtp'],
    'plain "0"' => [new MatrixCell(CellState::Plain, '0'), null, false, '0'],
    'plain ""' => [new MatrixCell(CellState::Plain, ''), null, false, '(empty)'],
    'binary' => [new MatrixCell(CellState::Plain, null, binary: true), null, false, '(not UTF-8)'],
    'encrypted' => [new MatrixCell(CellState::Encrypted, null, kid: 'k1d', fingerprint: 'f1ng'), null, false, "\u{1F512} k1d f1ng"],
    'inherited' => [new MatrixCell(CellState::Inherited, 'x', inheritedFrom: 'default'), null, false, "\u{2191} default"],
    'inherited binary' => [new MatrixCell(CellState::Inherited, null, inheritedFrom: 'staging', binary: true), null, false, "\u{2191} staging (not UTF-8)"],
    'missing' => [new MatrixCell(CellState::Missing), null, false, ''],
    'queue-only name' => [null, null, false, ''],
    'pending remove' => [new MatrixCell(CellState::Plain, 'a'), ['op' => 'remove'], false, 'x removed *'],
    'pending secret' => [new MatrixCell(CellState::Plain, 'a'), ['op' => 'set', 'mode' => 'secret', 'value' => 'hunter2'], false, "\u{1F512} new secret *"],
    'pending value' => [new MatrixCell(CellState::Missing), ['op' => 'set', 'mode' => 'literal', 'value' => 'new'], false, 'new *'],
    'pending "0"' => [new MatrixCell(CellState::Missing), ['op' => 'set', 'mode' => 'literal', 'value' => '0'], false, '0 *'],
    'pending ""' => [new MatrixCell(CellState::Plain, 'a'), ['op' => 'set', 'mode' => 'literal', 'value' => ''], false, '(empty) *'],
    'pending comment' => [new MatrixCell(CellState::Plain, 'a'), null, true, 'a *'],
    'comment on missing' => [new MatrixCell(CellState::Missing), null, true, ' *'],
    'long, clipped' => [new MatrixCell(CellState::Plain, str_repeat('x', 40)), null, false, str_repeat('x', 23).'…'],
    'long pending, clipped' => [new MatrixCell(CellState::Plain, 'a'), ['op' => 'set', 'mode' => 'literal', 'value' => str_repeat('y', 40)], false, str_repeat('y', 21).'… *'],
    'tags shown as they are' => [new MatrixCell(CellState::Plain, '<info>x</info>'), null, false, '<info>x</info>'],
]);

it('tells "0", "" and a missing value apart on screen and shows a secret only by key id and fingerprint', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type('q');
    $b->run();
    $lines = $b->tty->screen();
    $row = static fn (string $name): string => (string) current(array_filter($lines, static fn (string $l): bool => str_starts_with($l, $name.' ')));

    expect($row('APP_DEBUG'))->toMatch('/│ 0 +│ ↑ default +│ 1 +│ ↑ staging/')
        ->and($row('EMPTY'))->toMatch('/│ \(empty\) +│/')
        ->and($row('API_TOKEN'))->toMatch('/^API_TOKEN +│ +│ +│ 🔒 [0-9a-f]+ /')
        ->and($b->tty->transcript())->not->toContain(TuiVault::SECRET);
});

it('marks pending cells, shows queue-only names in their section and counts the queue in the footer', function (): void {
    $b = B::open(TuiVault::sample());
    $q = $b->model->queue;
    $q->enqueue(['op' => 'set', 'column' => 'staging', 'name' => 'MAIL_HOST', 'value' => 'new.example', 'mode' => 'literal']);
    $q->enqueue(['op' => 'remove', 'column' => 'staging', 'name' => 'MAIL_PORT']);
    $q->enqueue(['op' => 'set', 'column' => 'staging', 'name' => 'API_TOKEN', 'value' => 'typed-secret-value', 'mode' => 'secret']);
    $q->enqueue(['op' => 'comment', 'column' => 'default', 'name' => 'APP_NAME', 'comment' => 'hello']);
    $q->enqueue(['op' => 'set', 'column' => 'staging', 'name' => 'NEW_VAR', 'value' => '1', 'mode' => 'literal', 'section' => 'Mail']);
    $b->tty->type('q');
    $b->run();
    $screen = $b->screen();

    expect($screen)->toContain('new.example *')
        ->toContain('x removed *')
        ->toContain("\u{1F512} new sec")
        ->toContain('Demo *')
        ->toContain('5 pending change(s)')
        ->toMatch('/§ Mail\nMAIL_HOST .*\nMAIL_PORT .*\nNEW_VAR +│ +│ +│ 1 \*/')
        ->and($b->tty->transcript())->not->toContain('typed-secret-value')
        // pending cells are coloured: yellow and bold
        ->and(lastFrame($b)->diff(null))->toContain(Style::sgr(Style::YELLOW | Style::BOLD).' new.example *');
});

it('highlights the cursor cell, its row name and its column header', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type('j', 'j', 'l', 'l', 'q');
    $b->run();
    $bytes = lastFrame($b)->diff(null);

    expect($bytes)->toContain(Style::sgr(Style::REVERSE).' 1 ')
        ->toContain(Style::sgr(Style::BOLD | Style::UNDERLINE).'APP_DEBUG')
        ->toContain(Style::sgr(Style::BOLD | Style::UNDERLINE).'staging');
});

it('shows section headers only when there is more than one group or a named section', function (array $files, array $expected): void {
    $b = B::open(TuiVault::make($files));
    $b->tty->type('q');
    $b->run();

    expect(array_values(array_filter(explode("\n", $b->screen()), static fn (string $l): bool => str_starts_with($l, '§'))))->toBe($expected);
})->with([
    'no section at all' => [['default.env' => "A=1\nB=2\n"], []],
    'one named section' => [['default.env' => "# == Only ==\nA=1\n"], ['§ Only']],
    'unnamed and named' => [['default.env' => "A=1\n# == Later ==\nB=2\n"], ['§ Unassigned', '§ Later']],
]);

it('keeps an all-digit name and an environment named "0" as strings', function (): void {
    $b = B::open(TuiVault::make(['default.env' => "123=digits\nAPP=a\n", '0.env' => "123=zero\n"], ['0']));
    $b->tty->type(B::END, 'q');
    $b->run();

    expect($b->model->nav->name)->toBe('123')
        ->and($b->model->nav->column)->toBe('0')
        ->and($b->screen())->toContain('123 in 0: zero')->toMatch('/^Name .*│ 0$/m');

    // narrow the columns to "default + 0", filter "missing in 0"
    $b->tty->type('c', B::DOWN, B::ENTER, 'm', B::END, B::ENTER, 'q');
    $b->run();

    expect($b->model->nav->shownAll)->toBeFalse()
        ->and($b->model->nav->shownEnv)->toBe('0')
        ->and($b->model->nav->missingIn)->toBe('0')
        ->and($b->cursor())->toBe('-')
        ->and($b->screen())->toContain('No variable is missing in 0.');
});

it('narrows the columns to default + one environment and back to all', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type(B::END, 'c');
    $b->tty->type(function () use ($b, &$picker): void {
        $picker = $b->screen();
    });
    $b->tty->type(B::DOWN, B::DOWN, B::ENTER, 'q');
    $b->run();

    expect($picker)->toContain('All columns')->toContain('default + production and its variants')->toContain('default + staging and its variants')
        ->and($b->tty->screen()[0])->toContain('default')->toContain('staging.web')->and($b->tty->screen()[0])->not->toContain('production')
        ->and($b->cursor())->toBe('API_TOKEN/staging.web')
        ->and($b->screen())->toContain('default + staging');

    $b->tty->type('c', B::HOME, B::ENTER, 'q');
    $b->run();
    expect($b->tty->screen()[0])->toContain('production')
        ->and($b->model->nav->shownAll)->toBeTrue();
});

it('says that only default.env exists when there are no environments', function (): void {
    $b = B::open(TuiVault::make(['default.env' => "A=1\n"]));
    $b->tty->type('c', 'q');
    $b->run();
    expect($b->tty->screen()[22])->toContain('There are no environments yet; only default.env is shown.')
        ->and($b->tty->transcript())->not->toContain('All columns');
});

it('filters the variables missing in a column, typed into the picker, and says when none is', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type('m', 'p', 'r', 'o', B::ENTER, 'q');
    $b->run();
    $names = array_values(array_filter(array_map(static fn (string $l): string => explode(' ', $l)[0], array_slice($b->tty->screen(), 2, 19)), static fn (string $n): bool => $n !== '' && $n !== '§'));

    expect($names)->toBe(['API_TOKEN', 'MAIL_HOST', 'MAIL_PORT'])
        ->and($b->model->nav->missingIn)->toBe('production')
        ->and($b->screen())->toContain('missing in production');

    $b->tty->type('m', 'w', 'e', 'b', B::ENTER, B::ENTER, 'q');

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($b->screen())->toContain('No variable is missing in staging.web.')
        ->and($b->cursor())->toBe('-');

    $b->tty->type('m', B::HOME, B::ENTER, 'q');
    $b->run();
    expect($b->model->nav->missingIn)->toBeNull()->and($b->cursor())->not->toBe('-');
});

it('says the vault has no variables and ignores Enter without a cursor', function (): void {
    $b = B::open(TuiVault::make(['default.env' => ''], ['staging']));
    $b->tty->type(B::ENTER, 'j', 'a');

    expect($b->run())->toBe(MatrixView::ADD)
        ->and($b->screen())->toContain('The vault has no variables yet.')
        ->and($b->cursor())->toBe('-');
});

it('finds a variable by typing part of its name, and Esc stays where it was', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type('/', 'p', 'o', 'r', 't', B::ENTER, 'q');
    $b->run();
    expect($b->cursor())->toBe('MAIL_PORT/default');

    $b->tty->type('/', 'a', 'p', 'p', ...B::ESC);
    $b->tty->type(...B::ESC);
    $b->tty->type('q');
    $b->run();
    expect($b->cursor())->toBe('MAIL_PORT/default');
});

it('lists every key in the help, including the ones later stages bind', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type('?', B::PAGE_DOWN, fn () => null, B::ENTER, 'q');
    $b->run();
    $help = implode("\n", array_map(static fn (Frame $f): string => implode("\n", $f->lines()), array_filter($b->tty->frames(), static fn (Frame $f): bool => str_contains(implode('', $f->lines()), 'Keys'))));

    foreach (MatrixView::BINDINGS as $binding) {
        expect($help)->toContain($binding['help']);
    }

    foreach (['Enter', 'a', 'S', 'u', 'D', 's', 'q', 'Ctrl+C', '/', 'c', 'm', '?', 'Esc'] as $label) {
        expect(array_column(MatrixView::BINDINGS, 'label'))->toContain($label);
    }

    expect($b->cursor())->toBe('API_TOKEN/default');
});

it('returns the editing keys to the controller and keeps its state between runs', function (): void {
    $b = B::open(TuiVault::sample());
    $actions = [];

    foreach ([B::ENTER, 'a', 'S', 'u', 'D', 's', 'q', B::CTRL_C] as $key) {
        $b->tty->type('j', $key);
        $actions[] = $b->run();
    }

    expect($actions)->toBe([MatrixView::OPEN, MatrixView::ADD, MatrixView::SECTIONS, MatrixView::UNDO, MatrixView::DISCARD, MatrixView::SAVE, MatrixView::QUIT, MatrixView::INTERRUPT])
        ->and($b->cursor())->toBe('MAIL_PORT/default');

    // Esc on the matrix does nothing
    $b->tty->type(...B::ESC);
    $b->tty->type(...B::ESC);
    $b->tty->type(B::ENTER);
    expect($b->run())->toBe(MatrixView::OPEN);

    // what the controller opens after a run is drawn over the matrix
    $b->tty->type(...B::ESC);
    expect(fn () => $b->screen->confirm('Discard 1 pending change(s)?'))->toThrow(TuiCancelled::class);

    $withConfirm = array_values(array_filter($b->tty->frames(), static fn (Frame $f): bool => str_contains(implode('', $f->lines()), 'Discard 1 pending')));
    expect(implode("\n", $withConfirm[0]->lines()))->toContain('MAIL_PORT')->toContain('§ Mail');

    $b->tty->type(...B::ESC);
    $b->tty->type('q');
    expect($b->run())->toBe(MatrixView::QUIT);
});

it('ignores pastes and mixed multi-character bursts on the matrix', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type('jkj', "q\r", 'jq', "\e[200~q\e[201~", 'j', 'q');

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($b->cursor())->toBe('APP_NAME/default');
});

it('lets one character repeated in one read through (key repeat over a laggy link)', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type('jjj', 'q');

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($b->cursor())->toBe('EMPTY/default');

    // repeated, but mixed with another key: still a paste
    $b->tty->type("jj\r", 'q');
    expect($b->run())->toBe(MatrixView::QUIT)
        ->and($b->cursor())->toBe('EMPTY/default');
});

it('reloads into a new matrix and keeps or repairs the cursor', function (): void {
    $dir = TuiVault::sample();
    $b = B::open($dir);
    $b->tty->type('G', 'k', 'l', 'l', 'q');
    $b->run();
    expect($b->cursor())->toBe('MAIL_HOST/staging');

    // the variable is gone after a "save": the cursor lands on the row now at its place
    file_put_contents($dir.'/staging.env', "# == App ==\nAPP_DEBUG=1\n# == Mail ==\nMAIL_PORT=587\n");
    file_put_contents($dir.'/staging.web.env', '');
    file_put_contents($dir.'/default.env', str_replace(["# MAIL_HOST=\n", "# MAIL_PORT=\n"], '', (string) file_get_contents($dir.'/default.env')));
    $b->model->replace(TuiVault::matrix($dir));
    expect($b->cursor())->toBe('MAIL_PORT/staging');

    // the environment is gone: all columns are shown again, the cursor moves to the nearest column
    $b->model->nav->shownAll = false;
    $b->model->nav->shownEnv = 'staging';
    unlink($dir.'/staging.env');
    unlink($dir.'/staging.web.env');
    unlink($dir.'/staging.public.key');
    $b->model->replace(TuiVault::matrix($dir));
    expect($b->model->nav->shownAll)->toBeTrue()
        ->and($b->cursor())->toBe('LONG/production');
});

it('never puts the plaintext of a secret into any frame while browsing', function (): void {
    $b = B::open(TuiVault::sample(), 60, 14);
    $b->tty->type(
        'G', 'k', 'k', 'l', 'l', 'l', 'h', B::END, B::HOME, 'g',
        '/', 'a', 'p', 'i', B::ENTER, B::END,
        'm', B::END, B::ENTER, 'c', B::END, B::ENTER, '?', B::PAGE_DOWN, B::ENTER,
        fn ($t) => $t->resize(30, 8), fn ($t) => $t->resize(140, 40),
        'q',
    );
    $b->run();

    expect($b->tty->frames())->not->toBeEmpty()
        ->and($b->tty->transcript())->toContain("\u{1F512}")->and($b->tty->transcript())->not->toContain(TuiVault::SECRET)->and($b->tty->transcript())->not->toContain('vault:v1');

    foreach ($b->tty->frames() as $frame) {
        expect($frame->diff(null))->not->toContain(TuiVault::SECRET);
    }
});

it('follows the active section and displays descriptions at the appropriate width', function (int $width): void {
    $dir = TuiVault::make(['default.env' => "FREE=free\n\n\n# == Start ==\n\n# -- First group --\n# Source endpoint\nFIRST=one\n\n\n# == Finish ==\nLAST=two\n"]);

    $browser = B::open($dir, $width);
    $browser->tty->type(']', 'q');
    expect($browser->run())->toBe(MatrixView::QUIT)
        ->and($browser->cursor())->toBe('FIRST/default')
        ->and($browser->screen())->toContain('Start', 'First group', 'Source endpoint')
        ->and(str_contains($browser->tty->screen()[0], 'Description'))->toBe($width >= 80);
    $browser->tty->type(']', 'q');
    expect($browser->run())->toBe(MatrixView::QUIT)->and($browser->cursor())->toBe('LAST/default');
})->with([[40], [79], [80], [120]]);

it('indents subsection members and returns to the section level without showing an empty description column', function (): void {
    $dir = TuiVault::make(['default.env' => "# == Section ==\nDIRECT=one\n\n# -- Subsection --\nGROUPED=two\n\n\n# == Next ==\nTRAILING=three\n"]);
    $browser = B::open($dir, 120);
    $browser->tty->type('j', 'q');

    expect($browser->run())->toBe(MatrixView::QUIT)
        ->and($browser->cursor())->toBe('GROUPED/default')
        ->and($browser->screen())->toMatch('/^  GROUPED\s/m')
        ->and($browser->screen())->toMatch('/^TRAILING\s/m')
        ->and($browser->tty->screen()[0])->not->toContain('Description');
});

it('shows the first line of a section note read-only next to its header and the number of structure warnings in the footer', function (): void {
    $dir = TuiVault::make([
        'default.env' => "# == Storage ==\n# Where **files** go\n# more\n\n# Driver\nDRIVER=s3\n\n# -- FTP --\n# Import server\n\nHOST=h\n",
        'staging.env' => "# == Storage ==\n# Driver\nDRIVER=file\n",
    ], ['staging']);
    $browser = B::open($dir, 120);
    $browser->tty->type('q');

    expect($browser->run())->toBe(MatrixView::QUIT)
        ->and($browser->screen())->toContain('§ Storage', 'Where **files** go')
        ->and($browser->screen())->not->toContain('more')
        ->and($browser->screen())->toContain('└ FTP', 'Import server')
        ->and($browser->screen())->toContain('1 structure warning(s)');
});

it('shows the headings of a group as dim lines and its separators as a thin rule', function (): void {
    $heading = (new StructureWriter)->heading('Dane logowania');
    $dir = TuiVault::make(['default.env' => "# == Mail ==\nA=1\n\n".$heading."\nB=2\n\n".str_repeat('#', 60)."\nC=3\n"]);
    $b = B::open($dir, 100);
    $b->tty->type(B::END, 'q');
    $b->run();
    $screen = $b->screen();

    expect($screen)->toContain('§ Mail', '· Dane logowania', '╌╌╌╌')
        ->and(strpos($screen, '· Dane logowania'))->toBeGreaterThan((int) strpos($screen, 'A '))
        ->and(strpos($screen, '· Dane logowania'))->toBeLessThan((int) strpos($screen, 'B '));
});
