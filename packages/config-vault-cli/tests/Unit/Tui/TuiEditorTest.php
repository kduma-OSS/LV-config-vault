<?php

declare(strict_types=1);

use App\Editor\ChangeSet;
use App\Editor\EditorApi;
use App\Editor\Http\Request;
use App\Editor\SavePlan;
use App\Editor\SaveRejected;
use App\Editor\SaveResult;
use App\Matrix\VaultMatrix;
use App\Tui\Style;
use KDuma\ConfigVault\Vault;
use Tests\Tui\Browser as B;
use Tests\Tui\TuiSession as S;
use Tests\Tui\TuiVault;

/*
 * The terminal editor (App\Tui\TuiEditor) driven by keys on temporary vaults. The "old:" notes name the test of
 * tests/Integration/TuiCommandTest.php (the Laravel Prompts loop) that a test ports; file contents are the ones those tests expect.
 */

afterEach(fn () => TuiVault::cleanup());

/** @param  array<string, string>  $files */
function editor(array $files = [], ?Closure $persist = null, bool $reveal = false, array $environments = []): S
{
    return new S(TuiVault::seed($files, $environments), $persist, $reveal);
}

/** Keys that set a plain value through the cell panel of a cell holding a value (the field is cleared first). */
function typeValue(S $s, string $name, string $column, string $value): array
{
    return [...$s->open($name, $column), ...S::choose('plain value'), S::CTRL_U, $value, B::ENTER];
}

// ---------- the matrix, quitting ----------

it('shows the matrix without any plaintext secret and quits with q at once', function (): void {
    // old: shows the matrix without any plaintext secret and quits; never prints a plaintext secret with the real prompts
    $s = editor();
    $s->keys(S::QUIT);

    expect($s->run())->toBe(0)
        ->and(implode("\n", $s->tty->frames()[0]->lines()))->toContain('APP_NAME', 'smtp.example.com', '§ Mail', 'staging', "\u{1F512} ")
        ->and($s->tty->transcript())->not->toContain(TuiVault::SEED_SECRET)->and($s->tty->transcript())->not->toContain('Discard')
        ->and($s->messages())->toBe([]);
});

it('quits with Ctrl+C at once when nothing is pending', function (): void {
    $s = editor();
    $s->keys(B::CTRL_C);

    expect($s->run())->toBe(0)->and($s->tty->transcript())->not->toContain('Discard')->and($s->messages())->toBe([]);
});

it('asks before quitting with pending changes and discards on Yes', function (): void {
    $s = editor();
    $before = $s->file('staging.env');
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'x'), S::QUIT, $s->snap($confirm), S::YES);

    expect($s->run())->toBe(0)
        ->and($confirm)->toContain('Discard 1 pending change(s) and quit?', '› No', '  Yes')
        ->and($s->queue()->isEmpty())->toBeTrue()
        ->and($s->file('staging.env'))->toBe($before);
});

it('keeps the queue when the quit confirmation is answered No or cancelled, and arms Ctrl+C both ways', function (array $decline): void {
    // old: keeps the queue when Ctrl+C cancels the quit confirmation
    $s = editor();
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'x'), S::QUIT, $decline, $s->snap($back), $s->step(fn (S $s) => expect($s->queue()->count())->toBe(1)), B::CTRL_C);

    expect($s->run())->toBe(0)
        ->and($back)->toContain('Press Ctrl+C again to discard the changes and quit.')->toContain('x *')
        ->and($s->messages())->toBe(['1 pending change(s) were discarded.']);
})->with([
    'q, then No' => [[B::ENTER]],
    'q, then Esc' => [B::ESC],
    'q, then Ctrl+C' => [[B::CTRL_C]],
]);

it('discards and quits on a second Ctrl+C on the matrix after a cancelled quit confirmation', function (): void {
    // old: discards and quits on a second Ctrl+C at the menu after a cancelled quit confirmation
    $s = editor();
    $before = $s->file('staging.env');
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'x'), B::CTRL_C, $s->snap($confirm), B::CTRL_C, $s->snap($hint), B::CTRL_C);

    expect($s->run())->toBe(0)
        ->and($confirm)->toContain('Discard 1 pending change(s) and quit?')
        ->and($hint)->toContain('Press Ctrl+C again to discard the changes and quit.')
        ->and($s->messages())->toBe(['1 pending change(s) were discarded.'])
        ->and($s->queue()->isEmpty())->toBeTrue()
        ->and($s->file('staging.env'))->toBe($before);
});

it('disarms the double Ctrl+C on any other action', function (array $other): void {
    // old: resets the double Ctrl+C counter on any other action
    $s = editor();
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'x'), S::QUIT, B::CTRL_C, $other, B::CTRL_C, $s->snap($asked), S::YES);

    expect($s->run())->toBe(0)
        ->and($asked)->toContain('Discard 1 pending change(s) and quit?')
        ->and($s->messages())->toBe([])
        ->and($s->tty->transcript())->not->toContain('pending change(s) were discarded.');
})->with([
    'the undo list, cancelled' => [[S::UNDO, B::CTRL_C]],
    'the cell panel, closed with Esc' => [[B::ENTER, ...B::ESC]],
    'a move of the cursor' => [['k']],
    'the filter, chosen as it was' => [['m', ...S::choose('No filter')]],
    'the columns picker, cancelled' => [['c', B::CTRL_C]],
]);

it('treats a Ctrl+C while armed but with an empty queue... as the normal quit, and a q while armed asks again', function (): void {
    // armed, then q: q is another action (disarms) and asks again; No arms again; Ctrl+C then discards
    $s = editor();
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'x'), S::QUIT, B::ENTER, S::QUIT, $s->snap($again), B::ENTER, B::CTRL_C);

    expect($s->run())->toBe(0)
        ->and($again)->toContain('Discard 1 pending change(s) and quit?')
        ->and($s->messages())->toBe(['1 pending change(s) were discarded.']);

    // an emptied queue quits without asking (only actions can empty it, and they disarm)
    $s = editor();
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'x'), S::QUIT, B::ENTER, S::UNDO, B::ENTER, B::CTRL_C);

    expect($s->run())->toBe(0)->and($s->messages())->toBe([]);
});

// ---------- closed input ----------

it('stops with exit code 1 and the end message when the input closes', function (Closure $script, int $pending): void {
    // old: stops with a warning and exit code 1 when the input is gone with queued changes
    $s = editor();
    $before = $s->file('staging.env');
    $s->keys($script($s));

    expect($s->run())->toBe(1)
        ->and($s->messages())->toBe([sprintf('Input closed; %d pending change(s) were discarded, nothing was written.', $pending)])
        ->and($s->editor->messages()[0]['level'])->toBe('warning')
        ->and($s->queue()->isEmpty())->toBeTrue()
        ->and($s->file('staging.env'))->toBe($before);
})->with([
    'on the matrix, with a queued change' => [fn (S $s): array => typeValue($s, 'MAIL_HOST', 'staging', 'x'), 1],
    'on the matrix, nothing pending' => [fn (S $s): array => ['j'], 0],
    'inside a field' => [fn (S $s): array => [...typeValue($s, 'MAIL_HOST', 'staging', 'x'), ...$s->open('APP_NAME', 'default'), ...S::choose('plain value'), 'half'], 1],
    'inside the quit confirmation' => [fn (S $s): array => [...typeValue($s, 'MAIL_HOST', 'staging', 'x'), S::QUIT], 1],
    'after a declined quit' => [fn (S $s): array => [...typeValue($s, 'MAIL_HOST', 'staging', 'x'), S::QUIT, B::ENTER], 1],
]);

// ---------- the cell panel ----------

it('offers exactly the actions of an encrypted cell, in order, and no reveal without a reveal closure', function (): void {
    // old: has no reveal action without --reveal and prints no plaintext
    $s = editor();
    $s->keys($s->open('API_TOKEN', 'staging'), $s->snap($panel), B::ESC);
    $s->keys(S::QUIT);
    $s->run();

    expect($panel)->toContain('API_TOKEN in staging')->toContain("Secret: \u{1F512} ")->and($panel)->not->toContain('Reveal')
        ->and(S::entries($panel))->toBe(['› Set a plain value', 'Replace the secret', 'Remove from this layer', 'Add a layer note', 'Remove from every layer', 'Disable in this layer', 'Edit variable description', 'Move variable to section', 'Back'])
        ->and($s->tty->transcript())->not->toContain(TuiVault::SEED_SECRET);
});

