<?php

declare(strict_types=1);

use Support\Vault\KeyPair;
use Support\Vault\KeyResolver;
use Support\Vault\Vault;
use Support\Vault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-test-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

it('merges layers in order with attribution', function (): void {
    file_put_contents($this->dir.'/default.env', "A=default\nB=default\n");
    file_put_contents($this->dir.'/production.env', "# c\nB=prod\nC=prod\n");
    file_put_contents($this->dir.'/production.app.env', "C=app\nD=app\n");
    file_put_contents($this->dir.'/production.web.env', "E=web\n");

    $vault = new Vault($this->dir);
    $entries = $vault->entries('production', 'app');

    expect(array_keys($entries))->toBe(['A', 'B', 'C', 'D'])
        ->and($entries['A']->layer)->toBe('default.env')
        ->and($entries['B']->rawValue)->toBe('prod')
        ->and($entries['B']->layer)->toBe('production.env')
        ->and($entries['C']->layer)->toBe('production.app.env')
        ->and($vault->layerPaths('production', null))->toHaveCount(2)
        ->and($vault->layerPaths('staging', null))->toHaveCount(1)
        ->and($vault->layerPath('production', 'web'))->toBe($this->dir.'/production.web.env')
        ->and($vault->layerPath('production', null))->toBe($this->dir.'/production.env');
});

it('detects encrypted values', function (): void {
    file_put_contents($this->dir.'/local.env', "A=vault:v1:AAAA\nB=plain\n");
    $entries = (new Vault($this->dir))->entries('local', null);

    expect($entries['A']->encrypted)->toBeTrue()
        ->and($entries['B']->encrypted)->toBeFalse()
        ->and(Vault::isEncrypted('vault:v1:x'))->toBeTrue();
});

it('encrypts with the public key of the env', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/local.public.key', $pair->publicKey()."\n");
    $vault = new Vault($this->dir);

    expect($pair->open('local', 'A', $vault->encrypt('local', 'A', 'x')))->toBe('x');

    $vault->encrypt('staging', 'A', 'x');
})->throws(VaultException::class);

it('reports invalid files by name only', function (): void {
    file_put_contents($this->dir.'/local.env', "SECRETVALUE=1\n=x\n");

    try {
        (new Vault($this->dir))->entries('local', null);
        $this->fail('expected exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('local.env');
    }
});

it('rejects path traversal in env names', function (): void {
    (new Vault($this->dir))->layerPath('../x', null);
})->throws(VaultException::class);

it('rejects names with a trailing newline', function (): void {
    expect(Vault::isValidName("production\n"))->toBeFalse()
        ->and(Vault::isValidName('production'))->toBeTrue();

    (new Vault($this->dir))->layerPath("production\n", null);
})->throws(VaultException::class);

it('decrypts every entry through one routine and needs the key only for encrypted ones', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/local.env', 'A=plain'."\nB=".KeyPair::seal('local', 'B', 'secret', $pair->publicKey())."\n");
    $vault = new Vault($this->dir);
    $keys = new KeyResolver($this->dir, fn (string $k): ?string => $k === 'VAULT_DECRYPTION_KEY' ? $pair->secretKey() : null);
    $none = new KeyResolver($this->dir, fn (): ?string => null);
    $entries = $vault->entries('local', null);

    expect($vault->decrypt('local', $entries, $keys))->toBe(['A' => 'plain', 'B' => 'secret'])
        ->and($vault->decrypt('local', ['A' => $entries['A']], $none))->toBe(['A' => 'plain'])
        ->and(fn () => $vault->decrypt('local', $entries, $none))->toThrow(VaultException::class, 'no decryption key');
});

it('tells when only the generic key was ignored for not matching', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/local.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/local.env', 'B='.KeyPair::seal('local', 'B', 'x', $pair->publicKey())."\n");
    $vault = new Vault($this->dir);
    $keys = new KeyResolver($this->dir, fn (string $k): ?string => $k === 'VAULT_DECRYPTION_KEY' ? KeyPair::generate()->secretKey() : null);

    expect(fn () => $vault->decrypt('local', $vault->entries('local', null), $keys))
        ->toThrow(VaultException::class, 'VAULT_DECRYPTION_KEY is set but does not match vault/local.public.key');
});

it('knows an environment by its base layer or its public key', function (): void {
    $vault = new Vault($this->dir);

    expect($vault->isKnownEnvironment('local'))->toBeFalse();

    file_put_contents($this->dir.'/local.public.key', "x\n");
    file_put_contents($this->dir.'/stage.env', "A=1\n");

    expect($vault->isKnownEnvironment('local'))->toBeTrue()
        ->and($vault->isKnownEnvironment('stage'))->toBeTrue();
});

it('checks the vault without any private key', function (): void {
    $pair = KeyPair::generate();
    $stale = KeyPair::generate();
    $vault = new Vault($this->dir);
    expect((new Vault($this->dir.'/missing'))->check())->toBe([]);

    file_put_contents($this->dir.'/local.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/local.env', 'OK='.KeyPair::seal('local', 'OK', 'x', $pair->publicKey())."\n");
    file_put_contents($this->dir.'/default.env', "A=1\n");
    expect($vault->check())->toBe([]);

    file_put_contents($this->dir.'/local.web.env', 'OLD='.KeyPair::seal('local', 'OLD', 'x', $stale->publicKey())."\nBAD=vault:v1:AAAA\n");
    file_put_contents($this->dir.'/staging.env', 'S='.KeyPair::seal('staging', 'S', 'x', $pair->publicKey())."\n");
    file_put_contents($this->dir.'/a.b.c.env', "A=1\n");
    file_put_contents($this->dir.'/broken.env', "=x\n");

    $problems = implode("\n", $vault->check());

    expect($problems)->toContain('OLD in local.web.env was encrypted with a different key')
        ->toContain('BAD in local.web.env is not in the vault:v1')
        ->toContain('public key for environment "staging" not found')
        ->toContain('a.b.c.env is not a valid layer file name')
        ->toContain('broken.env')
        ->not->toContain('OK in');

    expect(implode("\n", $vault->check('local')))->toContain('OLD in local.web.env')->not->toContain('staging')
        ->and(fn () => $vault->check('../x'))->toThrow(VaultException::class);

    file_put_contents($this->dir.'/default.env', 'A='.KeyPair::seal('local', 'A', 'x', $pair->publicKey())."\n");
    expect(implode("\n", $vault->check('local')))->toContain('plain values only');
});
