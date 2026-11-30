<?php

declare(strict_types=1);

use App\Commands\TuiCancelled;
use App\Tui\Frame;
use App\Tui\InputClosed;
use App\Tui\MatrixView;
use App\Tui\Screen;
use App\Tui\Style;
use Tests\Tui\Browser as B;
use Tests\Tui\FakeTty;
use Tests\Tui\TuiVault;

afterEach(fn () => TuiVault::cleanup());

/**
 * Runs $fn with a Screen on a FakeTty playing $script (no base view).
 *
 * @param  list<string|null|Closure>  $script
 * @return array{0: mixed, 1: FakeTty}
 */
function onScreen(array $script, Closure $fn, int $columns = 80, int $rows = 24): array
{
    $tty = new FakeTty($script, $columns, $rows);
    $tty->start();

    return [$fn(new Screen($tty), $tty), $tty];
}

/** The screen as text, trailing blanks removed. */
function shown(FakeTty $tty): string
{
    return implode("\n", array_map(rtrim(...), $tty->screen()));
}

// ---------- pump, status line, footer ----------

it('ticks without key presses and lets a tick end the innermost run', function (): void {
    $ticks = 0;
    [$result, $tty] = onScreen([null, null, null, null, null, null, B::ENTER], function (Screen $screen) use (&$ticks): string {
        $remove = $screen->onTick(function (Screen $s) use (&$ticks): void {
            if (++$ticks === 5) {
                $s->finish();
            }
        });
        $screen->show('Value', 'shown until the tick closes it');
        $remove();
        $screen->show('Next', 'closed by Enter'); // the removed callback no longer ticks

        return 'after';
    });

    expect($ticks)->toBe(5)->and($result)->toBe('after')
        ->and($tty->transcript())->toContain('shown until the tick closes it')->toContain('closed by Enter');
});

it('throws InputClosed out of a modal nested in the matrix and leaves the base view in place', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type('j', 'c', B::DOWN);
    $unwound = false;

    try {
        $b->screen->run($b->view);
    } catch (InputClosed) {
        $unwound = true;
    }

    expect($unwound)->toBeTrue()->and($b->cursor())->toBe('APP_DEBUG/default');

    // nothing else of the picker is left on the stack: a new run draws only the matrix
    $fresh = new FakeTty(['q'], 100, 24);
    $fresh->start();
    $screen = new Screen($fresh);
    $screen->setBase($b->view, $b->model->footer(...));
    expect($screen->run($b->view))->toBe(MatrixView::QUIT)
        ->and(shown($fresh))->not->toContain('All columns');
});

it('shows a status message until the next key press, styled by level', function (): void {
    $b = B::open(TuiVault::sample());
    $b->screen->status('Saved: staging.env');
    $b->tty->type(function () use ($b, &$first): void {
        $first = $b->tty->screen()[22];
    }, 'j', 'q');
    $b->run();

    expect($first)->toContain('Saved: staging.env')
        ->and($b->tty->screen()[22])->toBe(str_repeat(' ', 100));

    $b->screen->status('Files changed on disk', Screen::ERROR);
    $b->tty->type('q');
    $b->run();
    expect(lastFrameOf($b->tty)->diff(null))->toContain("\e[0;1;31mFiles changed on disk");
});

it('shows the hints of the top view and the base view\'s queue and filter in the footer', function (): void {
    $b = B::open(TuiVault::sample());
    $footers = [];
    $footer = function () use ($b, &$footers): void {
        $footers[] = rtrim($b->tty->screen()[23]);
    };
    $b->tty->type($footer, 'm', $footer, B::END, B::ENTER, $footer, 'q');
    $b->model->queue->enqueue(['op' => 'remove', 'column' => 'staging', 'name' => 'MAIL_PORT']);
    $b->run();

    expect($footers[0])->toContain('↑↓←→ move')->toContain('q quit')->toEndWith('1 pending change(s)')
        ->and($footers[1])->toContain('Enter choose')->toContain('Esc back')->and($footers[1])->not->toContain('q quit')
        ->and($footers[2])->toContain('q quit')->toEndWith('1 pending change(s) · missing in staging.web');
});

