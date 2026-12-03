<?php

declare(strict_types=1);

use KDuma\ConfigVault\Signing\ManifestSigner;
use KDuma\ConfigVault\Signing\SignaturePolicy;
use KDuma\ConfigVault\Signing\SignatureStatus;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-policy-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    file_put_contents($this->dir.'/dev.env', "A=1\n");
    $this->vault = new Vault($this->dir);
    $this->key = SigningKey::generate();
    $this->policy = fn (array $env): SignaturePolicy => new SignaturePolicy($this->vault, static fn (string $name): mixed => $env[$name] ?? null);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/{,.}[!.]*', GLOB_BRACE) ?: []);
    rmdir($this->dir);
});

it('reads nothing from the vault when off', function (): void {
    file_put_contents($this->dir.'/dev.env', "A=\"broken\n");
    file_put_contents($this->dir.'/dev.sig', 'garbage');

    expect(($this->policy)([])->check('dev'))->toBeNull()
        ->and(($this->policy)(['VAULT_SIGNATURE_MODE' => 'off', 'VAULT_SIGNING_PUBLIC_KEYS' => 'junk'])->check('dev'))->toBeNull();
});

it('rejects a non-string mode, even false or true', function (mixed $raw): void {
    expect(fn () => ($this->policy)(['VAULT_SIGNATURE_MODE' => $raw])->check('dev'))->toThrow(VaultException::class, 'VAULT_SIGNATURE_MODE');
})->with([true, false, 0, ['x']]);

it('warns and goes on for an unsigned vault', function (): void {
    $warnings = [];
    $policy = ($this->policy)(['VAULT_SIGNATURE_MODE' => 'Warn', 'VAULT_SIGNING_PUBLIC_KEYS' => $this->key->publicKey()]);

    $result = $policy->check('dev', function (string $message) use (&$warnings): void {
        $warnings[] = $message;
    });

    expect($result->status)->toBe(SignatureStatus::Missing)
        ->and($warnings)->toHaveCount(1)->and($warnings[0])->toContain('dev');
});

it('warns instead of throwing for an empty or invalid anchor, but not for an invalid mode', function (mixed $anchor): void {
    $warnings = [];
    $policy = ($this->policy)(['VAULT_SIGNATURE_MODE' => 'warn', 'VAULT_SIGNING_PUBLIC_KEYS' => $anchor]);

    $policy->check('dev', function (string $m) use (&$warnings): void {
        $warnings[] = $m;
    });

    expect($warnings)->toHaveCount(1);
})->with([null, '', 'junk', true]);

it('stays quiet in warn mode when the signature is valid', function (): void {
    (new ManifestSigner($this->vault))->sign('dev', $this->key);
    $policy = ($this->policy)(['VAULT_SIGNATURE_MODE' => 'warn', 'VAULT_SIGNING_PUBLIC_KEYS' => $this->key->publicKey()]);

    $result = $policy->check('dev', fn () => throw new RuntimeException('no warning expected'));

    expect($result->valid())->toBeTrue();
});

it('enforces: a valid signature passes, anything else throws', function (): void {
    $policy = ($this->policy)(['VAULT_SIGNATURE_MODE' => 'enforce', 'VAULT_SIGNING_PUBLIC_KEYS' => $this->key->publicKey()]);

    expect(fn () => $policy->check('dev'))->toThrow(VaultException::class, 'config-vault sign dev');

    (new ManifestSigner($this->vault))->sign('dev', $this->key);

    expect($policy->check('dev')->valid())->toBeTrue();

    file_put_contents($this->dir.'/dev.env', "A=2\n");

    expect(fn () => $policy->check('dev'))->toThrow(VaultException::class, 'signature check failed');
});

it('enforces fail-closed with an empty or invalid anchor', function (mixed $anchor): void {
    (new ManifestSigner($this->vault))->sign('dev', $this->key);
    $policy = ($this->policy)(['VAULT_SIGNATURE_MODE' => 'enforce', 'VAULT_SIGNING_PUBLIC_KEYS' => $anchor]);

    expect(fn () => $policy->check('dev'))->toThrow(VaultException::class, 'no trusted signing keys');
})->with([null, '', ' , ', 'junk', true]);

it('verifies regardless of the mode, with an optional override', function (): void {
    (new ManifestSigner($this->vault))->sign('dev', $this->key);
    $noMode = ($this->policy)(['VAULT_SIGNING_PUBLIC_KEYS' => $this->key->publicKey()]);
    $noAnchor = ($this->policy)([]);

    expect($noMode->verify('dev')->valid())->toBeTrue()
        ->and($noAnchor->verify('dev', TrustedKeys::fromString($this->key->publicKey()))->valid())->toBeTrue()
        ->and($noMode->verify('dev', TrustedKeys::fromString(SigningKey::generate()->publicKey()))->status)->toBe(SignatureStatus::Untrusted)
        ->and(fn () => $noAnchor->verify('dev'))->toThrow(VaultException::class, 'no trusted signing keys')
        ->and(fn () => $noAnchor->verify('dev', TrustedKeys::fromString(null)))->toThrow(VaultException::class, 'no trusted signing keys');
});