it('offers the reveal action under the old conditions and hands it the column, the name and the environment', function (): void {
    // old: reveals exactly one value with --reveal; reveals an inherited secret in the column that defines it (the reveal itself is stage 5)
    $s = editor(['staging.web.env' => "OTHER=1\n"], reveal: true);
    $s->keys(
        $s->open('API_TOKEN', 'staging'), $s->snap($own), S::choose('Reveal'),
        $s->open('API_TOKEN', 'staging.web'), $s->snap($inherited), S::choose('Reveal'),
    );
    $s->keys($s->open('MAIL_HOST', 'staging'), $s->snap($plain), B::ESC);
    $s->keys($s->open('APP_NAME', 'staging'), $s->snap($inheritedPlain), B::ESC);
    $s->keys(S::QUIT);

    expect($s->run())->toBe(0)
        ->and($own)->toContain('Reveal the secret (shown once)')
        ->and($inherited)->toContain('Reveal the secret in staging (shown once)', 'Inherited from staging')
        ->and($plain)->not->toContain('Reveal')
        ->and($inheritedPlain)->not->toContain('Reveal')
        ->and($s->reveals)->toBe([['staging', 'API_TOKEN', 'staging'], ['staging', 'API_TOKEN', 'staging']]);
});

it('shows the value, a pending change and the layer note in the panel note', function (): void {
    $s = editor(['staging.env' => "# == Mail ==\nMAIL_HOST=smtp.example.com # old\n", 'staging.web.env' => "OTHER=1\n"]);
    $s->keys($s->open('MAIL_HOST', 'staging'), $s->snap($stored), S::choose('Remove the layer note'));
    $s->keys($s->open('MAIL_HOST', 'staging'), $s->snap($removal), B::ESC);
    $s->keys($s->open('MAIL_HOST', 'staging.web'), $s->snap($inherited), B::ESC);
    $s->keys(typeValue($s, 'APP_NAME', 'default', ''), $s->open('APP_NAME', 'default'), $s->snap($pending), B::ESC);
    $s->keys(S::QUIT, S::YES);
    $s->run();

    expect($stored)->toContain('Plain value: smtp.example.com', 'Layer note: old')
        ->and($removal)->toContain('Layer note: will be removed (pending).', 'Undo the pending layer note change')
        ->and($inherited)->toContain('Inherited from staging: smtp.example.com', 'Layer note (from staging): old')->and($inherited)->not->toContain('Remove from this layer')->and($inherited)->not->toContain('Add a layer note')
        ->and($pending)->toContain('Plain value: Vault', 'Pending: (empty)', 'Undo the pending change');
});

it('keeps the actions of the cell panel visible when the comment is 20 lines long', function (): void {
    $comment = implode('', array_map(static fn (int $i): string => "# comment line {$i}\n", range(1, 20)));
    $s = new S(TuiVault::seed(['staging.env' => $comment."MAIL_HOST=smtp.example.com\n"]), columns: 80, rows: 24);
    $s->keys($s->open('MAIL_HOST', 'staging'), $s->snap($panel), B::ESC, S::QUIT);
    $s->run();

    expect($panel)->toContain('› Change the plain value')->toContain('└')->toContain('…')
        ->and($panel)->not->toContain('comment line 20');
});

it('tells "0" and "" apart from a missing value', function (): void {
    // old: tells "0" and "" apart from a missing value in the table and the column picker
    $s = editor(['default.env' => "ZERO=0\nEMPTY=\n"]);
    $s->keys($s->snap($matrix), $s->open('ZERO', 'default'), $s->snap($zero), B::ESC);
    $s->keys($s->open('EMPTY', 'staging'), $s->snap($inherited), B::ESC);
    $s->keys($s->open('MAIL_HOST', 'default'), $s->snap($missing), B::ESC);
    $s->keys(S::QUIT);
    $s->run();

    expect($matrix)->toMatch('/ZERO\s+│ 0\s+│ ↑ default/u')->toMatch('/EMPTY\s+│ \(empty\)\s+│ ↑ default/u')->toMatch('/MAIL_HOST\s+│\s+│ smtp/u')
        ->and($zero)->toContain('ZERO in default', 'Plain value: 0', 'Change the plain value')
        ->and($inherited)->toContain('Inherited from default: (empty)', 'Set a plain value')
        ->and($missing)->toContain('Missing: not defined in this layer or a layer below it.', 'Set a plain value')->and($missing)->not->toContain('Remove from this layer');
});

it('refuses to edit a non-UTF-8 value in its own layer and leaves the file alone', function (): void {
    // old: refuses to edit a non-UTF-8 value in its own layer and leaves the file alone
    $s = editor(['default.env' => "LATIN=\"caf\xE9 ol\xE9\"\nAPP_NAME=Vault\n"]);
    $bytes = $s->file('default.env');
    $s->keys($s->open('LATIN', 'default'), $s->snap($panel), B::ESC);
    $s->keys($s->open('LATIN', 'staging'), $s->snap($inherited), B::ESC);
    $s->keys(S::QUIT);

    expect($s->run())->toBe(0)
        ->and($panel)->toContain('LATIN in default is not valid UTF-8; edit the file by hand.', 'Plain value: (not UTF-8)', 'Back')
        ->and($panel)->not->toContain('Change the plain value', 'Remove from this layer', 'Add a layer note')
        ->and($inherited)->toContain('Set a plain value')
        ->and($s->tty->transcript())->not->toContain('Value of LATIN')
        ->and($s->file('default.env'))->toBe($bytes);
});

it('labels a non-UTF-8 value, also when inherited, and does not count it as missing', function (): void {
    // old: labels a non-UTF-8 value in the table, also when inherited, and does not count it as missing
    $s = editor(['default.env' => "LATIN=\"caf\xE9\"\nAPP_NAME=Vault\n"]);
    $s->keys($s->snap($matrix), 'm', S::choose('Missing in staging'), $s->snap($filtered), S::QUIT);
    $s->run();

    expect($matrix)->toContain('(not UTF-8)', "\u{2191} default (not UTF-8)")
        ->and($filtered)->not->toContain('LATIN');
});

it('shows why a read-only column cannot be edited and offers only Back (or the reveal) there', function (): void {
    // old: prints the reason of every read-only column (the columns were unreachable there; the panel is new)
    $s = editor(['staging.web.env' => "ML=\"one\ntwo\"\n"], reveal: true);
    $s->keys($s->snap($matrix), $s->open('MAIL_HOST', 'staging.web'), $s->snap($panel), B::ESC);
    $s->keys($s->open('API_TOKEN', 'staging.web'), $s->snap($secret), B::ESC, S::QUIT);
    $s->run();

    expect($matrix)->toContain('staging.web (read-only)')
        ->and($panel)->toContain('staging.web is read-only: a value spans several lines', 'Back')
        ->and($panel)->not->toContain('plain value')->and($panel)->not->toContain('Set a secret')->and($panel)->not->toContain('comment')
        ->and($secret)->toContain('Reveal the secret in staging (shown once)')->and($secret)->not->toContain('Set a secret');
});

it('never offers a secret for default.env or a public name', function (): void {
    $s = editor(['staging.env' => "VITE_URL=https://example.test\nMAIL_HOST=smtp.example.com\n"]);
    $s->keys($s->open('APP_NAME', 'default'), $s->snap($default), B::ESC);
    $s->keys($s->open('VITE_URL', 'staging'), $s->snap($public), B::ESC);
    $s->keys($s->open('MAIL_HOST', 'staging'), $s->snap($private), B::ESC, S::QUIT);
    $s->run();

    expect($default)->not->toContain('secret')
        ->and($public)->not->toContain('secret')
        ->and($private)->toContain('Set a secret');
});

// ---------- plain values ----------

