<?php

declare(strict_types=1);

use App\Editor\ChangeSet;
use App\Editor\SavePlan;
use App\Editor\SaveWatch;
use App\Editor\SignConflict;
use App\Editor\SigningSession;
use App\Keys\SigningKeyResolver;
use KDuma\ConfigVault\Signing\SignaturePolicy;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-signsess-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    file_put_contents($this->dir.'/default.env', "A=1\n");
    file_put_contents($this->dir.'/dev.env', "A=2\n");
    file_put_contents($this->dir.'/prod.env', "A=3\n");
    $this->vault = new Vault($this->dir);
    $this->vault->ensureGitignore();
    $this->key = SigningKey::generate();
    $this->trusted = TrustedKeys::fromString($this->key->publicKey());
    $this->resolver = fn (?SigningKey $key = null): SigningKeyResolver => new SigningKeyResolver(
        $this->dir,
        null,
        fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY' && $key !== null ? $key->seed() : null,
    );
    $this->session = fn (bool $verified = true, ?SigningKeyResolver $keys = null): SigningSession => new SigningSession(
        $this->vault,
        $verified ? $this->trusted : null,
        $keys ?? ($this->resolver)($this->key),
    );
    $this->hashes = function (SigningSession $s): array {
        return array_map(static fn (array $state): ?string => $state['sha256'], $s->states());
    };
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/{*,.[!.]*}', GLOB_BRACE) ?: []);
    rmdir($this->dir);
});

it('reports verified states; an external change is preexisting, a save of the editor is session', function (): void {
    $s = ($this->session)();
    expect($s->verified())->toBeTrue()
        ->and($s->states()['dev']['status'])->toBe('missing')
        ->and($s->attention())->toBe(['session' => [], 'preexisting' => ['dev', 'prod'], 'untrusted' => []]);

    $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);
    expect($s->states()['dev'])->toMatchArray(['status' => 'valid', 'good' => true, 'sessionStale' => false, 'signedBy' => $this->key->keyId()])
        ->and($s->attention())->toBe(['session' => [], 'preexisting' => [], 'untrusted' => []]);

    // an external change (a git pull) while the editor is open is not "this session"
    file_put_contents($this->dir.'/dev.env', "A=pulled\n");
    expect($s->states()['dev'])->toMatchArray(['status' => 'stale', 'good' => false, 'sessionStale' => false])
        ->and($s->attention())->toBe(['session' => [], 'preexisting' => ['dev'], 'untrusted' => []])
        ->and($s->reviewRequired(['dev', 'prod']))->toBe(['dev']);

    // the save of the editor is
    $s->trackSave(static function (): void {
        file_put_contents(test()->dir.'/prod.env', "A=saved\n");
    });
    expect($s->states()['prod'])->toMatchArray(['status' => 'stale', 'good' => false, 'sessionStale' => true])
        ->and($s->attention())->toBe(['session' => ['prod'], 'preexisting' => ['dev'], 'untrusted' => []])
        ->and($s->reviewRequired(['dev', 'prod']))->toBe(['dev']);

    // signing takes the environment out of the session set
    $s->sign(['prod'], ($this->hashes)($s));
    expect($s->attention())->toBe(['session' => [], 'preexisting' => ['dev'], 'untrusted' => []]);
});

it('does not turn an environment that was already not good into a session one by saving to it', function (): void {
    $s = ($this->session)();
    $s->trackSave(static fn () => file_put_contents(test()->dir.'/dev.env', "A=saved\n"));

    expect($s->attention())->toBe(['session' => [], 'preexisting' => ['dev', 'prod'], 'untrusted' => []]);
});

it('counts an environment that a save created as session', function (): void {
    $s = ($this->session)();
    $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);
    $s->trackSave(static fn () => file_put_contents(test()->dir.'/qa.env', "A=new\n"));

    expect($s->attention())->toBe(['session' => ['qa'], 'preexisting' => [], 'untrusted' => []]);
});

