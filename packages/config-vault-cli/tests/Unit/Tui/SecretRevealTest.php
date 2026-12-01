<?php

declare(strict_types=1);

use App\Editor\CellRevealer;
use App\Editor\KeyTtl;
use App\Editor\PromptBroker;
use App\Keys\AgeEnvelope;
use App\Keys\AgeIdentities;
use App\Keys\UserConfig;
use App\Tui\Screen;
use App\Tui\SecretReveal;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use Tests\Tui\Browser as B;
use Tests\Tui\FakeTty;
use Tests\Tui\RevealRig;
use Tests\Tui\TuiSession as S;
use Tests\Tui\TuiVault;

/*
 * Revealing one secret in the full-screen editor: the real TuiEditor and App\Tui\SecretReveal on a FakeTty, with real KeyResolver
 * instances (an env-reader closure; key commands are shell strings, a count file records how often one ran).
 */

afterEach(function (): void {
    TuiVault::cleanup();
    // a session is a reference cycle (Screen -> tick -> SecretReveal -> Screen) holding every frame drawn: free it now
    gc_collect_cycles();
});

const REVEAL_HINT = 'Resolving the private key for %s… the terminal or YubiKey may ask for a PIN or touch.';

/**
 * A session on $dir (default: TuiVault::sample()) whose editor reveals through SecretReveal.
 *
 * @param  Closure(string $dir, string $key, string $count): array<string, string>  $env  the variables the resolver sees
 * @param  ?Closure(string $dir, KeyResolver $keys): void  $setup  e.g. enables an envelope
 * @param  ?Closure(): ?PromptBroker  $brokers  SecretReveal's broker factory (null: its default)
 */
function revealRig(Closure $env, ?string $dir = null, int $ttl = 300, int $timeout = 120, bool $interruptible = true, ?Closure $setup = null, ?Closure $brokers = null): RevealRig
{
    $dir ??= TuiVault::sample();
    $variables = $env($dir, TuiVault::pair($dir)->secretKey(), escapeshellarg($dir.'/count.txt'));
    $keys = new KeyResolver($dir, static fn (string $name): ?string => $variables[$name] ?? null, $timeout);

    if ($setup !== null) {
        $setup($dir, $keys);
    }

    $made = null;
    $s = new S($dir, reveal: static function (Screen $screen) use ($dir, $keys, $ttl, $brokers, &$made): Closure {
        $clock = new KeyTtl;
        $made = new SecretReveal($screen, new CellRevealer(new Vault($dir), $keys, $clock->touch(...)), $keys, $clock, $ttl, static fn (string $env): string => sprintf(REVEAL_HINT, $env), $brokers);

        return $made->reveal(...);
    }, interruptible: $interruptible);
    $rig = new RevealRig($s, $keys, $dir);
    $rig->reveal = $made;

    return $rig;
}

/** A key command that counts its runs and prints the key. */
function countingCommand(): Closure
{
    return static fn (string $dir, string $key, string $count): array => ['VAULT_DECRYPTION_KEY_COMMAND_STAGING' => "echo run >> {$count}; echo ".escapeshellarg($key)];
}

/** A key command that counts its runs and fails (exit 3, nothing on stderr). */
function failingCommand(string $tail = 'exit 3'): Closure
{
    return static fn (string $dir, string $key, string $count): array => ['VAULT_DECRYPTION_KEY_COMMAND_STAGING' => "echo run >> {$count}; {$tail}"];
}

/** The keys of the cell panel's reveal entry on a cell, then the picker's choice. */
function revealKeys(S $s, string $name = 'API_TOKEN', string $column = 'staging'): array
{
    return [...$s->open($name, $column), ...S::choose('Reveal')];
}

/** Every frame shows the secret exactly when it shows its value view (the hint and $title), and the view was open at least once. */
function expectOnlyInValueView(FakeTty $tty, string $secret, string $title = 'API_TOKEN in staging'): void
{
    $open = 0;

    foreach ($tty->frames() as $i => $frame) {
        $text = implode("\n", $frame->lines());
        $view = str_contains($text, 'Enter/Esc: hide') && str_contains($text, ' '.$title.' ');
        $open += $view ? 1 : 0;
        expect(str_contains($text, $secret))->toBe($view, "frame {$i}");
    }

    expect($open)->toBeGreaterThan(0)
        ->and(implode("\n", $tty->screen()))->not->toContain($secret)
        ->and($tty->printed())->not->toContain($secret);
}