it('edits a plain value and saves it', function (): void {
    // old: edits a plain value and saves it
    $s = editor();
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'smtp.changed.test'), S::SAVE, $s->snap($review), B::ENTER, $s->snap($confirm), S::YES);
    $s->keys($s->snap($saved), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($review)->toContain('Review', 'staging.env', '-MAIL_HOST=smtp.example.com', '+MAIL_HOST=smtp.changed.test')
        ->and(implode('', array_map(static fn ($f): string => $f->diff(null), $s->tty->frames())))->toContain(Style::sgr(Style::GREEN).'+MAIL_HOST=smtp.changed.test', Style::sgr(Style::RED).'-MAIL_HOST=smtp.example.com')
        ->and($confirm)->toContain('Save these changes?')
        ->and($saved)->toContain('Saved: staging.env', 'No pending changes')->toContain('smtp.changed.test')
        ->and($s->queue()->isEmpty())->toBeTrue()
        ->and($s->file('staging.env'))->toContain('MAIL_HOST=smtp.changed.test')->and($s->file('staging.env'))->not->toContain('smtp.example.com')
        ->and($s->tty->transcript())->not->toContain('Discard');
});

it('keeps the in-place default for a safe value, "<" included', function (): void {
    // old: keeps the in-place default for a safe value; does not interpret console tags in the current value
    $s = editor(['default.env' => "TEAM=\"Ops <info>Team</info>\"\n"]);
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('plain value'), $s->snap($safe), B::ESC);
    $s->keys($s->snap($matrix), $s->open('TEAM', 'default'), S::choose('plain value'), $s->snap($tags), B::ENTER, S::QUIT, S::YES);
    $s->run();

    expect($safe)->toContain('Value of MAIL_HOST in staging', '> smtp.example.com')->and($safe)->not->toContain('Current value:')
        ->and($matrix)->toContain('Ops <info>Team</info>')
        ->and($tags)->toContain('> Ops <info>Team</info>')->and($tags)->not->toContain('Current value:');
});

it('does not put a value with control characters into the field', function (): void {
    // old: does not hand an unsafe current value to the editable default; renders values with tags and escapes safely
    $s = editor(['default.env' => "EVIL=\"a\e[31mRED<error>x</error>b\"\nA=\"x\e[31mR<error>y</error>\u{9b}1m\u{202E}z\"\nTAB=\"a\tb\"\nAPP_NAME=Vault\n"]);
    $s->keys($s->open('EVIL', 'default'), S::choose('plain value'), $s->snap($field), B::ENTER);
    $s->keys($s->open('TAB', 'default'), S::choose('plain value'), $s->snap($tab), B::ESC);
    $s->keys($s->at('A', 'default'), $s->snap($matrix), S::QUIT, S::YES);
    $s->run();

    $raw = implode('', array_map(static fn ($f): string => $f->diff(null), $s->tty->frames()));

    expect($field)->toContain('Current value: a [31mRED<error>x</error>b', 'Enter the new value (the current one cannot be edited in place)')
        ->toMatch('/│ > {10}/u')
        ->and($tab)->toContain('Current value: a b')
        ->and($matrix)->toContain('A in default: x [31mR<error>y</error> 1m z')
        ->and($raw)->not->toContain("\e[31m")->and($raw)->not->toContain("\u{9b}")->and($raw)->not->toContain("\u{202E}")
        ->and($s->tty->transcript())->not->toContain("\e");
});

it('refuses a plain value starting with "vault:" and keeps the field open', function (): void {
    $s = editor();
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('plain value'), S::CTRL_U, 'vault:v1:abc', B::ENTER, $s->snap($refused), S::CTRL_U, 'ok.test', B::ENTER, S::QUIT, S::YES);
    $s->run();

    expect($refused)->toContain('A plain value cannot start with "vault:" (that prefix marks encrypted values).', 'Value of MAIL_HOST in staging');
});

it('asks literal or expression for a value with "${" and defaults to the queued mode, then the stored one', function (): void {
    // old: defaults a re-edit of a queued expression to expression mode
    $s = editor(['default.env' => "# == App ==\nAPP_NAME=Vault\nURL=\"\${APP_NAME}/x\"\n"]);
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', '${APP_NAME}'), $s->snap($firstMode), B::DOWN, B::ENTER);
    $s->keys($s->open('MAIL_HOST', 'staging'), $s->snap($panel), S::choose('Change the plain value'), $s->snap($refill), B::ENTER, $s->snap($secondMode), B::ENTER);
    $s->keys($s->open('URL', 'default'), S::choose('plain value'), B::ENTER, $s->snap($storedMode), B::ESC);
    $s->keys($s->open('APP_NAME', 'default'), S::choose('plain value'), S::CTRL_U, '${X}', B::ENTER, $s->snap($literalMode), B::ENTER);
    $s->keys($s->open('APP_NAME', 'staging'), S::choose('plain value'), 'no-dollar', B::ENTER, $s->snap($noMode));
    $s->keys(S::SAVE, B::ENTER, B::ENTER, $s->step(function (S $s) use (&$queued): void {
        $queued = $s->queue()->all();
    }), S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($firstMode)->toContain('Treat the value as', '› Literal text', 'Expression (${VAR} is expanded when loaded)')
        ->and($panel)->toMatch('/› Undo the pending change/u')
        ->and($refill)->toContain('> ${APP_NAME}')
        ->and($secondMode)->toContain('› Expression (${VAR} is expanded when loaded)')
        ->and($storedMode)->toContain('› Expression')
        ->and($literalMode)->toContain('› Literal text')
        ->and($noMode)->not->toContain('Treat the value as')
        ->and(array_column($queued, 'mode', 'name'))->toBe(['MAIL_HOST' => 'expression', 'APP_NAME' => 'literal']);
});

it('puts a value set on an inherited or missing cell into the variable\'s section', function (): void {
    $s = editor();
    $s->keys(typeValue($s, 'APP_NAME', 'staging', 'Staged'));
    $s->keys(typeValue($s, 'MAIL_HOST', 'default', 'smtp.default.test'));
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'own.test'));
    $s->keys(S::ADD, 'NEW_ONE', B::ENTER, S::choose('default'), S::choose('New section'), 'Fresh', B::ENTER, 'v', B::ENTER, B::ENTER);
    // the add left the cursor on NEW_ONE in default
    $s->keys('l', B::ENTER, S::choose('Set a plain value'), 'w', B::ENTER);
    $s->keys($s->step(function (S $s) use (&$queued): void {
        $queued = $s->queue()->all();
    }), S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and(array_map(static fn (array $c): string => $c['name'].'/'.$c['column'].': '.($c['section'] ?? '-'), array_values(array_filter($queued, static fn (array $c): bool => $c['op'] === 'set'))))->toBe([
            'APP_NAME/staging: -',
            'MAIL_HOST/default: -',
            'MAIL_HOST/staging: -',
            'NEW_ONE/default: -',
            'NEW_ONE/staging: -',
        ]);

    expect($s->file('default.env'))->toContain('APP_NAME=Vault', 'MAIL_HOST=smtp.default.test', 'NEW_ONE=v')
        ->and($s->file('default.env'))->not->toContain('# == Mail ==', '# == Fresh ==')
        ->and($s->file('staging.env'))->toContain('MAIL_HOST=own.test', 'APP_NAME=Staged', 'NEW_ONE=w')
        ->and($s->file('staging.env'))->not->toContain('# == App ==', '# == Fresh ==');
});

it('takes a pasted line without its trailing line break and refuses a paste with a line break inside', function (): void {
    $s = editor();
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('plain value'), S::CTRL_U, "\e[200~two\nlines\e[201~", $s->snap($refused), "\e[200~pasted.test\n\e[201~", B::ENTER);
    $s->keys($s->step(function (S $s) use (&$queued): void {
        $queued = $s->queue()->all();
    }), S::QUIT, S::YES);
    $s->run();

    expect($refused)->toContain('Pasted text has a line break; paste one line.')
        ->and($queued[0]['value'])->toBe('pasted.test');
});