it('draws only "Terminal too small" below 40x10 and still quits and resizes', function (): void {
    $b = B::open(TuiVault::sample(), 39, 20);
    $b->tty->type('j', function () use ($b, &$small): void {
        $small = $b->screen();
    }, fn (FakeTty $t) => $t->resize(100, 9), fn (FakeTty $t) => $t->resize(100, 24), function () use ($b, &$big): void {
        $big = $b->screen();
    }, 'q');

    expect($b->run())->toBe(MatrixView::QUIT)
        ->and(trim($small))->toBe('Terminal too small (need 40x10)')
        ->and($big)->toContain('APP_NAME')
        ->and($b->cursor())->toBe('APP_NAME/default');

    $b->tty->resize(30, 5);
    $b->tty->type('q');
    expect($b->run())->toBe(MatrixView::QUIT);
});

it('drops pastes and bursts outside text fields but passes them to text fields', function (): void {
    [$result] = onScreen(['abc', "\e[200~def\e[201~", "\r"], fn (Screen $s): string => $s->text('Name'));
    expect($result)->toBe('abcdef');

    // a picker types into its filter one key at a time; a pasted "yes\r" is dropped whole
    [$result] = onScreen(["yes\r", "\e[200~y\e[201~", "\r"], fn (Screen $s): string => $s->pick('Pick', ['no' => 'no', 'yes' => 'yes']));
    expect($result)->toBe('no');
});

it('never types the tail of a mouse report that a slow link split, in a text field or a secret field', function (string $head, string $tail): void {
    // nulls are the read timeouts that flush the decoder between the two halves
    [$text] = onScreen(['a', $head, null, null, $tail, 'b', "\r"], fn (Screen $s): string => $s->text('Name'));
    [$secret] = onScreen(['a', $head, null, null, $tail, 'b', "\r"], fn (Screen $s): string => $s->secret('Key'));

    expect($text)->toBe('ab')->and($secret)->toBe('ab');
})->with([
    'in the parameters' => ["\e[<0;1", '2;5M'],
    'before the final byte' => ["\e[<0;12;5", 'M'],
    'a release' => ["\e[<0;12;5", 'm'],
    'legacy X10' => ["\e[M", ' !!'],
]);

// ---------- pick ----------

it('picks with arrows, starts at the default, scrolls a long list and returns string keys', function (): void {
    $options = [];

    for ($i = 1; $i <= 30; $i++) {
        $options['o'.$i] = 'Option '.$i;
    }

    [$result, $tty] = onScreen([B::END, null, B::UP, B::ENTER], fn (Screen $s): string => $s->pick('Choose', $options), 60, 16);
    $frames = $tty->frames();
    $atEnd = implode("\n", $frames[1]->lines());

    expect($result)->toBe('o29')
        ->and(implode("\n", $frames[0]->lines()))->toContain('Option 1 ')->and(implode("\n", $frames[0]->lines()))->not->toContain('Option 30')
        ->and($atEnd)->toContain('Option 30')->and($atEnd)->not->toContain('Option 1 ')->toContain('30/30');

    expect(onScreen([B::ENTER], fn (Screen $s): string => $s->pick('Choose', $options, 'o17'))[0])->toBe('o17')
        ->and(onScreen([B::DOWN, B::ENTER], fn (Screen $s): string => $s->pick('Choose', ['0' => 'zero', '123' => 'digits']))[0])->toBe('123')
        ->and(onScreen([B::ENTER], fn (Screen $s): string => $s->pick('Choose', ['0' => 'zero', '123' => 'digits'], '0'))[0])->toBe('0')
        ->and(onScreen(['d', 'i', 'g', B::ENTER], fn (Screen $s): string => $s->pick('Choose', ['0' => 'zero', '123' => 'digits']))[0])->toBe('123');
});