it('reveals in place with a plain key: no suspend, the value only while its view is open, a full repaint after', function (): void {
    $rig = revealRig(static fn (string $dir, string $key): array => ['VAULT_DECRYPTION_KEY_STAGING' => $key]);
    $s = $rig->s;
    $invalidations = null;
    $s->keys(revealKeys($s), $s->snap($open), $s->step(function (S $s) use (&$invalidations): void {
        $invalidations = $s->tty->invalidations();
    }), B::ENTER, $s->snap($closed), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->tty->suspends())->toBe(0)
        ->and($s->tty->printed())->toBe('')
        ->and($open)->toContain(TuiVault::SECRET)->and($open)->toContain('API_TOKEN in staging')->and($open)->toContain('Enter/Esc: hide')
        ->and($closed)->not->toContain(TuiVault::SECRET)
        ->and($closed)->toContain('API_TOKEN in staging was shown once and is hidden again.')
        ->and($s->tty->invalidations())->toBeGreaterThan($invalidations)
        ->and($s->reveals)->toBe([['staging', 'API_TOKEN', 'staging']]);
    expectOnlyInValueView($s->tty, TuiVault::SECRET);
});

it('suspends once for a key command, prints the hint and the limit there, and does not run it again for the same environment', function (): void {
    $rig = revealRig(countingCommand());
    $s = $rig->s;
    $s->keys(revealKeys($s), $s->snap($first), B::ENTER, $s->step(function () use ($rig, &$after): void {
        $after = [$rig->s->tty->suspends(), $rig->runs()];
    }), revealKeys($s), $s->snap($second), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($after)->toBe([1, 1])
        ->and($s->tty->suspends())->toBe(1)
        ->and($rig->runs())->toBe(1)
        ->and($s->tty->printed())->toBe(sprintf(REVEAL_HINT, 'staging')."\nThis can take up to 2 minutes; press Ctrl+C to cancel.\n")
        ->and($s->tty->lines())->toBe(0)
        ->and($first)->toContain(TuiVault::SECRET)
        ->and($second)->toContain(TuiVault::SECRET);
    expectOnlyInValueView($s->tty, TuiVault::SECRET);
});

it('says that Ctrl+C closes the editor when the terminal has no signals, and names a missing time limit', function (): void {
    $rig = revealRig(countingCommand(), timeout: 0, interruptible: false);
    $rig->s->keys(revealKeys($rig->s), B::ENTER, S::QUIT);

    expect($rig->s->run())->toBe(0)
        ->and($rig->s->tty->printed())->toContain("\nThere is no time limit. Ctrl+C closes the editor and discards the pending changes.\n");
});

it('reveals through the age envelope on the normal screen where no prompt broker can be made: one suspend, the hint and exactly one age call for two reveals', function (): void {
    $bin = sys_get_temp_dir().'/vault-tui-age-'.bin2hex(random_bytes(4));
    mkdir($bin.'/xdg/config-vault', 0777, true);
    $path = (string) getenv('PATH');

    try {
        $rig = revealRig(static fn (): array => [], setup: static function (string $dir, KeyResolver $keys) use ($bin, $path): void {
            file_put_contents($bin.'/secret', TuiVault::pair($dir)->secretKey()."\n");
            file_put_contents($bin.'/age', "#!/bin/sh\necho \"\$@\" >> {$bin}/calls\ncat {$bin}/secret\n");
            chmod($bin.'/age', 0755);
            putenv('PATH='.$bin.':'.$path);
            file_put_contents($dir.'/staging.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
            file_put_contents($bin.'/xdg/config-vault/identities.txt', "# name: test\nAGE-SECRET-KEY-1TEST\n");
            $keys->useEnvelope(new AgeEnvelope($dir, new AgeIdentities(new UserConfig(static fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $bin.'/xdg' : null))));
        }, brokers: static fn (): ?PromptBroker => null);
        $s = $rig->s;
        $s->keys(revealKeys($s), $s->snap($first), B::ENTER, revealKeys($s), $s->snap($second), B::ENTER, S::QUIT);

        expect($s->run())->toBe(0)
            ->and($s->tty->suspends())->toBe(1)
            ->and($s->tty->printed())->toContain(sprintf(REVEAL_HINT, 'staging'))
            ->and(count(file($bin.'/calls')))->toBe(1)
            ->and($first)->toContain(TuiVault::SECRET)
            ->and($second)->toContain(TuiVault::SECRET);
    } finally {
        putenv('PATH='.$path);
        array_map(unlink(...), array_filter(glob($bin.'/{,xdg/config-vault/}*', GLOB_BRACE) ?: [], is_file(...)));
        @rmdir($bin.'/xdg/config-vault');
        @rmdir($bin.'/xdg');
        @rmdir($bin);
    }
});

it('reveals an inherited secret in the column that defines it', function (): void {
    $rig = revealRig(static fn (string $dir, string $key): array => ['VAULT_DECRYPTION_KEY_STAGING' => $key]);
    $s = $rig->s;
    $s->keys($s->open('API_TOKEN', 'staging.web'), $s->snap($panel), S::choose('Reveal'), $s->snap($open), B::ENTER, $s->snap($closed), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($panel)->toContain('Reveal the secret in staging (shown once)')
        ->and($open)->toContain(TuiVault::SECRET)->and($open)->toContain('API_TOKEN in staging')
        ->and($closed)->toContain('API_TOKEN in staging was shown once and is hidden again.')
        ->and($s->reveals)->toBe([['staging', 'API_TOKEN', 'staging']]);
    expectOnlyInValueView($s->tty, TuiVault::SECRET);
});

it('keeps a failure readable on the normal screen until Enter, then Back keeps the queue and the cursor and retries nothing', function (): void {
    $rig = revealRig(failingCommand());
    $s = $rig->s;
    $s->keys($s->open('APP_DEBUG', 'staging'), S::choose('plain value'), S::CTRL_U, '2', B::ENTER);
    $s->keys(revealKeys($s), B::ENTER, $s->snap($pick), B::ENTER, $s->snap($back), $s->step(function (S $s) use (&$state): void {
        $state = [$s->queue()->count(), $s->editor->model()->nav->name, $s->editor->model()->nav->column];
    }), null, null, S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($s->tty->suspends())->toBe(1)
        ->and($s->tty->cookeds())->toBe(1)
        ->and($s->tty->lines())->toBe(1)
        ->and($s->tty->printed())->toContain(sprintf(REVEAL_HINT, 'staging'))
        ->and($s->tty->printed())->toContain("\nVault: VAULT_DECRYPTION_KEY_COMMAND_STAGING for environment \"staging\" failed (exit code 3).\nPress Enter to return to the editor.")
        ->and($pick)->toContain('Key for staging')->and($pick)->toContain('(exit code 3)')
        ->and(S::entries($pick))->toBe(['Retry', '› Back'])
        ->and($back)->toContain('failed (exit code 3)')
        ->and($state)->toBe([1, 'API_TOKEN', 'staging'])
        ->and($rig->runs())->toBe(1)
        ->and($s->tty->transcript())->not->toContain(TuiVault::SECRET);
});

it('runs the key command again only when Retry is chosen', function (): void {
    $rig = revealRig(failingCommand());
    $s = $rig->s;
    $s->keys(revealKeys($s), B::ENTER, $s->step(function () use ($rig, &$before): void {
        $before = $rig->runs();
    }), S::choose('Retry'), B::ENTER, B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($before)->toBe(1)
        ->and($rig->runs())->toBe(2)
        ->and($s->tty->suspends())->toBe(2)
        ->and($s->tty->lines())->toBe(2);
});

it('reveals after a Retry that succeeds', function (): void {
    // fails on the first run, prints the key on the second
    $rig = revealRig(static fn (string $dir, string $key, string $count): array => [
        'VAULT_DECRYPTION_KEY_COMMAND_STAGING' => "echo run >> {$count}; [ \$(wc -l < {$count}) -ge 2 ] || exit 3; echo ".escapeshellarg($key),
    ]);
    $s = $rig->s;
    $s->keys(revealKeys($s), B::ENTER, S::choose('Retry'), $s->snap($open), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($rig->runs())->toBe(2)
        ->and($open)->toContain(TuiVault::SECRET);
    expectOnlyInValueView($s->tty, TuiVault::SECRET);
});

it('reports a key command that takes longer than the limit', function (): void {
    $rig = revealRig(failingCommand('sleep 5'), timeout: 1);
    $s = $rig->s;
    $started = microtime(true);
    $s->keys(revealKeys($s), B::ENTER, $s->snap($pick), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and(microtime(true) - $started)->toBeLessThan(4.0)
        ->and($s->tty->printed())->toContain('This can take up to 1 second; press Ctrl+C to cancel.')
        ->and($s->tty->printed())->toContain('failed: timed out after 1s.')
        ->and($pick)->toContain('timed out after 1s');
});

it('stops the key command on Ctrl+C and lands in the failure path with the editor alive', function (): void {
    $rig = revealRig(failingCommand('sleep 5'));
    $s = $rig->s;
    $s->tty->onSuspend(static fn (FakeTty $tty) => $tty->interrupt());
    $started = microtime(true);
    $s->keys(revealKeys($s), B::ENTER, $s->snap($pick), B::ENTER, $s->snap($back), S::QUIT);

    expect($s->run())->toBe(0)
        ->and(microtime(true) - $started)->toBeLessThan(4.0)
        ->and($s->tty->printed())->toContain('Vault: resolving the private key for environment "staging" was cancelled with Ctrl+C.')
        ->and($pick)->toContain('was cancelled')
        ->and($back)->toContain('was cancelled with Ctrl+C')
        ->and($rig->keys->isResolved('staging'))->toBeFalse();
});

it('stops the key command and ends the editor with code 1 when the input closes while it runs', function (): void {
    // SIGTERM / SIGHUP while the key command runs: the command is not waited for and its key is never memoised
    $rig = revealRig(static fn (string $dir, string $key, string $count): array => ['VAULT_DECRYPTION_KEY_COMMAND_STAGING' => "echo run >> {$count}; sleep 3; echo ".escapeshellarg($key)]);
    $s = $rig->s;
    $s->tty->onSuspend(static fn (FakeTty $tty) => $tty->close());
    $started = microtime(true);
    $s->keys(revealKeys($s), B::ENTER, S::QUIT);

    expect($s->run())->toBe(1)
        ->and(microtime(true) - $started)->toBeLessThan(2.5)
        ->and($rig->keys->isResolved('staging'))->toBeFalse()
        ->and($s->tty->printed())->not->toContain('Press Enter to return to the editor.');
});

it('returns to the editor when Ctrl+C is pressed at "Press Enter"', function (): void {
    $rig = revealRig(failingCommand());
    $s = $rig->s;
    $s->keys(revealKeys($s), static fn (FakeTty $tty) => $tty->interrupt(), $s->snap($pick), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->tty->lines())->toBe(0)
        ->and($pick)->toContain('Key for staging');
});

it('ends the editor when the input closes at "Press Enter"', function (): void {
    $rig = revealRig(failingCommand());
    $s = $rig->s;
    $s->keys(revealKeys($s));

    expect($s->run())->toBe(1)
        ->and($s->tty->printed())->toContain('Press Enter to return to the editor.');
});

it('turns a key command killed by a signal into a failure, not a crash', function (): void {
    $rig = revealRig(failingCommand('kill -9 $$'));
    $s = $rig->s;
    $s->keys(revealKeys($s), B::ENTER, $s->snap($pick), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($pick)->toContain('Key for staging')
        ->and($s->tty->printed())->toContain('Press Enter to return to the editor.');
});

it('warns about control characters and shows a multi-line secret on several lines', function (): void {
    $dir = TuiVault::make([
        'default.env' => "APP_NAME=Demo\n",
        'staging.env' => "API_TOKEN={secret:staging:API_TOKEN:ab\x07c\x1Bd}\nPEM={secret:staging:PEM:-----BEGIN KEY-----\nMIIBOgIBAAJBAKj34GkxFhD9\n-----END KEY-----}\n",
    ]);
    $rig = revealRig(static fn (string $dir, string $key): array => ['VAULT_DECRYPTION_KEY_STAGING' => $key], $dir);
    $s = $rig->s;
    $s->keys(revealKeys($s), $s->snap($controls), B::ENTER, revealKeys($s, 'PEM'), $s->snap($pem), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($controls)->toContain('ab?c?d')
        ->and($controls)->toContain('2 control character(s) are shown as ?; use export for the exact value.')
        ->and($pem)->toMatch('/│ +-----BEGIN KEY----- +│\n.*│ +MIIBOgIBAAJBAKj34GkxFhD9 +│\n.*│ +-----END KEY----- +│/u')
        ->and($pem)->not->toContain('control character')
        ->and($s->tty->transcript())->not->toContain("\x07")->and($s->tty->transcript())->not->toContain("\x1B");
    expectOnlyInValueView($s->tty, 'MIIBOgIBAAJBAKj34GkxFhD9', 'PEM in staging');
});

it('drops the key after the TTL, closes the open value and resolves the key again on the next reveal', function (): void {
    $rig = revealRig(countingCommand(), ttl: 1);
    $s = $rig->s;
    $s->keys(revealKeys($s), $s->snap($open), static fn () => usleep(1_100_000), $s->snap($closed), $s->step(function () use ($rig, &$state): void {
        $state = [$rig->keys->isResolved('staging'), $rig->runs()];
    }), revealKeys($s), $s->snap($again), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($open)->toContain(TuiVault::SECRET)
        ->and($closed)->not->toContain(TuiVault::SECRET)
        ->and($closed)->toContain('The key was dropped after 1 second; the value is hidden.')
        ->and($state)->toBe([false, 1])
        ->and($again)->toContain(TuiVault::SECRET)
        ->and($rig->runs())->toBe(2)
        ->and($s->tty->suspends())->toBe(2);
    expectOnlyInValueView($s->tty, TuiVault::SECRET);
});

it('drops the key after the TTL while the matrix is shown, without a value view to close', function (): void {
    $rig = revealRig(static fn (string $dir, string $key): array => ['VAULT_DECRYPTION_KEY_STAGING' => $key], ttl: 1);
    $s = $rig->s;
    $s->keys(revealKeys($s), B::ENTER, $s->step(function () use ($rig, &$before): void {
        $before = $rig->keys->isResolved('staging');
    }), static fn () => usleep(1_100_000), null, $s->step(function () use ($rig, &$after): void {
        $after = $rig->keys->isResolved('staging');
    }), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($before)->toBeTrue()
        ->and($after)->toBeFalse();
});

it('never starts a key command when locate() refuses the cell', function (string $column, string $name, string $message): void {
    $dir = TuiVault::sample();
    $target = $dir.'/other.env';
    file_put_contents($target, (string) file_get_contents($dir.'/staging.env'));
    unlink($dir.'/staging.web.env');
    symlink($target, $dir.'/staging.web.env');
    $rig = revealRig(countingCommand(), $dir);
    $rig->reveal->reveal($column, $name, 'staging');
    $rig->s->keys($rig->s->snap($shown), S::QUIT);

    expect($rig->s->run())->toBe(0)
        ->and($shown)->toContain($message)
        ->and($rig->runs())->toBe(0)
        ->and($rig->s->tty->suspends())->toBe(0)
        ->and($rig->keys->isResolved('staging'))->toBeFalse();
})->with([
    'default column' => ['default', 'APP_NAME', 'Vault: default.env holds no encrypted values.'],
    'not encrypted' => ['staging', 'APP_DEBUG', 'Vault: APP_DEBUG is not encrypted in column "staging".'],
    'symbolic link' => ['staging.web', 'API_TOKEN', 'is a symbolic link; the editor does not read through it.'],
    'not defined' => ['staging', 'NOPE', 'NOPE is not defined in the file of column'],
]);

it('shows the missing-key error in the status line when no source has a key', function (): void {
    $rig = revealRig(static fn (): array => []);
    $s = $rig->s;
    $s->keys(revealKeys($s), $s->snap($shown), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->tty->suspends())->toBe(0)
        ->and($shown)->toContain('Vault: no decryption key for environment "staging"');
});

it('forgets every key on shutdown', function (): void {
    $rig = revealRig(static fn (string $dir, string $key): array => ['VAULT_DECRYPTION_KEY_STAGING' => $key]);
    $s = $rig->s;
    $s->keys(revealKeys($s), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($rig->keys->isResolved('staging'))->toBeTrue();

    $rig->reveal->shutdown();

    expect($rig->keys->isResolved('staging'))->toBeFalse();
});

it('reveals a parked secret only in the value view', function (): void {
    $dir = TuiVault::sample();
    $path = $dir.'/staging.env';
    $contents = file_get_contents($path);
    file_put_contents($path, preg_replace('/^API_TOKEN=/m', '#~ API_TOKEN=', $contents));
    $rig = revealRig(static fn (string $dir, string $key): array => ['VAULT_DECRYPTION_KEY_STAGING' => $key], $dir);
    $s = $rig->s;
    $s->keys($s->open('API_TOKEN', 'staging'), S::choose('Reveal disabled secret'), B::ESC, S::QUIT);

    expect($s->run())->toBe(0);
    expectOnlyInValueView($s->tty, TuiVault::SECRET);
});
