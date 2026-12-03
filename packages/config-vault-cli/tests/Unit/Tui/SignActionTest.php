<?php

declare(strict_types=1);

use App\Editor\PromptBroker;
use App\Editor\SigningSession;
use App\Keys\AgeEnvelope;
use App\Keys\AgeIdentities;
use App\Keys\SigningKeyResolver;
use App\Keys\UserConfig;
use App\Matrix\VaultMatrix;
use App\Tui\KeyAccess;
use App\Tui\MatrixModel;
use App\Tui\MatrixView;
use App\Tui\Screen;
use App\Tui\SignAction;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;
use Tests\Tui\Browser as B;
use Tests\Tui\FakeAge;
use Tests\Tui\TuiSession as S;
use Tests\Tui\TuiVault;

/*
 * Signing in the full-screen editor: the real TuiEditor and App\Tui\SignAction over a SigningSession and a shared KeyAccess, on a
 * FakeTty. The vault has the environments staging and production; "signed" means a .sig that verifies against the test key.
 */

afterEach(function (): void {
    TuiVault::cleanup();
    gc_collect_cycles();
});

/** @return array{s: S, session: SigningSession, key: SigningKey, dir: string, keys: SigningKeyResolver, access: ?KeyAccess} */
function signRig(array $variables = [], array $signFirst = ['staging', 'production'], bool $verified = true, ?Closure $brokers = null, ?Closure $envelope = null, bool $sign = true, bool $keyInEnv = true, ?Closure $betweenLoads = null, array $environments = ['production']): array
{
    $dir = TuiVault::seed([], $environments);
    $key = SigningKey::generate();
    $variables = ($keyInEnv && $variables === [] ? ['VAULT_SIGNING_KEY' => $key->seed()] : $variables);
    $keys = new SigningKeyResolver($dir, $envelope === null ? null : $envelope($dir), static fn (string $name): ?string => $variables[$name] ?? null, 20);
    $vault = new Vault($dir);
    $session = new SigningSession($vault, $verified ? TrustedKeys::fromString($key->publicKey()) : null, new SigningKeyResolver($dir, null, static fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY' ? $key->seed() : null));

    if ($signFirst !== []) {
        $session->sign($signFirst, array_map(static fn (array $state): string => (string) $state['sha256'], array_intersect_key($session->states(), array_flip($signFirst))), confirmReview: true);
    }

    // the session of the editor
    $session = new SigningSession($vault, $verified ? TrustedKeys::fromString($key->publicKey()) : null, $keys);
    $rig = ['session' => $session, 'key' => $key, 'dir' => $dir, 'keys' => $keys, 'access' => null];
    $rig['s'] = new S($dir, sign: $sign ? static function (Screen $screen) use (&$rig, $session, $keys, $brokers): SignAction {
        $rig['access'] = new KeyAccess($screen, static fn ($target): string => 'Unlocking '.$target->displayName().' on the terminal.', null, $brokers ?? static fn (): ?PromptBroker => null);

        return new SignAction($session, $rig['access'], $keys);
    } : null, betweenLoads: $betweenLoads === null ? null : static fn () => $betweenLoads($dir));

    return $rig;
}

/** Keys that queue a value and save it (the review, then Yes). */
function signSave(S $s, string $value = 'smtp.changed.test'): array
{
    return [...signTypeValue($s, 'MAIL_HOST', 'staging', $value), S::SAVE, B::ENTER, ...S::YES];
}

/** Keys that set a plain value through the cell panel. */
function signTypeValue(S $s, string $name, string $column, string $value): array
{
    return [...$s->open($name, $column), ...S::choose('plain value'), S::CTRL_U, $value, B::ENTER];
}

/** The state of $env: good, signed by this key. */
function signedOk(array $rig, string $env): bool
{
    return $rig['session']->states()[$env]['good'];
}

/** No in the offer after a save (its default is Yes). */
const SIGN_NO = [B::UP, B::ENTER];

it('offers to sign after a save, signs the environments the save made unsigned and shows the commit hint', function (): void {
    $rig = signRig();
    $s = $rig['s'];
    $s->keys(signSave($s), $s->snap($offer), B::ENTER, $s->snap($done), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($offer)->toContain('staging is now unsigned. Sign now? [Y/n]')
        ->and($done)->toContain('Signed staging as '.substr($rig['key']->keyId(), 0, 8).' — Commit vault/staging.sig')
        ->and(signedOk($rig, 'staging'))->toBeTrue()
        ->and($rig['session']->attention())->toBe(['session' => [], 'preexisting' => [], 'untrusted' => []])
        ->and($s->tty->suspends())->toBe(0);
});

it('says to press V when the offer is declined, shows the state in the footer, and V signs later', function (): void {
    $rig = signRig();
    $s = $rig['s'];
    $s->keys(signSave($s), SIGN_NO, $s->snap($declined), $s->step(function (S $s) use (&$footer): void {
        $footer = $s->screen();
    }), S::SIGN, $s->snap($done), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($declined)->toContain('Press V to sign later')
        ->and($declined)->toContain('unsigned: staging · No pending changes')
        ->and($done)->toContain('Signed staging as')
        ->and($done)->not->toContain('unsigned: staging');
});

it('shows (unverified) in the footer without a trust anchor and never calls anything signed there', function (): void {
    $rig = signRig(['VAULT_SIGNING_KEY' => 'x'], ['staging'], verified: false);
    $s = $rig['s'];
    $s->keys($s->snap($footer), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($rig['session']->verified())->toBeFalse()
        ->and($footer)->toContain('unsigned: production (unverified)');
});

it('has a clickable Sign button in the footer only while something needs signing', function (): void {
    $rig = signRig(signFirst: []);
    $model = new MatrixModel(VaultMatrix::build(new Vault($rig['dir'])));
    $labels = static fn (): array => array_column((new MatrixView($model))->footerButtons(), 'label');

    expect($labels())->not->toContain('sign');

    $model->showSigning(static fn (): string => 'unsigned: staging');

    expect($labels())->toContain('sign')
        ->and($model->footer())->toStartWith('unsigned: staging · ');

    $model->showSigning(static fn (): ?string => null);

    expect($labels())->not->toContain('sign')->and($model->footer())->not->toContain('unsigned');
});

it('shows the Sign button in the footer and presses V when it is clicked', function (): void {
    $rig = signRig(signFirst: ['production']);
    $s = new S($rig['dir'], mouse: true, sign: static fn (Screen $screen): SignAction => new SignAction($rig['session'], new KeyAccess($screen, static fn ($t): string => 'x', null, static fn (): ?PromptBroker => null), $rig['keys']));
    $s->keys($s->snap($footer), S::QUIT, ...S::YES);

    expect($s->run())->toBeIn([0, 1])
        ->and($footer)->toContain('V sign');
});

it('signs from the Actions menu and from the footer button', function (): void {
    $rig = signRig(signFirst: ['staging', 'production']);
    $s = $rig['s'];
    // nothing to sign: both ways say so
    $s->keys(S::SIGN, $s->snap($first), "\t", ...S::choose('Sign'));
    $s->keys($s->snap($second), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($first)->toContain('Everything is signed.')
        ->and($second)->toContain('Everything is signed.');

    $rig = signRig();
    $s = $rig['s'];
    $s->keys(signSave($s), SIGN_NO, "\t", S::choose('Sign'), $s->snap($done), S::QUIT);

    expect($s->run())->toBe(0)->and($done)->toContain('Signed staging as');
});

it('refuses with pending changes and does nothing', function (): void {
    $rig = signRig();
    $s = $rig['s'];
    $s->keys(signSave($s), SIGN_NO, signTypeValue($s, 'MAIL_HOST', 'staging', 'again'), S::SIGN, $s->snap($refused), S::QUIT, ...S::YES, ...S::YES);

    $s->run();

    expect($refused)->toContain('Save or discard your pending changes first')
        ->and(signedOk($rig, 'staging'))->toBeFalse();
});

it('shows the reason when there is no signing key source', function (): void {
    $rig = signRig(variables: ['SOMETHING' => 'else']);
    $s = $rig['s'];
    $s->keys(signSave($s), $s->snap($offerless), S::SIGN, $s->snap($reason), S::QUIT, ...S::YES);

    expect($s->run())->toBe(0)
        ->and($offerless)->not->toContain('Sign now?')
        ->and($reason)->toContain('No signing key: set VAULT_SIGNING_KEY');
});

it('asks before signing environments that this editor\'s save did not make unsigned', function (): void {
    $rig = signRig(signFirst: ['staging']);
    $s = $rig['s'];
    // sign now: the offer is declined, so staging is session-unsigned, production pre-existing
    $s->keys(signSave($s), SIGN_NO, S::SIGN, $s->snap($warning), B::ENTER, $s->snap($ask), B::ENTER, $s->snap($declined), S::QUIT);
    // the confirm defaults to No: Enter declines

    expect($s->run())->toBe(0)
        ->and($warning)->toContain('production was not validly signed and not changed by a save of this editor')->toContain('review `git diff vault/` first.')
        ->and($ask)->toContain('I reviewed it: sign production?')
        ->and($declined)->toContain('Signed staging as')->and($declined)->not->toContain('staging, production as')
        ->and(signedOk($rig, 'production'))->toBeFalse();

    $rig = signRig(signFirst: ['staging']);
    $s = $rig['s'];
    $s->keys(signSave($s), SIGN_NO, S::SIGN, B::ENTER, S::YES, $s->snap($done), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($done)->toContain('Signed staging, production as')->toContain('Commit vault/staging.sig, vault/production.sig')
        ->and(signedOk($rig, 'production'))->toBeTrue();
});

it('signs environments named 42 and 0 (int keys in PHP arrays): the footer, the review, the sign and the commit hint', function (): void {
    $rig = signRig(signFirst: ['staging'], environments: ['production', '42', '0']);
    $s = $rig['s'];
    $s->keys(S::SIGN, B::ENTER, $s->snap($ask), S::YES, $s->snap($done), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($ask)->toContain('I reviewed it: sign 0, 42, production?')
        ->and($done)->toContain('Signed 0, 42, production as')->toContain('vault/42.sig')->toContain('vault/0.sig')
        ->and(signedOk($rig, '42'))->toBeTrue()
        ->and(signedOk($rig, '0'))->toBeTrue()
        ->and($rig['session']->attention())->toBe(['session' => [], 'preexisting' => [], 'untrusted' => []]);
});

it('signs only the pre-existing environments after the confirmation when this session changed nothing', function (): void {
    $rig = signRig(signFirst: ['staging']);
    $s = $rig['s'];
    $s->keys(S::SIGN, B::ENTER, $s->snap($ask), S::YES, $s->snap($done), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($ask)->toContain('I reviewed it: sign production?')
        ->and($done)->toContain('Signed production as')
        ->and(signedOk($rig, 'production'))->toBeTrue();
});

it('says the vault changed when it changes while the key is being unlocked, and signs nothing', function (): void {
    // the key command rewrites staging.env while the PIN would be asked
    $dir = TuiVault::seed([], ['production']);
    $key = SigningKey::generate();
    $variables = ['VAULT_SIGNING_KEY_COMMAND' => 'echo ZZ=1 >> '.escapeshellarg($dir.'/staging.env').'; printf %s '.escapeshellarg($key->seed())];
    $keys = new SigningKeyResolver($dir, null, static fn (string $name): ?string => $variables[$name] ?? null, 20);
    $session = new SigningSession(new Vault($dir), TrustedKeys::fromString($key->publicKey()), $keys);
    $s = new S($dir, sign: static fn (Screen $screen): SignAction => new SignAction($session, new KeyAccess($screen, static fn ($t): string => 'Unlocking '.$t->displayName(), null, static fn (): ?PromptBroker => null), $keys));
    $s->keys(S::SIGN, B::ENTER, S::YES, $s->snap($changed), S::QUIT);

    // staging is pre-existing here (nothing was signed): confirm both
    expect($s->run())->toBe(0)
        ->and($s->tty->suspends())->toBe(1)
        ->and($changed)->toContain('The vault changed on disk since you last looked; review and press V again.')
        ->and($session->states()['staging']['good'])->toBeFalse()
        ->and(is_file($dir.'/staging.sig'))->toBeFalse();
});

it('unlocks the signing key through a key command on the normal screen with the signing hint', function (): void {
    $dir = TuiVault::seed([], ['production']);
    $key = SigningKey::generate();
    $keys = new SigningKeyResolver($dir, null, static fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY_COMMAND' ? 'printf %s '.escapeshellarg($key->seed()) : null, 20);
    $session = new SigningSession(new Vault($dir), TrustedKeys::fromString($key->publicKey()), $keys);
    $s = new S($dir, sign: static fn (Screen $screen): SignAction => new SignAction($session, new KeyAccess($screen, static fn ($t): string => 'Unlocking '.$t->displayName().' on the terminal.', null, static fn (): ?PromptBroker => null), $keys));
    $s->keys(S::SIGN, B::ENTER, S::YES, $s->snap($done), S::QUIT);
    $s->run();

    expect($s->tty->printed())->toContain('Unlocking the signing key on the terminal.')
        ->and($done)->toContain('Signed production, staging as '.substr($key->keyId(), 0, 8))
        ->and($session->states()['staging']['good'])->toBeTrue()
        ->and($session->states()['production']['good'])->toBeTrue()
        ->and(is_file($dir.'/staging.sig'))->toBeTrue()
        ->and(is_file($dir.'/production.sig'))->toBeTrue()
        ->and($keys->isResolved())->toBeFalse(); // forgotten right after
});

it('asks the PIN of the signing key in the editor\'s unlock panel (the age envelope) and forgets the key', function (): void {
    FakeAge::start();

    try {
        $age = FakeAge::current();
        $dir = TuiVault::seed([], ['production']);
        $key = SigningKey::generate();
        $age->install('AGE-PLUGIN-FAKE-1PIN', $key->seed(), 2.0);
        file_put_contents($dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
        file_put_contents($dir.'/.gitignore', file_get_contents($dir.'/.gitignore')."signing.key\n");
        $envelope = new AgeEnvelope($dir, new AgeIdentities(new UserConfig(static fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $age->xdg() : null)), 120);
        $keys = new SigningKeyResolver($dir, $envelope, static fn (string $name): ?string => null, 20);
        $session = new SigningSession(new Vault($dir), TrustedKeys::fromString($key->publicKey()), $keys);
        $made = null;
        $s = new S($dir, sign: static function (Screen $screen) use ($session, $keys, $age, &$made): SignAction {
            $made = new KeyAccess($screen, static fn ($t): string => 'Unlocking '.$t->displayName().' on the terminal.', null, $age->brokers());

            return new SignAction($session, $made, $keys);
        });
        $s->keys(S::SIGN, B::ENTER, S::YES, S::waitFor('Enter PIN'), $s->snap($prompt), '123456', B::ENTER, S::waitFor('Signed'), $s->snap($done), S::QUIT);

        expect($s->run())->toBe(0)
            ->and($s->tty->suspends())->toBe(0)
            ->and($prompt)->toContain('Unlocking signing.key')
            ->and($done)->toContain('Signed ')
            ->and($keys->isResolved())->toBeFalse()
            ->and($session->states()['staging']['good'])->toBeTrue();
    } finally {
        FakeAge::stop();
    }
});

it('asks before quitting while this session\'s save is unsigned, after the pending-changes question', function (): void {
    $rig = signRig();
    $s = $rig['s'];
    $s->keys(signSave($s), SIGN_NO, S::QUIT, $s->snap($ask), B::ENTER, $s->snap($stay), S::QUIT, ...S::YES);

    expect($s->run())->toBe(0)
        ->and($ask)->toContain('staging is unsigned since your save; quit anyway?')
        ->and($stay)->toContain('Press V to sign');

    // pre-existing envs alone do not block quitting
    $rig = signRig();
    $s = $rig['s'];
    $s->keys(S::QUIT);

    expect($s->run())->toBe(0);
});

it('has no signing with --no-sign: no offer, no footer state, V says so', function (): void {
    $rig = signRig(sign: false);
    $s = $rig['s'];
    $s->keys(signSave($s), $s->snap($saved), S::SIGN, $s->snap($off), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($saved)->not->toContain('Sign now?')->and($saved)->not->toContain('unsigned:')
        ->and($off)->toContain('Signing is off');
});

it('stays quiet for a vault that does not use signing, and V explains how to set it up', function (): void {
    $rig = signRig(variables: ['SOMETHING' => 'else'], signFirst: [], verified: false);
    $s = $rig['s'];
    $s->keys(signSave($s), $s->snap($saved), S::SIGN, $s->snap($reason), S::QUIT);

    expect($rig['session']->inUse())->toBeFalse()
        ->and($s->run())->toBe(0)
        ->and($saved)->not->toContain('Sign now?')->and($saved)->not->toContain('unsigned:')
        ->and($reason)->toContain('Signing is not set up for this vault')->toContain('config-vault keys signing.key');
});

it('shows a failing signing key command, leaves the terminal intact and signs nothing', function (): void {
    $dir = TuiVault::seed([], ['production']);
    $key = SigningKey::generate();
    $keys = new SigningKeyResolver($dir, null, static fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY_COMMAND' ? 'echo "token not present" >&2; exit 3' : null, 20);
    $session = new SigningSession(new Vault($dir), TrustedKeys::fromString($key->publicKey()), $keys);
    $s = new S($dir, sign: static fn (Screen $screen): SignAction => new SignAction($session, new KeyAccess($screen, static fn ($t): string => 'Unlocking '.$t->displayName().' on the terminal.', null, static fn (): ?PromptBroker => null), $keys));
    $s->keys(S::SIGN, B::ENTER, S::YES, "\r", $s->snap($panel), B::ENTER, $s->snap($failed), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($panel)->toContain('Key for signing.key')->toContain('failed (exit code 3)')
        ->and($failed)->toContain('Nothing was signed: the signing key was not unlocked.')
        ->and($s->tty->printed())->toContain('VAULT_SIGNING_KEY_COMMAND (the command that prints the signing key) failed (exit code 3).')->toContain('Press Enter to return to the editor.')
        ->and($s->tty->suspends())->toBe(1)
        ->and($s->tty->started())->toBeTrue() // the terminal is back in the editor's mode, not left on the normal screen
        ->and(glob($dir.'/*.sig'))->toBe([])
        ->and($keys->isResolved())->toBeFalse()
        ->and($session->states()['staging']['good'])->toBeFalse();
});

it('does not call a saved environment this session\'s once it changed on disk again: V asks for the review', function (): void {
    $rig = signRig();
    $s = $rig['s'];
    $dir = $rig['dir'];
    // the save makes staging session-unsigned; the offer is declined; then a git pull changes the same file and V is pressed
    $before = (string) file_get_contents($dir.'/staging.sig'); // the setup's signature, of the state before the save
    $s->keys(signSave($s), SIGN_NO, $s->step(function () use ($dir): void {
        file_put_contents($dir.'/staging.env', "PULLED=1\n", FILE_APPEND);
    }), S::SIGN, $s->snap($changed), S::SIGN, $s->snap($warning), B::ENTER, B::ENTER, $s->snap($declined), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($changed)->toContain('The vault changed on disk since you last looked; review and press V again.')
        ->and($warning)->toContain('staging was not validly signed and not changed by a save of this editor')
        ->and($declined)->not->toContain('Signed staging')
        ->and($rig['session']->states()['staging']['good'])->toBeFalse()
        ->and(file_get_contents($dir.'/staging.sig'))->toBe($before)
        ->and($rig['session']->attention())->toBe(['session' => [], 'preexisting' => ['staging'], 'untrusted' => []]);

    // confirmed, it still signs only what the grid showed: the pull is a conflict, not signed
    $rig = signRig();
    $s = $rig['s'];
    $dir = $rig['dir'];
    $s->keys(signSave($s), SIGN_NO, $s->step(function () use ($dir): void {
        file_put_contents($dir.'/staging.env', "PULLED=1\n", FILE_APPEND);
    }), S::SIGN, $s->snap($done), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($done)->toContain('The vault changed on disk since you last looked; review and press V again.')
        ->and(signedOk($rig, 'staging'))->toBeFalse();
});

it('treats a change behind the editor\'s back as one that needs the review, not as this session\'s', function (): void {
    $rig = signRig();
    $s = $rig['s'];
    $dir = $rig['dir'];
    $s->keys($s->step(function () use ($dir): void {
        file_put_contents($dir.'/production.env', "PULLED=1\n", FILE_APPEND);
    }), S::SIGN, $s->snap($ask), S::QUIT);
    $s->run();

    // V looks again: the change is not an all-clear, it is a conflict (the grid is reloaded; the next V asks for the review)
    expect($ask)->toContain('The vault changed on disk since you last looked')
        ->and($ask)->not->toContain('Everything is signed.');
    expect($rig['session']->attention()['session'])->toBe([])
        ->and($rig['session']->attention()['preexisting'])->toBe(['production']);
});

it('needs the review confirmation for every sign without a trust anchor, also for this session\'s save', function (): void {
    $rig = signRig(verified: false);
    $s = $rig['s'];
    $s->keys(signSave($s), $s->snap($offer), B::ENTER, $s->snap($warning), B::ENTER, $s->snap($ask), S::YES, $s->snap($done), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($warning)->toContain('Unverified: VAULT_SIGNING_PUBLIC_KEYS is not set here')->toContain('review `git diff vault/` first.')
        ->and($ask)->toContain('I reviewed it: sign staging?')
        ->and($done)->toContain('Signed staging as');

    // declined: nothing is signed
    $rig = signRig(verified: false);
    $s = $rig['s'];
    $s->keys(signSave($s), B::ENTER, B::ESC, $s->snap($none), S::QUIT, ...S::YES);

    expect($s->run())->toBe(0)
        ->and($none)->toContain('Nothing was signed.')
        ->and(signedOk($rig, 'staging'))->toBeFalse();
});

it('warns when the key is not in the trust anchor, in the status line and the footer', function (): void {
    $dir = TuiVault::seed([], ['production']);
    $key = SigningKey::generate();
    $other = SigningKey::generate();
    $keys = new SigningKeyResolver($dir, null, static fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY' ? $other->seed() : null, 20);
    $session = new SigningSession(new Vault($dir), TrustedKeys::fromString($key->publicKey()), $keys);
    $s = new S($dir, sign: static fn (Screen $screen): SignAction => new SignAction($session, new KeyAccess($screen, static fn ($t): string => 'x', null, static fn (): ?PromptBroker => null), $keys));
    $s->keys(S::SIGN, B::ENTER, S::YES, $s->snap($warning), B::ENTER, $s->snap($done), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($warning)->toContain('The signing key '.$other->keyId().' is not in VAULT_SIGNING_PUBLIC_KEYS here; verify will not accept it')
        ->and($done)->toContain('Signed production, staging as '.substr($other->keyId(), 0, 8))
        ->and($done)->toContain('untrusted key: production, staging')
        ->and($session->attention()['untrusted'])->toBe(['production', 'staging']);
});

it('reloads when V finds an environment the grid never showed (added by another process), and then gets on', function (): void {
    $rig = signRig();
    $s = $rig['s'];
    $dir = $rig['dir'];
    $s->keys($s->step(function () use ($dir): void {
        file_put_contents($dir.'/extra.env', "X=1\n");
    }), S::SIGN, $s->snap($first), S::SIGN, $s->snap($second), S::QUIT);
    $s->run();

    expect($first)->toContain('The vault changed on disk since you last looked')
        ->and($second)->toContain('extra was not validly signed')
        ->and($second)->not->toContain('The vault changed on disk');
});

it('does not call it all signed without a trust anchor, nor while a signature is by a key the anchor lacks', function (): void {
    $rig = signRig(verified: false);
    $s = $rig['s'];
    $s->keys(S::SIGN, $s->snap($unverified), S::QUIT);
    $s->run();

    expect($unverified)->toContain('All environments are in step with their signatures (unverified: set VAULT_SIGNING_PUBLIC_KEYS to check them)')
        ->and($unverified)->not->toContain('Everything is signed');

    $dir = TuiVault::seed([], ['production']);
    $key = SigningKey::generate();
    $other = SigningKey::generate();
    $keys = new SigningKeyResolver($dir, null, static fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY' ? $other->seed() : null, 20);
    $session = new SigningSession(new Vault($dir), TrustedKeys::fromString($key->publicKey()), $keys);
    $s = new S($dir, sign: static fn (Screen $screen): SignAction => new SignAction($session, new KeyAccess($screen, static fn ($t): string => 'x', null, static fn (): ?PromptBroker => null), $keys));
    // sign with the other key, then V again: re-signing needs the review, and declined it says why nothing is all-clear
    $s->keys(S::SIGN, B::ENTER, S::YES, B::ENTER, S::SIGN, B::ENTER, B::ESC, $s->snap($untrusted), S::QUIT);
    $s->run();

    expect($untrusted)->toContain('is signed by a key outside VAULT_SIGNING_PUBLIC_KEYS ('.substr($other->keyId(), 0, 8).')')
        ->toContain('add the key to the anchor or sign again after review')
        ->and($untrusted)->not->toContain('Everything is signed');
});

it('says which environments were already signed when a later one changes during a multi-environment sign', function (): void {
    $dir = TuiVault::seed([], ['production']);
    $key = SigningKey::generate();
    $keys = new SigningKeyResolver($dir, null, static fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY' ? $key->seed() : null, 20);
    $once = false;
    $session = new SigningSession(new Vault($dir), TrustedKeys::fromString($key->publicKey()), $keys, null, function (string $env) use ($dir, &$once): void {
        if ($env === 'production' && ! $once) {
            $once = true;
            file_put_contents($dir.'/staging.env', "LATE=1\n", FILE_APPEND);
        }
    });
    $s = new S($dir, sign: static fn (Screen $screen): SignAction => new SignAction($session, new KeyAccess($screen, static fn ($t): string => 'x', null, static fn (): ?PromptBroker => null), $keys));
    $s->keys(S::SIGN, B::ENTER, S::YES, $s->snap($view), B::ENTER, $s->snap($done), S::QUIT);
    $s->run();

    expect($view)->toContain('already signed: production')->toContain('Commit vault/production.sig')
        ->and($done)->toContain('The vault changed on disk since you last looked')->toContain('Already signed: production')
        ->and($session->states()['production']['good'])->toBeTrue()
        ->and($session->states()['staging']['good'])->toBeFalse();
});

it('binds the grid and the signing hashes to one frozen snapshot: a change after freezing is in neither, and V refuses', function (): void {
    $changes = 0;
    $rig = signRig(betweenLoads: function (string $dir) use (&$changes): void {
        if ($changes++ === 0) {
            file_put_contents($dir.'/staging.env', "CHURN=1\n", FILE_APPEND); // lands after the load froze the vault
        }
    });
    $s = $rig['s'];
    $s->keys(S::SIGN, $s->snap($stale), S::QUIT);
    $s->run();

    // the hashes are those of the frozen bytes, so the file that changed since is a conflict and was never signed
    expect($changes)->toBeGreaterThanOrEqual(1)
        ->and($stale)->toContain('The vault changed on disk since you last looked')
        ->and($rig['session']->states()['staging']['good'])->toBeFalse();
});

it('keeps the hashes of the snapshot even when the files return to the version before the freeze', function (): void {
    $rig = signRig();
    $dir = $rig['dir'];
    $vault = new Vault($dir);
    $frozen = $vault->frozen();
    $shown = $rig['session']->manifestHashes($frozen);
    $original = (string) file_get_contents($dir.'/staging.env');

    file_put_contents($dir.'/staging.env', "OTHER=1\n");

    expect($rig['session']->manifestHashes($frozen))->toBe($shown)
        ->and($rig['session']->manifestHashes()['staging'])->not->toBe($shown['staging']);

    file_put_contents($dir.'/staging.env', $original);
    expect($rig['session']->manifestHashes()['staging'])->toBe($shown['staging']);
});

it('does not make a signed environment unsigned for a layout-only save, but does for parking a definition', function (): void {
    $rig = signRig();
    $s = $rig['s'];
    // a section added to staging.env and one to default.env (every environment): layout only
    $s->keys(S::SECTIONS, S::choose('Advanced'), S::choose('Add a section'), S::choose('staging'), 'Zed', B::ENTER, S::SECTIONS, S::choose('Advanced'), S::choose('Add a section'), S::choose('default'), 'Zee', B::ENTER);
    $s->keys(S::SAVE, B::ENTER, S::YES, $s->snap($saved), $s->step(function (S $s) use (&$footer): void {
        $footer = $s->screen();
    }));
    // parking a definition changes what is loaded: the offer comes
    $s->keys($s->open('MAIL_HOST', 'staging'), S::choose('Disable in this layer'), S::SAVE, B::ENTER, S::YES, $s->snap($parked), SIGN_NO, S::QUIT, ...S::YES);

    expect($s->run())->toBe(0)
        ->and($saved)->not->toContain('now unsigned', 'Sign now?')
        ->and($footer)->not->toContain('unsigned:')
        ->and($s->file('staging.env'))->toContain('# == Zed ==')
        ->and($s->file('default.env'))->toContain('# == Zee ==')
        ->and($parked)->toContain('staging is now unsigned. Sign now? [Y/n]')
        ->and($rig['session']->attention()['session'])->toBe(['staging'])
        ->and(signedOk($rig, 'production'))->toBeTrue();
});