it('shows the note of a pick and narrows by typing, Backspace widens again', function (): void {
    [$result, $tty] = onScreen(['s', 't', function (FakeTty $t) use (&$narrowed): void {
        $narrowed = shown($t);
    }, B::BACKSPACE, B::BACKSPACE, 'x', 'y', 'z', function (FakeTty $t) use (&$none): void {
        $none = shown($t);
    }, B::BACKSPACE, B::BACKSPACE, B::BACKSPACE, B::DOWN, B::ENTER], fn (Screen $s): string => $s->pick('Column', ['a' => 'Alpha', 'b' => 'Staging', 'c' => 'Stable'], note: 'Only editable layers are listed.'));

    expect($result)->toBe('b')
        ->and($narrowed)->toContain('Only editable layers are listed.')->toContain('Filter: st')->toContain('Staging')->toContain('Stable')->and($narrowed)->not->toContain('Alpha')
        ->and($none)->toContain('No match');
});

it('cancels a pick with Esc or Ctrl+C', function (array $keys): void {
    onScreen($keys, fn (Screen $s): string => $s->pick('Choose', ['a' => 'A', 'b' => 'B']));
})->with([
    'Esc' => [B::ESC],
    'Ctrl+C' => [[B::CTRL_C]],
    'Esc after clearing the filter' => [['a', ...B::ESC, ...B::ESC]],
])->throws(TuiCancelled::class);

// ---------- text ----------

it('returns the default of a text field on Enter', function (): void {
    expect(onScreen([B::ENTER], fn (Screen $s): string => $s->text('Value', 'smtp.example.com'))[0])->toBe('smtp.example.com');
});

it('keeps a text field open with the validator message until the value is valid', function (): void {
    $validate = static fn (string $v): ?string => str_starts_with($v, 'vault:') ? 'A plain value cannot start with "vault:".' : null;
    [$result, $tty] = onScreen(['vault:x', B::ENTER, function (FakeTty $t) use (&$error): void {
        $error = shown($t);
    }, B::HOME, B::DELETE, function (FakeTty $t) use (&$edited): void {
        $edited = shown($t);
    }, B::ENTER], fn (Screen $s): string => $s->text('Value', '', $validate, 'Enter the new value'));

    expect($result)->toBe('ault:x')
        ->and($error)->toContain('A plain value cannot start with "vault:".')->toContain('> vault:x')
        ->and($edited)->not->toContain('cannot start')->toContain('Enter the new value');
});

it('edits UTF-8 text by characters with the cursor keys', function (): void {
    [$result, $tty] = onScreen(
        [B::LEFT, B::LEFT, B::BACKSPACE, 'X', B::HOME, B::DELETE, B::END, 'ę', B::LEFT, B::RIGHT, B::RIGHT, '!', B::ENTER],
        fn (Screen $s): string => $s->text('Value', 'zażółć'),
    );

    expect($result)->toBe('ażXłćę!');
});

it('puts the terminal cursor at the edit position and scrolls a long value sideways', function (): void {
    [, $tty] = onScreen([str_repeat('x', 100), B::HOME, B::ENTER], fn (Screen $s): string => $s->text('Value', ''), 80, 24);
    $frames = $tty->frames();
    $typed = $frames[1];
    $home = $frames[2];

    expect($typed->cursor()[1])->toBeLessThan(80)
        ->and(implode('', $typed->lines()))->toContain('…')
        ->and($home->cursor()[1])->toBeLessThan($typed->cursor()[1]);
});

it('takes a pasted line without its trailing newline and refuses a paste with a line break inside', function (): void {
    [$result, $tty] = onScreen(["\e[200~one\r\e[201~", "\e[200~a\nb\e[201~", function (FakeTty $t) use (&$refused): void {
        $refused = shown($t);
    }, B::ENTER], fn (Screen $s): string => $s->text('Value'));

    expect($result)->toBe('one')
        ->and($refused)->toContain('Pasted text has a line break; paste one line.');
});