it('records nothing for a save that throws', function (): void {
    $s = ($this->session)();
    $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);

    expect(fn () => $s->trackSave(static function (): void {
        file_put_contents(test()->dir.'/dev.env', "A=half\n");

        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class);
    expect($s->attention())->toBe(['session' => [], 'preexisting' => ['dev'], 'untrusted' => []])
        ->and($s->reviewRequired(['dev']))->toBe(['dev']);
});

it('stops calling an environment session when it changes again after the save, and refuses to sign it unreviewed', function (): void {
    $s = ($this->session)();
    $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);
    $s->trackSave(static fn () => file_put_contents(test()->dir.'/dev.env', "A=saved\n"));
    expect($s->attention()['session'])->toBe(['dev'])
        ->and($s->reviewRequired(['dev']))->toBe([]);

    // a git pull changes it again
    file_put_contents($this->dir.'/dev.env', "A=pulled\n");

    expect($s->attention())->toBe(['session' => [], 'preexisting' => ['dev'], 'untrusted' => []])
        ->and($s->reviewRequired(['dev']))->toBe(['dev'])
        ->and(fn () => $s->sign(['dev'], ($this->hashes)($s)))->toThrow(VaultException::class, 'review `git diff vault/`')
        ->and(glob($this->dir.'/*.sig'))->toHaveCount(2);

    // back to the saved content (the hash matches again) it is the editor's once more
    file_put_contents($this->dir.'/dev.env', "A=saved\n");
    expect($s->attention()['session'])->toBe(['dev']);
});

it('splits session from pre-existing unsigned environments', function (): void {
    $setup = ($this->session)();
    $setup->sign(['dev'], ($this->hashes)($setup), confirmReview: true);

    $s = ($this->session)();
    $s->trackSave(static fn () => file_put_contents(test()->dir.'/dev.env', "A=changed\n"));

    expect($s->attention())->toBe(['session' => ['dev'], 'preexisting' => ['prod'], 'untrusted' => []]);
});

it('is unverified without an anchor: never says signed, and every sign needs the confirmation', function (): void {
    $s = ($this->session)(false);
    expect($s->verified())->toBeFalse()
        ->and($s->states()['dev'])->toMatchArray(['status' => 'missing', 'good' => false])
        ->and($s->reviewRequired(['dev']))->toBe(['dev'])
        ->and(fn () => $s->sign(['dev'], ($this->hashes)($s)))->toThrow(VaultException::class, 'VAULT_SIGNING_PUBLIC_KEYS is not set here')
        ->and(is_file($this->dir.'/dev.sig'))->toBeFalse();

    $s->sign(['dev'], ($this->hashes)($s), confirmReview: true);
    $state = $s->states()['dev'];
    expect($state['status'])->toBe('in_step')
        ->and($state['good'])->toBeTrue()
        ->and($state['message'])->toBe('in step (unverified)')
        ->and($state['message'])->not->toContain('signed');

    // even an environment this editor saved needs the confirmation: the hint in the .sig is forgeable
    $s->trackSave(static fn () => file_put_contents(test()->dir.'/dev.env', "A=changed\n"));
    expect($s->states()['dev'])->toMatchArray(['status' => 'out_of_step', 'sessionStale' => true])
        ->and($s->attention()['session'])->toBe(['dev'])
        ->and(fn () => $s->sign(['dev'], ($this->hashes)($s)))->toThrow(VaultException::class, 'unverified');

    file_put_contents($this->dir.'/dev.sig', '{not json');
    expect($s->states()['dev']['status'])->toBe('unreadable');
});

it('warns when the key is not in the anchor, and does not keep offering what it signed', function (): void {
    $other = SigningKey::generate();
    $s = new SigningSession($this->vault, $this->trusted, ($this->resolver)($other));
    $s->trackSave(static fn () => file_put_contents(test()->dir.'/dev.env', "A=changed\n"));
    $result = $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);

    expect($result['warning'])->toBe('The signing key '.$other->keyId().' is not in VAULT_SIGNING_PUBLIC_KEYS here; verify will not accept it. Add its public key (`config-vault keys signing.key --public`).')
        ->and($s->states()['dev']['good'])->toBeFalse()
        ->and($s->attention())->toBe(['session' => [], 'preexisting' => [], 'untrusted' => ['dev', 'prod']])
        ->and($s->warnings())->toHaveCount(2)->and($s->warnings()[0])->toContain('dev: The signing key '.$other->keyId());

    // a later save of that environment makes it a session one again
    $s->trackSave(static fn () => file_put_contents(test()->dir.'/dev.env', "A=again\n"));
    expect($s->attention())->toBe(['session' => ['dev'], 'preexisting' => [], 'untrusted' => ['prod']]);

    // a key in the anchor gives no warning
    $ok = ($this->session)();
    expect($ok->sign(['dev'], ($this->hashes)($ok), confirmReview: true)['warning'])->toBeNull();
});

it('throws the typed conflict when the vault changed since the review', function (): void {
    $s = ($this->session)();
    $hashes = ($this->hashes)($s);
    file_put_contents($this->dir.'/dev.env', "A=elsewhere\n");

    expect(fn () => $s->sign(['dev', 'prod'], $hashes, confirmReview: true))->toThrow(SignConflict::class, '"dev" changed since it was reviewed')
        ->and(glob($this->dir.'/*.sig'))->toBe([]);
});