it('does not queue control characters pasted into a plain value and leaves the file as it was', function (): void {
    $s = editor();
    $before = $s->file('staging.env');
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('plain value'), S::CTRL_U, "\e[200~ab\0c\e[31mred\x07\tz\e[201~", $s->snap($refused), 'ok.test', B::ENTER);
    $s->keys($s->step(function (S $s) use (&$queued): void {
        $queued = $s->queue()->all();
    }), S::QUIT, S::YES);
    $s->run();

    expect($refused)->toContain('Pasted text has control characters; not inserted.')
        ->and($queued[0]['value'])->toBe('ok.test')
        ->and($s->file('staging.env'))->toBe($before);
});

// ---------- secrets ----------

it('sets a secret through a masked field and never shows it', function (): void {
    // old: sets a secret through a hidden prompt and never prints it
    $s = editor();
    $typed = 'typed-secret-value-93ab';
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Set a secret'), $typed, $s->snap($masked), B::ENTER, $s->snap($matrix));
    $s->keys($s->open('MAIL_HOST', 'staging'), $s->snap($panel), B::ESC, S::UNDO, $s->snap($undo), B::ESC);
    $s->keys(S::SAVE, $s->snap($review), B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($masked)->toContain('Secret for MAIL_HOST in staging', 'Hidden; encrypted with the public key of staging', str_repeat('•', strlen($typed)))
        ->and($matrix)->toContain("\u{1F512} new secret *")
        ->and($panel)->toContain("Pending: \u{1F512} new secret")
        ->and($undo)->toContain('Set a secret MAIL_HOST in staging')
        ->and($review)->toContain('+MAIL_HOST=vault:v1:')
        ->and($s->tty->transcript())->not->toContain($typed)
        ->and($s->tty->printed())->not->toContain($typed);

    $raw = (new Vault($s->dir))->entries('staging', null)['MAIL_HOST']->rawValue;

    expect($raw)->toStartWith('vault:v1:')
        ->and(TuiVault::pair($s->dir)->open('staging', 'MAIL_HOST', $raw))->toBe($typed)
        ->and($s->file('staging.env'))->not->toContain($typed);
});

it('requires a secret and applies the paste rules to the secret field, never drawing the paste', function (): void {
    $s = editor();
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Set a secret'), B::ENTER, $s->snap($required));
    $s->keys("\e[200~sec\nret-paste\e[201~", $s->snap($refused), "\e[200~pasted-secret-77\n\e[201~", B::ENTER);
    $s->keys($s->step(function (S $s) use (&$queued): void {
        $queued = $s->queue()->all();
    }), S::QUIT, S::YES);
    $s->run();

    expect($required)->toContain('Required.')
        ->and($refused)->toContain('Pasted text has a line break; paste one line.')
        ->and($queued[0]['value'])->toBe('pasted-secret-77')
        ->and($s->tty->transcript())->not->toContain('pasted-secret-77')->and($s->tty->transcript())->not->toContain('ret-paste');
});

it('blanks queued secrets on every way out', function (Closure $end, int $exit): void {
    $s = editor();
    $seen = null;
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Set a secret'), 'blank-me-42', B::ENTER, $s->step(function (S $s) use (&$seen): void {
        $seen = $s->queue()->all()[0]['value'];
    }), $end($s));

    expect($s->run())->toBe($exit)
        ->and($seen)->toBe('blank-me-42')
        ->and($s->queue()->isEmpty())->toBeTrue()
        ->and($s->queue()->all())->toBe([]);
})->with([
    'quit' => [fn (S $s): array => [S::QUIT, ...S::YES], 0],
    'double Ctrl+C' => [fn (S $s): array => [B::CTRL_C, B::ENTER, B::CTRL_C], 0],
    'discard, then quit' => [fn (S $s): array => [S::DISCARD, ...S::YES, $s->step(fn (S $s) => expect($s->queue()->isEmpty())->toBeTrue()->and($s->screen())->toContain('Discarded.')), S::QUIT], 0],
    'save, then quit' => [fn (S $s): array => [S::SAVE, B::ENTER, ...S::YES, $s->step(fn (S $s) => expect($s->queue()->isEmpty())->toBeTrue()), S::QUIT], 0],
    'input closed' => [fn (S $s): array => [], 1],
]);

// ---------- remove, comments ----------

it('removes a variable from a layer', function (): void {
    // old: removes a variable from a layer
    $s = editor();
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Remove from'), $s->snap($matrix), S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($matrix)->toContain('x removed *')
        ->and($s->file('staging.env'))->not->toContain('MAIL_HOST')->toContain('API_TOKEN');
});

it('does not count a removed override as missing while an ancestor still defines it', function (): void {
    // old: does not count a removed override as missing while an ancestor still defines it
    $s = editor(['default.env' => "APP_NAME=Vault\nDB=base\n", 'staging.env' => "DB=over\n"]);
    $s->keys($s->open('DB', 'staging'), S::choose('Remove from'), $s->snap($matrix), 'm', S::choose('Missing in staging'), $s->snap($filtered), S::QUIT, S::YES);
    $s->run();

    expect($matrix)->toContain('x removed')
        ->and($filtered)->not->toContain('DB');
});