it('refuses a paste with control characters in a text field and inserts nothing', function (): void {
    [$result] = onScreen(["\e[200~ab\0c\e[31mred\x07\tz\e[201~", function (FakeTty $t) use (&$refused): void {
        $refused = shown($t);
    }, 'ok', B::ENTER], fn (Screen $s): string => $s->text('Value'));

    expect($result)->toBe('ok')
        ->and($refused)->toContain('Pasted text has control characters; not inserted.')->and($refused)->not->toContain('red');
});

it('draws a 50k-character paste in a text field without a quadratic scroll computation', function (): void {
    // timing, not a counter: the old loop took many seconds here, the running sum a few milliseconds; the bound is generous for slow CI
    $started = microtime(true);
    [$result, $tty] = onScreen(["\e[200~".str_repeat('x', 50_000)."\e[201~", B::ENTER], fn (Screen $s): string => $s->text('Value'));
    $elapsed = microtime(true) - $started;

    expect(strlen($result))->toBe(50_000)
        ->and($elapsed)->toBeLessThan(0.5)
        ->and(implode('', $tty->screen()))->toContain('…');
});

it('takes Ctrl+C again after a bracketed paste whose end marker never came', function (): void {
    // a terminal that ignores ?2004h: the clipboard held the start marker; ~1 s of silence (25 idle flushes) ends the paste
    $seen = null;
    $script = ["\e[200~abc", ...array_fill(0, 30, null), function (FakeTty $t) use (&$seen): void {
        $seen = shown($t);
    }, B::CTRL_C];

    expect(fn () => onScreen($script, fn (Screen $s): string => $s->text('Value')))->toThrow(TuiCancelled::class)
        ->and($seen)->toContain('> abc');
});

it('cancels a text field with Esc or Ctrl+C', function (array $keys): void {
    onScreen($keys, fn (Screen $s): string => $s->text('Value', 'x'));
})->with([
    'Esc' => [['abc', ...B::ESC]],
    'Ctrl+C' => [['abc', B::CTRL_C]],
])->throws(TuiCancelled::class);

// ---------- secret ----------

it('never draws a typed or pasted secret, only a mask', function (): void {
    [$result, $tty] = onScreen(['h', 'u', 'n', 't', "\e[200~er2\n\e[201~", B::LEFT, B::BACKSPACE, '2', B::ENTER], fn (Screen $s): string => $s->secret('Secret for API_TOKEN in staging', hint: 'Hidden; encrypted with the public key of staging'));

    expect($result)->toBe('hunte22')
        ->and($tty->transcript())->toContain('•••••••')->toContain('Hidden; encrypted')
        ->and($tty->transcript())->not->toContain('hunt')->and($tty->transcript())->not->toContain('er2')->and($tty->transcript())->not->toContain('te2');

    foreach ($tty->frames() as $frame) {
        expect($frame->diff(null))->not->toContain('hunt')->and($frame->diff(null))->not->toContain('er2');
    }
});

it('refuses a secret paste with control characters without echoing it', function (): void {
    [$result, $tty] = onScreen(["\e[200~hid\e[31mden-77\e[201~", function (FakeTty $t) use (&$refused): void {
        $refused = shown($t);
    }, 'ok', B::ENTER], fn (Screen $s): string => $s->secret('Secret'));

    expect($result)->toBe('ok')
        ->and($refused)->toContain('Pasted text has control characters; not inserted.')
        ->and($tty->transcript())->not->toContain('hid')->and($tty->transcript())->not->toContain('den-77');
});