it('signs with matching hashes and reports the result', function (): void {
    $s = ($this->session)();
    $result = $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);

    expect($result['kid'])->toBe($this->key->keyId())
        ->and($result['signed'])->toHaveCount(2)
        ->and($result['signed'][0])->toMatchArray(['env' => 'dev', 'changed' => true])
        ->and($s->commitHint(['dev', 'prod']))->toBe('Commit vault/dev.sig, vault/prod.sig');
});

it('throws on a hash mismatch and writes nothing', function (): void {
    $s = ($this->session)();
    $hashes = ($this->hashes)($s);
    $hashes['prod'] = str_repeat('0', 64);

    expect(fn () => $s->sign(['dev', 'prod'], $hashes, confirmReview: true))->toThrow(SignConflict::class, 'changed since it was reviewed')
        ->and(is_file($this->dir.'/prod.sig'))->toBeFalse();
    // the lock was released
    $hashes['prod'] = ($this->hashes)($s)['prod'];
    expect($s->sign(['prod'], $hashes, confirmReview: true)['signed'])->toHaveCount(1);
});

it('requires an expected hash and a known environment', function (): void {
    $s = ($this->session)();
    expect(fn () => $s->sign(['dev'], []))->toThrow(VaultException::class, 'no reviewed manifest hash')
        ->and(fn () => $s->sign(['nope'], ['nope' => 'x']))->toThrow(VaultException::class, 'unknown environment');
});

it('refuses when check reports problems unless forced', function (): void {
    unlink($this->dir.'/.gitignore');
    $s = ($this->session)();
    $hashes = ($this->hashes)($s);

    expect(fn () => $s->sign(['dev'], $hashes, confirmReview: true))->toThrow(VaultException::class, 'refusing to sign')
        ->and(is_file($this->dir.'/dev.sig'))->toBeFalse()
        ->and($s->sign(['dev'], $hashes, force: true, confirmReview: true)['signed'])->toHaveCount(1)
        ->and(is_file($this->dir.'/dev.sig'))->toBeTrue();
});

it('forgets the key after signing, also after a failure', function (): void {
    $keys = ($this->resolver)($this->key);
    $s = ($this->session)(true, $keys);
    $s->sign(['dev'], ($this->hashes)($s), confirmReview: true);
    expect($keys->isResolved())->toBeFalse();

    expect(fn () => $s->sign(['prod'], ['prod' => 'bad'], confirmReview: true))->toThrow(SignConflict::class)
        ->and($keys->isResolved())->toBeFalse();
});

it('explains why it cannot sign without a key source', function (): void {
    foreach ([null, ($this->resolver)(null)] as $keys) {
        $s = new SigningSession($this->vault, null, $keys);
        expect($s->canSign())->toBeFalse()
            ->and($s->cannotSignReason())->toContain('config-vault keys signing.key')
            ->and(fn () => $s->sign(['dev'], ['dev' => ($this->hashes)($s)['dev']], confirmReview: true))->toThrow(VaultException::class, 'Signing is not set up');
    }

    $ok = ($this->session)();
    expect($ok->canSign())->toBeTrue()->and($ok->cannotSignReason())->toBeNull();
});

it('treats an environment added during the session as not good and not session-stale', function (): void {
    $s = ($this->session)();
    $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);
    file_put_contents($this->dir.'/qa.env', "A=9\n");

    expect($s->states()['qa'])->toMatchArray(['good' => false, 'sessionStale' => false])
        ->and($s->attention())->toBe(['session' => [], 'preexisting' => ['qa'], 'untrusted' => []]);
});

it('is not in use for a vault without any signing', function (): void {
    $s = ($this->session)(false, ($this->resolver)(null));

    expect($s->inUse())->toBeFalse()
        ->and($s->cannotSignReason())->toContain('Signing is not set up');
});