it('adds and changes layer notes and saves them', function (): void {
    // old: adds, changes and removes comments through the editor and saves them
    $s = editor(['staging.env' => "# == Mail ==\nMAIL_HOST=smtp.example.com # old\nMAIL_PORT=25\n"]);
    $s->keys($s->open('MAIL_HOST', 'staging'), $s->snap($panel), S::choose('Change the layer note'), $s->snap($field), B::BACKSPACE, B::BACKSPACE, B::BACKSPACE, 'SMTP server', B::ENTER);
    $s->keys($s->open('MAIL_PORT', 'staging'), S::choose('Add a layer note'), 'Port', B::ENTER, $s->snap($matrix));
    $s->keys(S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($panel)->toContain('Layer note: old')
        ->and($field)->toContain('Layer note on MAIL_HOST in staging', 'old', 'One line of public text, never put secrets here.')
        ->and($matrix)->toContain('25 *')
        ->and($s->file('staging.env'))->toBe("# == Mail ==\nMAIL_HOST=smtp.example.com # SMTP server\nMAIL_PORT=25 # Port\n");
});

it('keeps "<" in the layer note field and replaces the stored note', function (): void {
    // old: starts the comment field from a sanitised default when the stored comment has unsafe characters ("<" no longer is)
    $s = editor(['staging.env' => "MAIL_HOST=smtp.example.com # use <b>x</b>\n"]);
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Change the layer note'), $s->snap($field), array_fill(0, 12, B::BACKSPACE), 'plain', B::ENTER, S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($field)->toContain('use <b>x</b>')->and($field)->not->toContain('The field differs')
        ->and($s->file('staging.env'))->toBe("MAIL_HOST=smtp.example.com # plain\n");
});

it('starts the layer note field from a sanitised copy when the stored note has control characters', function (): void {
    $s = editor(['staging.env' => "MAIL_HOST=smtp.example.com # bell \x07 here\n"]);
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Change the layer note'), $s->snap($unsafe), B::ESC);
    $s->keys(B::ESC, S::QUIT);
    $s->run();

    expect(preg_replace('/\s*│?\n\s*│\s*/u', ' ', (string) $unsafe))->toContain('The field differs from the stored note (unsafe characters shown as spaces); saving it replaces the stored text.')->toContain('bell   here');
});

it('validates a layer note: required, one line of at most 500 characters', function (): void {
    $s = editor();
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Add a layer note'), B::ENTER, $s->snap($required));
    $s->keys("\e[200~".str_repeat('x', 501)."\e[201~", B::ENTER, $s->snap($tooLong), B::ESC, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($required)->toContain('Enter a note, or use "Remove the layer note".')
        ->and($tooLong)->toContain('Vault: a line of a comment can have at most 500 characters.')
        ->and($s->queue()->isEmpty())->toBeTrue();
});

it('removes a layer note through the editor and keeps the description', function (): void {
    // old: removes a comment through the editor
    $s = editor(['staging.env' => "# above\nMAIL_HOST=smtp.example.com # old\n"]);
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Remove the layer note'), S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->file('staging.env'))->toBe("# above\nMAIL_HOST=smtp.example.com\n");
});

it('drops a pending layer note when the variable is queued for removal', function (): void {
    // old: drops a pending comment when the variable is queued for removal; labels a comment change without its text
    $s = editor();
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Add a layer note'), 'tell-nobody', B::ENTER);
    $s->keys(S::UNDO, $s->snap($undo), S::choose('Back'));
    $s->keys($s->open('MAIL_HOST', 'staging'), $s->snap($panel), S::choose('Remove from'), $s->step(function (S $s) use (&$queued): void {
        $queued = $s->queue()->all();
    }));
    $s->keys(S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($undo)->toContain('Layer note on MAIL_HOST in staging')->and($undo)->not->toContain('tell-nobody')
        ->and($panel)->toContain('Layer note (pending): tell-nobody')
        ->and(array_column($queued, 'op'))->toBe(['remove'])
        ->and($s->file('staging.env'))->not->toContain('MAIL_HOST')->and($s->file('staging.env'))->not->toContain('tell-nobody');
});

// ---------- undo, discard ----------

it('says there is nothing to undo, discard or review on an empty queue', function (string $key): void {
    $s = editor();
    $s->keys($key, $s->snap($status), S::QUIT);

    expect($s->run())->toBe(0)->and($status)->toContain('There are no pending changes.');
})->with(['undo' => [S::UNDO], 'discard' => [S::DISCARD], 'review' => [S::SAVE]]);

it('undoes a cell change from the panel, a queued set dropping its layer note along', function (): void {
    $s = editor();
    $s->keys(typeValue($s, 'APP_NAME', 'staging', 'Staged'), $s->open('APP_NAME', 'staging'), S::choose('Add a layer note'), 'note', B::ENTER);
    $s->keys($s->open('APP_NAME', 'staging'), $s->snap($panel), S::choose('Undo the pending change'), $s->step(function (S $s) use (&$afterUndo): void {
        $afterUndo = $s->queue()->count();
    }));
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Add a layer note'), 'c', B::ENTER, $s->open('MAIL_HOST', 'staging'), S::choose('Undo the pending layer note change'));
    $s->keys(S::QUIT);

    expect($s->run())->toBe(0)
        ->and($panel)->toContain('Undo the pending change', 'Undo the pending layer note change', 'Change the layer note', 'Remove the layer note')
        ->and($afterUndo)->toBe(0);
});

it('shows pending section operations in the undo list and undoes them, then quits without a prompt', function (): void {
    // old: shows pending section operations and lets any queued change be undone; lists the queued changes with undo and quits without a prompt after the undo
    $s = editor();
    $s->keys(S::SECTIONS, S::choose('Advanced'), S::choose('Add a section'), S::choose('staging'), 'Queue', B::ENTER, $s->snap($footer));
    $s->keys(S::UNDO, $s->snap($undo), B::ENTER, $s->snap($after), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($footer)->toContain('1 pending change(s)')
        ->and($undo)->toContain('Undo which change', '› Add section Queue in staging', 'Back')
        ->and($after)->toContain('No pending changes')
        ->and($s->tty->transcript())->not->toContain('Discard');
});

it('discards the queue after a confirmation, and Esc or No keep it', function (): void {
    // old: keeps the queue when Ctrl+C cancels the discard and save confirmations
    $s = editor();
    $before = $s->file('staging.env');
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'x'));
    $s->keys(S::DISCARD, $s->snap($confirm), B::CTRL_C, S::DISCARD, B::ENTER);
    $s->keys(S::SAVE, B::ENTER, $s->snap($save), B::CTRL_C, S::SAVE, B::ESC, $s->snap($back));
    $s->keys($s->step(fn (S $s) => expect($s->queue()->count())->toBe(1)), S::DISCARD, S::YES, $s->snap($discarded), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($confirm)->toContain('Discard 1 pending change(s)?')
        ->and($save)->toContain('Save these changes?')
        ->and($back)->not->toContain('Save these changes?')->toContain('1 pending change(s)')
        ->and($discarded)->toContain('Discarded.', 'No pending changes')
        ->and($s->file('staging.env'))->toBe($before);
});

// ---------- add a variable ----------

it('adds a variable in a new section', function (): void {
    // old: adds a variable in a new section
    $s = editor();
    $s->keys(S::ADD, $s->snap($name), 'CACHE_TTL', B::ENTER, $s->snap($column), S::choose('staging'), $s->snap($section), S::choose('New section'), 'Cache', B::ENTER);
    $s->keys($s->snap($kind), S::choose('Plain value'), '60', B::ENTER, $s->snap($comment), 'Cache TTL', B::ENTER, $s->snap($matrix));
    $s->keys(S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($name)->toContain('Name of the new variable', 'e.g. MAIL_HOST')
        ->and($column)->toContain('Column', '› default', 'staging')
        ->and($section)->toContain('Section', '› (no section)', 'New section...')
        ->and($kind)->toContain('Kind of value', 'Plain value', 'Secret (encrypted)')
        ->and($comment)->toContain('Layer note on CACHE_TTL in staging (optional)', 'One line of public text, never put secrets here; leave empty for none')
        ->and($matrix)->toContain('§ Cache', 'CACHE_TTL in staging: 60 *')
        ->and($s->file('staging.env'))->toContain('CACHE_TTL=60 # Cache TTL', '###### Cache ######')
        ->and($s->file('default.env'))->toContain('###### Cache ######')
        ->and($s->file('default.env'))->toContain("# CACHE_TTL=\n")
        ->and(is_file($s->dir.'/layout.json'))->toBeFalse();
});

it('adds a secret and moves the cursor to it', function (): void {
    $s = editor();
    $s->keys($s->at('MAIL_HOST', 'staging'), S::ADD, 'NEW_TOKEN', B::ENTER, $s->snap($column), B::ENTER, B::ENTER, S::choose('Secret'), 'added-secret-55', B::ENTER, B::ENTER);
    $s->keys($s->snap($matrix), S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($column)->toContain('› staging')
        ->and($matrix)->toContain("NEW_TOKEN in staging: \u{1F512} new secret *")
        ->and($s->tty->transcript())->not->toContain('added-secret-55');

    $raw = (new Vault($s->dir))->entries('staging', null)['NEW_TOKEN']->rawValue;

    expect(TuiVault::pair($s->dir)->open('staging', 'NEW_TOKEN', $raw))->toBe('added-secret-55');
});

it('validates the new name, the section name and the value', function (): void {
    $s = editor();
    $s->keys(S::ADD, '1BAD', B::ENTER, $s->snap($invalid), S::CTRL_U, 'MAIL_HOST', B::ENTER, $s->snap($exists));
    $s->keys(S::CTRL_U, 'QUEUED', B::ENTER, S::choose('default'), B::ENTER, 'q', B::ENTER, B::ENTER);
    $s->keys(S::ADD, 'QUEUED', B::ENTER, $s->snap($queuedExists), S::CTRL_U, 'OTHER', B::ENTER, B::ENTER, S::choose('New section'));
    $s->keys('  ', B::ENTER, $s->snap($blank), S::CTRL_U, 'a==b', B::ENTER, $s->snap($bad), S::CTRL_U, '  Spaced  ', B::ENTER, 'vault:x', B::ENTER, $s->snap($vault), S::CTRL_U, 'v', B::ENTER, B::ENTER);
    $s->keys($s->step(function (S $s) use (&$queued): void {
        $queued = $s->queue()->all();
    }), S::QUIT, S::YES);
    $s->run();

    expect($invalid)->toContain('Use A-Z, 0-9 and _ (not starting with a digit).')
        ->and($exists)->toContain('It exists already; open its cell to change it.')
        ->and($queuedExists)->toContain('It exists already; open its cell to change it.')
        ->and($blank)->toContain('Give the section a name.')
        ->and($bad)->toContain('Invalid section name (no control characters, no "==", at most 200 bytes).')
        ->and($vault)->toContain('A plain value cannot start with "vault:" (that prefix marks encrypted values).')
        ->and(array_column($queued, 'section', 'name'))->toBe([])
        ->and(array_column($queued, 'op'))->toBe(['set', 'set', 'layout-add', 'layout-move']);
});

it('offers the shared layout sections for a new variable in any column, and no kind for default.env', function (): void {
    // old: offers a queued add-section in "Add a variable" for the chosen column only
    $s = editor();
    $s->keys(S::SECTIONS, S::choose('Advanced'), S::choose('Add a section'), S::choose('staging'), 'Queue', B::ENTER);
    $s->keys(S::ADD, 'JOB_TTL', B::ENTER, S::choose('staging'), $s->snap($staging), B::ENTER, S::choose('Plain value'), '5', B::ENTER, B::ENTER);
    $s->keys(S::ADD, 'OTHER_TTL', B::ENTER, S::choose('default'), $s->snap($default), B::ENTER, $s->snap($value), '5', B::ENTER, B::ENTER);
    $s->keys(S::QUIT, $s->snap($quit), S::YES);

    expect($s->run())->toBe(0)
        ->and(S::entries($staging))->toBe(['› (no section)', 'New section...', 'App', 'Mail'])
        ->and(S::entries($default))->toBe(['› (no section)', 'New section...', 'App', 'Mail'])
        ->and($value)->toContain('Value of OTHER_TTL in default')
        ->and(substr_count($s->tty->transcript(), 'Kind of value') > 0)->toBeTrue()
        ->and($quit)->toContain('Discard 3 pending change(s) and quit?');
});

it('offers a section that only has a heading in a layer file, like any section of the structure', function (): void {
    // old: offers a saved empty section for its own column only
    $s = editor(['staging.env' => "# == Mail ==\nMAIL_HOST=smtp.example.com\n\n# == Empty ==\n"]);
    $s->keys(S::ADD, 'JOB_TTL', B::ENTER, S::choose('staging'), $s->snap($staging), B::ENTER, S::choose('Plain value'), '5', B::ENTER, B::ENTER);
    $s->keys(S::ADD, 'OTHER_TTL', B::ENTER, S::choose('default'), $s->snap($default), B::ENTER, '5', B::ENTER, B::ENTER);
    $s->keys(S::QUIT, $s->snap($quit), S::YES);

    expect($s->run())->toBe(0)
        ->and(S::entries($staging))->toBe(['› (no section)', 'New section...', 'App', 'Mail', 'Empty'])
        ->and(S::entries($default))->toBe(['› (no section)', 'New section...', 'App', 'Mail', 'Empty'])
        ->and($quit)->toContain('Discard 2 pending change(s) and quit?');
});

it('asks no kind for a public name', function (): void {
    $s = editor();
    $s->keys(S::ADD, 'VITE_URL', B::ENTER, S::choose('staging'), B::ENTER, $s->snap($value), 'https://x.test', B::ENTER, B::ENTER, S::QUIT, S::YES);
    $s->run();

    expect($value)->toContain('Value of VITE_URL in staging')
        ->and($s->tty->transcript())->not->toContain('Kind of value');
});

it('asks literal or expression without a default when adding a value with "${"', function (): void {
    $s = editor();
    $s->keys(S::ADD, 'URL', B::ENTER, S::choose('default'), B::ENTER, '${APP_NAME}/x', B::ENTER, $s->snap($mode), B::DOWN, B::ENTER, B::ENTER);
    $s->keys($s->step(function (S $s) use (&$queued): void {
        $queued = $s->queue()->all();
    }), S::QUIT, S::YES);
    $s->run();

    expect($mode)->toContain('Treat the value as', '› Literal text')
        ->and($queued[0]['mode'])->toBe('expression');
});

it('abandons "Add a variable" on Esc at any step before the value is queued, and keeps the variable when the comment step is left', function (Closure $keys, int $queued): void {
    $s = editor();
    $s->keys($keys($s), $s->step(function (S $s) use (&$count, &$cursor): void {
        $count = $s->queue()->count();
        $cursor = $s->editor->model()->nav->name.'/'.$s->editor->model()->nav->column;
    }), S::QUIT, S::YES);

    expect($s->run())->toBe(0)->and($count)->toBe($queued);

    if ($queued === 1) {
        expect($cursor)->toBe('NEW_VAR/staging');
    }
})->with([
    'name' => [fn (S $s): array => [S::ADD, 'NEW', ...B::ESC], 0],
    'column' => [fn (S $s): array => [S::ADD, 'NEW_VAR', B::ENTER, ...B::ESC], 0],
    'section' => [fn (S $s): array => [S::ADD, 'NEW_VAR', B::ENTER, ...S::choose('staging'), ...B::ESC], 0],
    'new section name' => [fn (S $s): array => [S::ADD, 'NEW_VAR', B::ENTER, ...S::choose('staging'), ...S::choose('New section'), ...B::ESC], 0],
    'kind' => [fn (S $s): array => [S::ADD, 'NEW_VAR', B::ENTER, ...S::choose('staging'), B::ENTER, ...B::ESC], 0],
    'value' => [fn (S $s): array => [S::ADD, 'NEW_VAR', B::ENTER, ...S::choose('staging'), B::ENTER, B::ENTER, 'v', ...B::ESC], 0],
    'secret' => [fn (S $s): array => [S::ADD, 'NEW_VAR', B::ENTER, ...S::choose('staging'), B::ENTER, ...S::choose('Secret'), 's', ...B::ESC], 0],
    'mode' => [fn (S $s): array => [S::ADD, 'NEW_VAR', B::ENTER, ...S::choose('staging'), B::ENTER, B::ENTER, '${X}', B::ENTER, ...B::ESC], 0],
    'comment (the variable stays)' => [fn (S $s): array => [S::ADD, 'NEW_VAR', B::ENTER, ...S::choose('staging'), B::ENTER, B::ENTER, 'v', B::ENTER, 'half a comment', ...B::ESC], 1],
]);

it('says no layer file can be edited when every column is read-only', function (): void {
    $dir = TuiVault::make(['real.txt' => "APP_NAME=Vault\n"]);
    symlink($dir.'/real.txt', $dir.'/default.env');
    $s = new S($dir);
    $s->keys(S::ADD, 'NEW_VAR', B::ENTER, $s->snap($add), S::SECTIONS, S::choose('Advanced'), S::choose('Add a section'), $s->snap($sections), S::QUIT);

    try {
        expect($s->run())->toBe(0)
            ->and($add)->toContain('No layer file can be edited here (see the read-only columns).')
            ->and($sections)->toContain('No layer file can be edited here (see the read-only columns).');
    } finally {
        unlink($dir.'/default.env');
    }
});

// ---------- sections ----------

it('adds and removes sections in a layer file', function (): void {
    $s = editor(['staging.env' => "# == Mail ==\n# == Empty ==\nMAIL_HOST=x\n"], environments: ['production']);
    $s->keys(S::SECTIONS, S::choose('Advanced'), $s->snap($menu), S::choose('Add a section'), $s->snap($layers), S::choose('default'), 'Zed', B::ENTER);
    $s->keys(S::SECTIONS, S::choose('Advanced'), S::choose('Remove an empty'), S::choose('staging'), $s->snap($remove), S::choose('Mail'));
    $s->keys(S::SECTIONS, S::choose('Advanced'), S::choose('Remove an empty'), S::choose('production'), $s->snap($none));
    $s->keys(S::SECTIONS, S::choose('Back'), $s->step(function (S $s) use (&$queued): void {
        $queued = $s->queue()->all();
    }));
    $s->keys(S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($menu)->toContain('Sections', 'Add a section to a layer file', 'Remove an empty section from a layer file', 'Back')
        ->and($layers)->toContain('Layer file', 'default (default.env)', 'staging (staging.env)', 'production (production.env)')
        ->and($remove)->toContain('Section to remove (it must be empty)', 'Mail', 'Empty')
        ->and($none)->toContain('production.env has no sections.')
        ->and($queued)->toBe([
            ['op' => 'add-section', 'column' => 'default', 'name' => 'Zed'],
            ['op' => 'remove-section', 'column' => 'staging', 'name' => 'Mail'],
        ])
        ->and($s->file('default.env'))->toBe("# == App ==\nAPP_NAME=Vault\n\n\n# == Mail ==\n# MAIL_HOST=\n# API_TOKEN=\n\n# == Zed ==\n")
        ->and($s->file('staging.env'))->toBe("# == Empty ==\nMAIL_HOST=x\n");
});

it('says a layer file has no sections', function (): void {
    $s = editor(['staging.env' => "MAIL_HOST=x\n"]);
    $s->keys(S::SECTIONS, S::choose('Advanced'), S::choose('Remove an empty'), S::choose('staging'), $s->snap($status), S::QUIT);

    expect($s->run())->toBe(0)->and($status)->toContain('staging.env has no sections.');
});

// ---------- review and save ----------

it('reviews a change that alters no file without asking to save', function (): void {
    $s = editor();
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'smtp.example.com'), S::SAVE, $s->snap($review), B::ENTER, $s->snap($after), S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($review)->toContain('The pending changes would not change any file.')
        ->and($after)->toContain('The pending changes would not change any file.', '1 pending change(s)')
        ->and($s->tty->transcript())->not->toContain('Save these changes?');
});

it('blocks the save while the changes cause new problems, and keeps the queue', function (): void {
    $s = editor();
    $before = $s->file('staging.env');
    $s->keys(S::ADD, 'VITE_URL', B::ENTER, S::choose('staging'), B::ENTER, '${API_TOKEN}', B::ENTER, S::choose('Expression'), B::ENTER);
    $s->keys(S::SAVE, $s->snap($review), B::ENTER, $s->snap($after), S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($review)->toContain('+VITE_URL="${API_TOKEN}"', 'Vault: VITE_URL -> API_TOKEN (encrypted) would be public in the bundle [staging]', 'Saving is blocked until the changes no longer cause these problems.')
        ->and($after)->toContain('Saving is blocked until the changes no longer cause these problems.', '1 pending change(s)')
        ->and($s->tty->transcript())->not->toContain('Save these changes?')
        ->and($s->file('staging.env'))->toBe($before);
});

it('shows problems the vault already has as existing problems and still saves', function (): void {
    $s = editor();
    unlink($s->dir.'/.gitignore');
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'smtp.changed.test'), S::SAVE, $s->snap($review), B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($review)->toContain('Existing problem: Vault: vault/.gitignore is missing')
        ->and($s->file('staging.env'))->toContain('MAIL_HOST=smtp.changed.test');
});

it('keeps the queue and reloads when a file changed on disk between review and write', function (): void {
    // old: keeps the pending changes and writes nothing when a file changed on disk
    $dir = TuiVault::seed();
    $before = (string) file_get_contents($dir.'/staging.env');
    $s = new S($dir, static function (SavePlan $plan, array $etags, ChangeSet $set) use ($dir, $before): SaveResult {
        file_put_contents($dir.'/staging.env', $before."OTHER=1\n");

        return $plan->save($etags, $set);
    });
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'lost.example.com'), S::SAVE, B::ENTER, S::YES, $s->snap($conflict), $s->step(function (S $s) use (&$cursor): void {
        $cursor = $s->editor->model()->nav->name.'/'.$s->editor->model()->nav->column;
    }), S::QUIT, $s->snap($quit), S::YES);

    expect($s->run())->toBe(0)
        ->and(preg_replace('/\s+/', ' ', (string) $conflict))->toContain('Files changed on disk since they were read: staging.env. Nothing was written. The vault is reloaded; your pending changes are kept, review them again.')
        ->and($conflict)->toContain('OTHER', 'lost.example.com *')
        ->and($cursor)->toBe('MAIL_HOST/staging')
        ->and($quit)->toContain('Discard 1 pending change(s) and quit?')
        ->and($s->file('staging.env'))->toBe($before."OTHER=1\n");
});

it('keeps the queue and reloads when a file changed on disk before the review', function (): void {
    $s = editor();
    $before = $s->file('staging.env');
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'lost.example.com'), $s->step(fn (S $s) => file_put_contents($s->dir.'/staging.env', $before."OTHER=1\n")));
    $s->keys(S::SAVE, $s->snap($conflict), $s->step(fn (S $s) => expect($s->queue()->count())->toBe(1)));
    // after the reload the etag is current: the second review shows the diff against the new file
    $s->keys(S::SAVE, $s->snap($review), B::ESC, S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($conflict)->toContain('Files changed on disk since they were read: staging.env.', 'OTHER')->and($conflict)->not->toContain('Review')
        ->and($review)->toContain('Review', '+MAIL_HOST=lost.example.com')
        ->and($s->file('staging.env'))->toBe($before."OTHER=1\n");
});

it('shows the problems when the save is rejected and keeps the queue', function (): void {
    $s = new S(TuiVault::seed(), static fn (): never => throw new SaveRejected(['Vault: rejected at the last moment.']));
    $before = $s->file('staging.env');
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'x'), S::SAVE, B::ENTER, S::YES, $s->snap($problems), B::ENTER, $s->snap($after), S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($problems)->toContain('Problems', 'Vault: rejected at the last moment.')
        ->and($after)->toContain('1 pending change(s)', 'x *')
        ->and($s->file('staging.env'))->toBe($before);
});

it('accepts a persist hook that returns the list of saved files', function (): void {
    $s = new S(TuiVault::seed(), static fn (SavePlan $plan, array $etags, ChangeSet $set): array => $plan->save($etags, $set)->saved);
    $s->keys(typeValue($s, 'MAIL_HOST', 'staging', 'y'), S::SAVE, B::ENTER, S::YES, $s->snap($saved), S::QUIT);

    expect($s->run())->toBe(0)->and($saved)->toContain('Saved: staging.env');
});

it('shows a VaultException of an action in the status line and goes on', function (): void {
    // old: keeps all-digit variable names as strings (its review ended without a save prompt: the name is refused here)
    $s = editor(['default.env' => "123=x\n"]);
    $s->keys($s->snap($matrix), typeValue($s, '123', 'default', 'y'), $s->snap($queued), S::SAVE, $s->snap($error), S::QUIT, $s->snap($quit), S::YES);

    expect($s->run())->toBe(0)
        ->and($matrix)->toContain('123')
        ->and($queued)->toContain('123 in default: y *')
        ->and($error)->toContain('Vault: change 1 has an invalid variable name (use A-Z, 0-9 and _).')
        ->and($s->tty->transcript())->not->toContain('Save these changes?')
        ->and($quit)->toContain('Discard 1 pending change(s) and quit?');
});

it('works with an environment named "0" from the columns to the saved file', function (): void {
    // old: works with an environment named "0"
    $dir = TuiVault::make(['default.env' => "APP_NAME=Vault\n", '0.env' => "MAIL_HOST=smtp.example.com\n"], ['0']);
    $s = new S($dir);
    $s->keys('c', $s->snap($columns), S::choose('default + 0'), $s->open('MAIL_HOST', '0'), $s->snap($panel), S::choose('plain value'), S::CTRL_U, 'smtp.zero.test', B::ENTER);
    $s->keys($s->open('APP_NAME', '0'), S::choose('Set a secret'), 'zero-secret', B::ENTER, S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($columns)->toContain('All columns', 'default + 0 and its variants')
        ->and($panel)->toContain('MAIL_HOST in 0', 'Plain value: smtp.example.com')
        ->and($s->file('0.env'))->toStartWith("MAIL_HOST=smtp.zero.test\nAPP_NAME=vault:v1:");
});

// ---------- invariants ----------

it('never draws a stored secret without a reveal closure, whatever is opened', function (): void {
    $s = editor(['staging.web.env' => "OTHER=1\n"]);
    $s->keys($s->open('API_TOKEN', 'staging'), S::choose('plain value'), $s->snap($field), B::ESC);
    $s->keys($s->open('API_TOKEN', 'staging.web'), $s->snap($inherited), B::ESC);
    $s->keys($s->open('API_TOKEN', 'staging'), S::choose('Add a layer note'), B::ESC, S::QUIT);
    $s->run();

    expect($field)->toMatch('/│ > {10}/u')->and($field)->not->toContain('Current value')
        ->and($inherited)->not->toContain('Reveal')
        ->and($s->tty->transcript())->not->toContain(TuiVault::SEED_SECRET)->and($s->tty->transcript())->not->toContain('Reveal');
});

it('disables and enables an override while displaying the inherited effective value', function (): void {
    $s = editor(['default.env' => "APP_NAME=base\n", 'staging.env' => "export APP_NAME='stage' # note\n"]);
    $original = $s->file('staging.env');
    $s->keys($s->open('APP_NAME', 'staging'), S::choose('Disable in this layer'), S::SAVE, B::ENTER, S::YES);
    $s->keys($s->open('APP_NAME', 'staging'), $s->snap($disabled), S::choose('Enable in this layer'), S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($disabled)->toContain('Inherited from default: base', 'Disabled definition: stage')
        ->and($s->file('staging.env'))->toBe($original);
});

it('edits the structure created through the editor API and undoes just one structure edit', function (): void {
    $dir = TuiVault::seed([]);
    $api = new EditorApi(new Vault($dir));
    $document = ['version' => 1, 'sections' => [
        ['name' => 'Storage', 'note' => 'Where files go', 'items' => [['group' => 'Import', 'items' => [['key' => 'MAIL_HOST', 'description' => 'FTP endpoint'], ['key' => 'API_TOKEN']]]]],
    ]];
    $request = new Request('POST', '/api/save', '/api/save', [], [], json_encode([
        'etags' => VaultMatrix::build(new Vault($dir))->layout()['etags'],
        'changes' => [['op' => 'layout', 'document' => $document]],
    ], JSON_THROW_ON_ERROR));
    expect($api->handle($request, 'csrf-token')->status)->toBe(200);

    $s = new S($dir);
    $staging = $s->file('staging.env');
    $s->keys('/', S::choose('FTP endpoint'), $s->snap($matrix));
    $s->keys('d', S::CTRL_U, 'Import server', B::ENTER, 'd', S::CTRL_U, 'Edited again', B::ENTER);
    $s->keys(S::UNDO, B::HOME, B::ENTER, S::SAVE, $s->snap($review), B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($matrix)->toContain('Storage', 'Import', 'FTP endpoint', 'Where files go')
        ->and($review)->toContain('staging.env', 'Edited again')->and($review)->not->toContain('Import server')->and($review)->not->toContain('layout.json')
        ->and($s->file('staging.env'))->toContain('# Edited again')->and($s->file('staging.env'))->not->toContain('Import server')->and($s->file('staging.env'))->toContain('# Where files go')
        ->and($s->file('default.env'))->not->toBe($staging)
        ->and(is_file($dir.'/layout.json'))->toBeFalse();
});

it('converts a commented override and removes active and disabled definitions together', function (): void {
    $s = editor(['default.env' => "APP_NAME=base\n", 'staging.env' => "# APP_NAME=stage\n"]);
    $s->keys('C', S::choose('staging.env'), S::choose('APP_NAME'), S::SAVE, B::ENTER, S::YES);
    $s->keys($s->step(static function (S $session): void {
        expect($session->file('staging.env'))->toContain('#~ APP_NAME=stage');
    }));
    $s->keys($s->open('APP_NAME', 'staging'), S::choose('Remove from every layer'), S::YES, S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->file('default.env'))->not->toContain('APP_NAME')
        ->and($s->file('staging.env'))->not->toContain('APP_NAME');
});

it('puts an inserted value in its canonical slot: the group of the structure, created or filled in place', function (): void {
    $s = editor(['default.env' => "# == App ==\nAPP_NAME=base\nOTHER=end\n"]);
    $s->keys(typeValue($s, 'MAIL_HOST', 'default', 'localhost'), S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->file('default.env'))->toContain("APP_NAME=base\nOTHER=end\n")
        ->and($s->file('default.env'))->toMatch('/^#+ Mail #+$/m')
        ->and($s->file('default.env'))->toContain(str_repeat('#', 60)."\nMAIL_HOST=localhost\n\n\n# == App ==\n");
});

it('imports the layer notes that agree as descriptions and only counts the ones that differ', function (): void {
    $s = editor(['default.env' => "# == Storage ==\nAPP_NAME=base # Application name\nMAIL_HOST=localhost # Import server\n", 'staging.env' => "# == Storage ==\nAPP_NAME=stage # Staged name\n"]);
    $s->keys(S::SECTIONS, S::choose('Copy layer notes to descriptions'), $s->snap($status), S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($status)->toContain('Queued descriptions: 1. Skipped invalid notes: 0. Variables whose notes differ between layers: 1.')
        ->and($s->file('default.env'))->toContain("# Import server\nMAIL_HOST=localhost\n")
        ->and($s->file('default.env'))->toContain('APP_NAME=base # Application name')
        ->and($s->file('staging.env'))->toContain('APP_NAME=stage # Staged name')
        ->and(is_file($s->dir.'/layout.json'))->toBeFalse();
});

it('skips layer notes that cannot be descriptions when copying', function (): void {
    $s = editor(['default.env' => "# == Storage ==\nAPP_NAME=base # ".str_repeat('x', 600)."\nMAIL_HOST=localhost # ok\n"]);
    $s->keys(S::SECTIONS, S::choose('Copy layer notes to descriptions'), $s->snap($status), S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($status)->toContain('Queued descriptions: 1. Skipped invalid notes: 1.');
});

it('undoes a queued disable from its cell and replaces disable with remove', function (): void {
    $s = editor(['default.env' => "APP_NAME=one\n"]);
    $s->keys($s->open('APP_NAME', 'default'), S::choose('Disable in this layer'), $s->snap($marker));
    $s->keys($s->open('APP_NAME', 'default'), $s->snap($pending), S::choose('Undo pending disable'));
    $s->keys($s->open('APP_NAME', 'default'), S::choose('Disable in this layer'));
    $s->keys($s->open('APP_NAME', 'default'), S::choose('Remove from this layer'), S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($marker)->toContain('disable *')
        ->and($pending)->toContain('Undo pending disable')
        ->and($s->file('default.env'))->not->toContain('APP_NAME');
});

it('converts a commented-only key through the per-layer picker', function (): void {
    $s = editor(['default.env' => "# COMMENTED_ONLY=value\n\nAPP_NAME=one\n"]);
    $s->keys($s->snap($before), 'C', S::choose('default.env'), S::choose('COMMENTED_ONLY'));
    $s->keys(S::SAVE, B::ENTER, S::YES, $s->snap($after), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($before)->not->toContain('COMMENTED_ONLY')
        ->and($after)->toContain('COMMENTED_ONLY')
        ->and($s->file('default.env'))->toContain('#~ COMMENTED_ONLY=value');
});

it('discards the unsaved layout placement when the only queued definition is undone', function (): void {
    $s = editor();
    $s->keys(S::ADD, 'NEW_DRAFT', B::ENTER, S::choose('default'), S::choose('New section'), 'Draft group', B::ENTER, 'value', B::ENTER, B::ENTER);
    $s->keys(B::ENTER, S::choose('Undo the pending change'), $s->snap($after), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($after)->toContain('No pending changes')
        ->and($after)->not->toContain('Draft group', 'NEW_DRAFT')
        ->and(is_file($s->dir.'/layout.json'))->toBeFalse();
});

it('detects a competing move in a derived layout when the layout etag remains null', function (): void {
    $s = editor();
    $s->keys($s->at('APP_NAME', 'default'), 'v', S::choose('Mail'), S::choose('End of group'));
    $s->keys(typeValue($s, 'APP_NAME', 'default', 'updated'));
    $s->keys($s->step(static function (S $session): void {
        $path = $session->dir.'/default.env';
        $raw = (string) file_get_contents($path);
        file_put_contents($path, str_replace('# == App ==', '# == External ==', $raw));
    }));
    $s->keys(S::SAVE, $s->snap($conflict), B::ENTER, S::SAVE, B::ENTER, S::YES, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($conflict)->toContain('This field changed on disk.')
        ->and($s->file('default.env'))->toContain('# == External ==', 'APP_NAME=updated')
        ->and(is_file($s->dir.'/layout.json'))->toBeFalse();
});