it('validates a secret in place without showing it', function (): void {
    [$result, $tty] = onScreen([B::ENTER, 's3cr3t', B::ENTER], fn (Screen $s): string => $s->secret('Secret', fn (string $v): ?string => $v === '' ? 'Enter a value.' : null));

    expect($result)->toBe('s3cr3t')
        ->and($tty->transcript())->toContain('Enter a value.')->and($tty->transcript())->not->toContain('s3cr3t');
});

it('cancels a secret with Esc', function (): void {
    onScreen(['typed', ...B::ESC], fn (Screen $s): string => $s->secret('Secret'));
})->throws(TuiCancelled::class);

// ---------- textarea ----------

it('edits several lines and submits with Ctrl+S or Ctrl+D', function (string $submit): void {
    [$result, $tty] = onScreen(
        [B::ENTER, 'two', B::UP, B::HOME, '> ', B::DOWN, B::END, '!', $submit],
        fn (Screen $s): string => $s->textarea('Comment on MAIL_HOST in staging', 'line one', hint: 'Public text, never put secrets here.'),
    );

    expect($result)->toBe("> line one\ntwo!")
        ->and($tty->transcript())->toContain('Public text, never put secrets here.')->toContain('line 2/2');
})->with(['Ctrl+S' => "\x13", 'Ctrl+D' => "\x04"]);

it('joins lines with Backspace and Delete and accepts multi-line pastes', function (): void {
    [$result] = onScreen(
        ["\e[200~a\r\nb\rc\e[201~", B::HOME, B::BACKSPACE, B::UP, B::END, B::DELETE, "\x13"],
        fn (Screen $s): string => $s->textarea('Comment', 'start '),
    );

    expect($result)->toBe('start abc');
});

it('refuses a textarea paste with control characters, but takes line breaks and turns tabs into spaces', function (): void {
    [$result] = onScreen(["\e[200~a\e[31mb\nc\e[201~", function (FakeTty $t) use (&$refused): void {
        $refused = shown($t);
    }, "\e[200~x\ty\r\nz\e[201~", "\x13"], fn (Screen $s): string => $s->textarea('Comment'));

    expect($result)->toBe("x y\nz")
        ->and($refused)->toContain('Pasted text has control characters; not inserted.');
});

it('scrolls a long textarea and keeps it open with the validator message', function (): void {
    $text = implode("\n", array_map(static fn (int $i): string => 'row '.$i, range(1, 30)));
    $validate = static fn (string $v): ?string => substr_count($v, "\n") >= 20 ? 'At most 20 lines.' : null;
    [$result, $tty] = onScreen(["\x13", function (FakeTty $t) use (&$error): void {
        $error = shown($t);
    }, B::PAGE_UP, B::PAGE_UP, B::PAGE_UP, B::PAGE_UP, function (FakeTty $t) use (&$top): void {
        $top = shown($t);
    }, ...B::ESC], function (Screen $s) use ($text, $validate): string {
        try {
            return $s->textarea('Comment', $text, $validate);
        } catch (TuiCancelled) {
            return 'cancelled';
        }
    });

    expect($result)->toBe('cancelled')
        ->and($error)->toContain('At most 20 lines.')->toContain('row 30')->and($error)->not->toContain('row 1 ')
        ->and($top)->toContain('row 1')->and($top)->not->toContain('row 30');
});

// ---------- confirm ----------

it('confirms only with the arrows and Enter, defaulting to No', function (array $script, bool $default, bool $expected): void {
    expect(onScreen($script, fn (Screen $s): bool => $s->confirm('Save these changes?', $default))[0])->toBe($expected);
})->with([
    'Enter takes the default No' => [[B::ENTER], false, false],
    'down to Yes' => [[B::DOWN, B::ENTER], false, true],
    'default Yes' => [[B::ENTER], true, true],
    'a typed y is not an answer' => [['y', B::ENTER], false, false],
    'a pasted "y\r" is dropped' => [["y\r", B::ENTER], false, false],
    'a bracketed paste is dropped' => [["\e[200~yes\n\e[201~", B::ENTER], false, false],
]);