it('is in use with a .sig, a key file, an anchor, a key source or a warn/enforce mode', function (): void {
    $none = fn (): SigningSession => ($this->session)(false, ($this->resolver)(null));

    expect(($this->session)(true, ($this->resolver)(null))->inUse())->toBeTrue()
        ->and(($this->session)(false)->inUse())->toBeTrue();

    file_put_contents($this->dir.'/dev.sig', '{}');
    expect($none()->inUse())->toBeTrue();
    unlink($this->dir.'/dev.sig');

    foreach (['signing.key', 'signing.key.age'] as $file) {
        file_put_contents($this->dir.'/'.$file, 'x');
        expect($none()->inUse())->toBeTrue();
        unlink($this->dir.'/'.$file);
    }

    foreach (['warn' => true, 'enforce' => true, 'off' => false, '' => false, 'bogus' => true] as $mode => $expected) {
        $policy = new SignaturePolicy($this->vault, static fn (string $name): ?string => $name === 'VAULT_SIGNATURE_MODE' ? $mode : null);
        $s = new SigningSession($this->vault, null, ($this->resolver)(null), $policy);
        expect($s->inUse())->toBe($expected);
    }
});

/** A real SavePlan save of one value through the session, so the watch is told the files under the lock. */
function sessionSave(object $t, SigningSession $s, string $column, string $value, ?Closure $beforeWrite = null): void
{
    $file = $column.'.env';
    $etags = [$file => hash('sha256', (string) file_get_contents($t->dir.'/'.$file))];
    $changes = ChangeSet::parse([['op' => 'set', 'column' => $column, 'name' => 'A', 'value' => $value]], $t->vault);
    $s->trackSave(static fn (SaveWatch $watch) => (new SavePlan($t->vault, beforeWrite: $beforeWrite))->save($etags, $changes, $watch));
}

it('does not take another process\'s save to another environment for its own', function (): void {
    $s = ($this->session)();
    $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);

    // a second editor saves prod right while this one saves dev (after the etag check, under the lock of this one)
    sessionSave($this, $s, 'dev', 'mine', static fn () => file_put_contents(test()->dir.'/prod.env', "A=theirs\n"));

    expect($s->attention())->toBe(['session' => ['dev'], 'preexisting' => ['prod'], 'untrusted' => []])
        ->and($s->reviewRequired(['dev', 'prod']))->toBe(['prod']);
});

it('attributes a save of default.env to every environment', function (): void {
    $s = ($this->session)();
    $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);
    $etags = ['default.env' => hash('sha256', (string) file_get_contents($this->dir.'/default.env'))];
    $changes = ChangeSet::parse([['op' => 'set', 'column' => 'default', 'name' => 'A', 'value' => '9']], $this->vault);
    $s->trackSave(fn (SaveWatch $watch) => (new SavePlan($this->vault))->save($etags, $changes, $watch));

    expect($s->attention())->toBe(['session' => ['dev', 'prod'], 'preexisting' => [], 'untrusted' => []]);
});

it('keeps an environment a session one across a second save without signing in between', function (): void {
    $s = ($this->session)();
    $s->sign(['dev', 'prod'], ($this->hashes)($s), confirmReview: true);

    sessionSave($this, $s, 'dev', 'one');
    sessionSave($this, $s, 'dev', 'two');

    expect($s->attention())->toBe(['session' => ['dev'], 'preexisting' => [], 'untrusted' => []])
        ->and($s->reviewRequired(['dev']))->toBe([])
        ->and($s->sign(['dev'], ($this->hashes)($s))['signed'])->toHaveCount(1);

    // a change behind the editor's back between two saves still makes it a pre-existing one
    sessionSave($this, $s, 'prod', 'one');
    file_put_contents($this->dir.'/prod.env', "A=pulled\n");
    sessionSave($this, $s, 'prod', 'two');

    expect($s->attention()['preexisting'])->toBe(['prod']);
});

it('keeps numeric environment names strings', function (): void {
    file_put_contents($this->dir.'/42.env', "A=1\n");
    file_put_contents($this->dir.'/0.env', "A=1\n");
    $s = ($this->session)();

    expect($s->attention()['preexisting'])->toBe(['0', '42', 'dev', 'prod'])
        ->and($s->warnings())->toBe([])
        ->and($s->reviewRequired(['42', '0']))->toBe(['42', '0']);

    $s->sign(['42', '0'], ($this->hashes)($s), confirmReview: true);
    sessionSave($this, $s, '42', 'saved');

    expect($s->attention())->toBe(['session' => ['42'], 'preexisting' => ['dev', 'prod'], 'untrusted' => []])
        ->and(array_keys($s->manifestHashes()))->toContain(42);

    // signed with a key that the anchor lacks: the untrusted bucket and the warnings
    $other = ($this->session)(true, ($this->resolver)(SigningKey::generate()));
    $other->sign(['0'], ($this->hashes)($other), confirmReview: true);
    file_put_contents($this->dir.'/0.env', "A=changed\n");
    expect($other->attention()['preexisting'])->toContain('0');
});
