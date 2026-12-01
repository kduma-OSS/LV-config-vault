<?php

declare(strict_types=1);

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

it('reports verified states and sessionStale after a change', function (): void {
    $s = ($this->session)();
    $s->open();
    expect($s->verified())->toBeTrue()
        ->and($s->states()['dev']['status'])->toBe('missing')
        ->and($s->attention())->toBe(['session' => [], 'preexisting' => ['dev', 'prod']]);

    $s->sign(['dev', 'prod'], ($this->hashes)($s));
    expect($s->states()['dev'])->toMatchArray(['status' => 'valid', 'good' => true, 'sessionStale' => false, 'signedBy' => $this->key->keyId()])
        ->and($s->attention())->toBe(['session' => [], 'preexisting' => []]);

    file_put_contents($this->dir.'/dev.env', "A=changed\n");
    expect($s->states()['dev'])->toMatchArray(['status' => 'stale', 'good' => false, 'sessionStale' => true])
        ->and($s->states()['prod']['sessionStale'])->toBeFalse()
        ->and($s->attention())->toBe(['session' => ['dev'], 'preexisting' => []]);
});

it('splits session-stale from pre-existing unsigned environments', function (): void {
    $setup = ($this->session)();
    $setup->sign(['dev'], ($this->hashes)($setup));

    $s = ($this->session)();
    $s->open();
    file_put_contents($this->dir.'/dev.env', "A=changed\n");

    expect($s->attention())->toBe(['session' => ['dev'], 'preexisting' => ['prod']]);
});

it('is unverified without an anchor and never says signed', function (): void {
    $s = ($this->session)(false);
    $s->open();
    expect($s->verified())->toBeFalse()
        ->and($s->states()['dev'])->toMatchArray(['status' => 'missing', 'good' => false]);

    $s->sign(['dev'], ($this->hashes)($s));
    $state = $s->states()['dev'];
    expect($state['status'])->toBe('in_step')
        ->and($state['good'])->toBeTrue()
        ->and($state['message'])->toBe('in step (unverified)')
        ->and($state['message'])->not->toContain('signed');

    file_put_contents($this->dir.'/dev.env', "A=changed\n");
    expect($s->states()['dev'])->toMatchArray(['status' => 'out_of_step', 'sessionStale' => true]);

    file_put_contents($this->dir.'/dev.sig', '{not json');
    expect($s->states()['dev']['status'])->toBe('unreadable');
});

it('signs with matching hashes and reports the result', function (): void {
    $s = ($this->session)();
    $s->open();
    $result = $s->sign(['dev', 'prod'], ($this->hashes)($s));

    expect($result['kid'])->toBe($this->key->keyId())
        ->and($result['signed'])->toHaveCount(2)
        ->and($result['signed'][0])->toMatchArray(['env' => 'dev', 'changed' => true])
        ->and($s->commitHint(['dev', 'prod']))->toBe('Commit vault/dev.sig, vault/prod.sig');
});

it('throws on a hash mismatch and writes nothing', function (): void {
    $s = ($this->session)();
    $s->open();
    $hashes = ($this->hashes)($s);
    $hashes['prod'] = str_repeat('0', 64);

    expect(fn () => $s->sign(['dev', 'prod'], $hashes))->toThrow(VaultException::class, 'changed since it was reviewed')
        ->and(is_file($this->dir.'/prod.sig'))->toBeFalse();
    // the lock was released
    $hashes['prod'] = ($this->hashes)($s)['prod'];
    expect($s->sign(['prod'], $hashes)['signed'])->toHaveCount(1);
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

    expect(fn () => $s->sign(['dev'], $hashes))->toThrow(VaultException::class, 'refusing to sign')
        ->and(is_file($this->dir.'/dev.sig'))->toBeFalse()
        ->and($s->sign(['dev'], $hashes, force: true)['signed'])->toHaveCount(1)
        ->and(is_file($this->dir.'/dev.sig'))->toBeTrue();
});

it('forgets the key after signing, also after a failure', function (): void {
    $keys = ($this->resolver)($this->key);
    $s = ($this->session)(true, $keys);
    $s->sign(['dev'], ($this->hashes)($s));
    expect($keys->isResolved())->toBeFalse();

    expect(fn () => $s->sign(['prod'], ['prod' => 'bad']))->toThrow(VaultException::class)
        ->and($keys->isResolved())->toBeFalse();
});

it('explains why it cannot sign without a key source', function (): void {
    foreach ([null, ($this->resolver)(null)] as $keys) {
        $s = new SigningSession($this->vault, null, $keys);
        expect($s->canSign())->toBeFalse()
            ->and($s->cannotSignReason())->toContain('config-vault keys signing.key')
            ->and(fn () => $s->sign(['dev'], ['dev' => ($this->hashes)($s)['dev']]))->toThrow(VaultException::class, 'Signing is not set up');
    }

    $ok = ($this->session)();
    expect($ok->canSign())->toBeTrue()->and($ok->cannotSignReason())->toBeNull();
});

it('treats an environment added during the session as not good and not session-stale', function (): void {
    $s = ($this->session)();
    $s->open();
    $s->sign(['dev', 'prod'], ($this->hashes)($s));
    file_put_contents($this->dir.'/qa.env', "A=9\n");

    expect($s->states()['qa'])->toMatchArray(['good' => false, 'sessionStale' => false])
        ->and($s->attention())->toBe(['session' => [], 'preexisting' => ['qa']]);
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