it('cancels a confirmation with Esc', function (): void {
    onScreen(B::ESC, fn (Screen $s): bool => $s->confirm('Save these changes?'));
})->throws(TuiCancelled::class);

it('shows the question and both answers', function (): void {
    [, $tty] = onScreen([B::ENTER], fn (Screen $s): bool => $s->confirm('Discard 2 pending change(s) and quit?'));

    expect(shown($tty))->toContain('Discard 2 pending change(s) and quit?')->toContain('› No')->toContain('  Yes');
});

// ---------- show ----------

it('scrolls a read-only view and closes it without a cancel', function (array $close): void {
    $lines = array_map(static fn (int $i): string => 'line '.$i, range(1, 50));
    $snaps = [];
    $snap = function (FakeTty $t) use (&$snaps): void {
        $snaps[] = shown($t);
    };
    [$result, $tty] = onScreen([$snap, B::PAGE_DOWN, $snap, B::END, $snap, B::HOME, B::DOWN, $snap, ...$close], function (Screen $s) use ($lines): string {
        $s->show('Diff', $lines, 'Enter closes');

        return 'continued';
    }, 60, 16);

    expect($result)->toBe('continued')
        ->and($snaps[0])->toContain('line 1')->and($snaps[0])->not->toContain('line 20')->toContain('1-11 of 50')->toContain('Enter closes')
        ->and($snaps[1])->toContain('line 12')->and($snaps[1])->not->toContain('line 1 ')
        ->and($snaps[2])->toContain('line 50')->toContain('40-50 of 50')
        ->and($snaps[3])->toContain('line 2')->and($snaps[3])->not->toContain('line 1 ');
})->with([
    'Enter' => [[B::ENTER]],
    'Esc' => [B::ESC],
    'q' => [['q']],
    'Ctrl+C' => [[B::CTRL_C]],
]);

it('scrolls long lines sideways', function (): void {
    [, $tty] = onScreen([B::RIGHT, B::RIGHT, B::ENTER], function (Screen $s): void {
        $s->show('Diff', ['0123456789abcdefghij'.str_repeat('-', 100).'END']);
    }, 60, 16);

    expect(implode("\n", $tty->frames()[0]->lines()))->toContain('0123456789')
        ->and(implode("\n", $tty->frames()[2]->lines()))->toContain('ghij')->and(implode("\n", $tty->frames()[2]->lines()))->not->toContain('0123');
});

function lastFrameOf(FakeTty $tty): Frame
{
    $frames = $tty->frames();

    return $frames[count($frames) - 1];
}

it('drops the rest of a read when a field closes, so pasted text after a line break cannot fire a hotkey', function (): void {
    $b = B::open(TuiVault::sample());
    $b->tty->type("value\rq", 'j', 'q');

    expect($b->screen->text('Value'))->toBe('value')
        ->and($b->run())->toBe(MatrixView::QUIT)
        ->and($b->cursor())->toBe('APP_DEBUG/default');
});

// ---------- additions for the editor (stage 4) ----------

it('tells Enter from the other ways of closing a read-only view and styles its lines', function (): void {
    expect(onScreen([B::ENTER], fn (Screen $s): bool => $s->show('Review', ['a']))[0])->toBeTrue()
        ->and(onScreen(B::ESC, fn (Screen $s): bool => $s->show('Review', ['a']))[0])->toBeFalse()
        ->and(onScreen(['q'], fn (Screen $s): bool => $s->show('Review', ['a']))[0])->toBeFalse();

    [, $tty] = onScreen([B::ENTER], fn (Screen $s): bool => $s->show('Review', [' same', '+added', str_repeat('x', 200)], null, [1 => Style::GREEN]));
    $frame = $tty->frames()[0];

    expect($frame->diff(null))->toContain(Style::sgr(Style::GREEN).'+added')
        ->and(shown($tty))->toMatch('/x…\s*│/u');
});

it('draws a note above a one-line field and above a comment field, clipped to the box', function (): void {
    [, $tty] = onScreen([null, B::ENTER], fn (Screen $s): string => $s->text('Value', '', null, 'a hint', "Current value: x\n".str_repeat('y', 200)));
    [, $area] = onScreen([null, "\x13"], fn (Screen $s): string => $s->textarea('Comment', 'text', null, null, 'A note'));

    expect(shown($tty))->toContain('Current value: x', 'a hint')->toMatch('/y…\s*│/u')
        ->and(shown($area))->toContain('A note', 'text');
});

it('wraps a long status message over up to three rows above the footer', function (): void {
    $message = 'Files changed on disk since they were read: staging.env. Nothing was written. The vault is reloaded; your pending changes are kept, review them again.';
    [, $tty] = onScreen([null, B::ENTER], function (Screen $s) use ($message): string {
        $s->status($message, Screen::ERROR);

        return $s->pick('Pick', ['a' => 'a']);
    }, 60, 16);
    $rows = $tty->frames()[0]->lines();

    expect(preg_replace('/\s+/', ' ', trim($rows[12].' '.$rows[13].' '.$rows[14])))->toBe($message)
        ->and(trim($rows[11]))->not->toContain('Files');
});

it('counts the keys that reach a view', function (): void {
    [$presses] = onScreen(['a', 'b', B::ENTER], function (Screen $s): int {
        $s->text('Name');

        return $s->presses();
    });

    expect($presses)->toBe(3);
});

// ---------- tall notes ----------

/** @return string a note of $count lines "note 1" ... */
function tallNote(int $count = 20): string
{
    return implode("\n", array_map(static fn (int $i): string => 'note '.$i, range(1, $count)));
}

it('clips a tall picker note so the options and the bottom border stay visible', function (): void {
    [, $tty] = onScreen([function (FakeTty $t) use (&$seen): void {
        $seen = $t->screen();
    }, B::ENTER], fn (Screen $s): string => $s->pick('Cell', ['a' => 'First option', 'b' => 'Second option', 'c' => 'Third option', 'd' => 'Fourth option'], note: tallNote()));

    $text = implode("\n", array_map(rtrim(...), $seen));

    expect($text)->toContain('› First option')->toContain('Second option')->toContain('Third option')->toContain('└')->toContain('note 1')
        ->and($text)->not->toContain('note 20')
        ->and(implode("\n", array_map(rtrim(...), $seen)))->toMatch('/│ …\s*│\n(.*\n)?.*Type to filter/');
});

it('clips a tall text field note so the field and the bottom border stay visible', function (): void {
    [, $tty] = onScreen([function (FakeTty $t) use (&$seen, &$cursor): void {
        $seen = $t->screen();
        $frames = $t->frames();
        $cursor = end($frames)->cursor();
    }, ...B::ESC], function (Screen $s): string {
        try {
            return $s->text('Value', 'typed', note: tallNote());
        } catch (TuiCancelled) {
            return '';
        }
    });

    expect(implode("\n", $seen))->toContain('…')->toContain('└')
        ->and(implode("\n", $seen))->not->toContain('note 20')
        ->and($seen[$cursor[0]])->toContain('> typed');
});

it('clips a tall textarea note so the text rows and the bottom border stay visible', function (): void {
    [, $tty] = onScreen([function (FakeTty $t) use (&$seen, &$cursor): void {
        $seen = $t->screen();
        $frames = $t->frames();
        $cursor = end($frames)->cursor();
    }, ...B::ESC], function (Screen $s): string {
        try {
            return $s->textarea('Comment', 'typed', hint: 'A hint', note: tallNote());
        } catch (TuiCancelled) {
            return '';
        }
    });

    expect(implode("\n", $seen))->toContain('…')->toContain('└')->toContain('A hint')
        ->and(implode("\n", $seen))->not->toContain('note 20')
        ->and($seen[$cursor[0]])->toContain('typed');
});
