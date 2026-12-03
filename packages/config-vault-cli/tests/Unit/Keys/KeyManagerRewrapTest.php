<?php

declare(strict_types=1);

use App\Keys\KeyManager;
use App\Keys\KeyTarget;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-rewrap-'.bin2hex(random_bytes(4));
    $this->bin = $this->dir.'-bin';
    mkdir($this->dir);
    mkdir($this->bin);
    $this->path = (string) getenv('PATH');
    $this->pair = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $this->pair->publicKey()."\n");
    file_put_contents($this->dir.'/staging.env', 'A=plain'."\n");
    $this->fakeAge = function (): void {
        // records its arguments and stdin, prints "armored" output
        file_put_contents($this->bin.'/age', "#!/bin/sh\nprintf '%s ' \"\$@\" > ".$this->bin."/args\ncat > ".$this->bin."/stdin\necho '-----BEGIN AGE ENCRYPTED FILE-----'\n");
        chmod($this->bin.'/age', 0755);
        putenv('PATH='.$this->bin.':'.$this->path);
    };
    $this->manager = fn (?KeyResolver $keys = null) => new KeyManager(new Vault($this->dir), $keys ?? new KeyResolver($this->dir, fn (): ?string => null));
    $this->keys = fn (array $env) => new KeyResolver($this->dir, fn (string $k): ?string => $env[$k] ?? null);
});

afterEach(function (): void {
    putenv('PATH='.$this->path);
    array_map(unlink(...), glob($this->dir.'/{*,.[!.]*}', GLOB_BRACE) ?: []);
    rmdir($this->dir);
    array_map(unlink(...), glob($this->bin.'/*') ?: []);
    rmdir($this->bin);
});

it('wraps the current private key for all recipients and touches nothing else', function (): void {
    ($this->fakeAge)();
    $before = [file_get_contents($this->dir.'/staging.public.key'), file_get_contents($this->dir.'/staging.env')];
    $keys = ($this->keys)(['VAULT_DECRYPTION_KEY_STAGING' => $this->pair->secretKey()]);

    $path = ($this->manager)()->rewrap('staging', ['age1abc', 'age1yubikey1xyz'], $keys)->path;

    expect($path)->toBe($this->dir.'/staging.decrypt.key.age')
        ->and(file_get_contents($path))->toContain('BEGIN AGE ENCRYPTED FILE')
        ->and(fileperms($path) & 0777)->toBe(0644)
        ->and(trim(file_get_contents($this->bin.'/args')))->toBe('-e -a -r age1abc -r age1yubikey1xyz')
        ->and(trim(file_get_contents($this->bin.'/stdin')))->toBe($this->pair->secretKey())
        ->and([file_get_contents($this->dir.'/staging.public.key'), file_get_contents($this->dir.'/staging.env')])->toBe($before)
        ->and(is_file($this->dir.'/staging.decrypt.key'))->toBeFalse();
});

it('keeps a plain decrypt.key in place', function (): void {
    ($this->fakeAge)();
    file_put_contents($this->dir.'/staging.decrypt.key', $this->pair->secretKey()."\n");

    ($this->manager)()->rewrap('staging', ['age1abc'], new KeyResolver($this->dir));

    expect(file_get_contents($this->dir.'/staging.decrypt.key'))->toBe($this->pair->secretKey()."\n");
});

it('runs the key command of the resolver', function (): void {
    ($this->fakeAge)();
    $keys = ($this->keys)(['VAULT_DECRYPTION_KEY_COMMAND_STAGING' => 'printf %s '.escapeshellarg($this->pair->secretKey())]);

    ($this->manager)()->rewrap('staging', ['age1abc'], $keys);

    expect(trim(file_get_contents($this->bin.'/stdin')))->toBe($this->pair->secretKey());
});

it('refuses without a public key', function (): void {
    ($this->fakeAge)();
    unlink($this->dir.'/staging.public.key');

    expect(fn () => ($this->manager)()->rewrap('staging', ['age1abc'], ($this->keys)([])))->toThrow(VaultException::class, 'nothing to re-wrap');
    expect(is_file($this->dir.'/staging.decrypt.key.age'))->toBeFalse();
});

it('refuses empty, invalid or missing recipients and writes nothing', function (array $recipients, string $message): void {
    ($this->fakeAge)();
    $keys = ($this->keys)(['VAULT_DECRYPTION_KEY_STAGING' => $this->pair->secretKey()]);

    expect(fn () => ($this->manager)()->rewrap('staging', $recipients, $keys))->toThrow(VaultException::class, $message);
    expect(is_file($this->dir.'/staging.decrypt.key.age'))->toBeFalse()->and(is_file($this->bin.'/stdin'))->toBeFalse();
})->with([
    'none' => [[], 'at least one'],
    'empty' => [['age1abc', ' '], 'is empty'],
    'invalid' => [['nonsense'], 'Invalid age recipient'],
]);

it('refuses when age is not installed', function (): void {
    putenv('PATH='.$this->dir);

    expect(fn () => ($this->manager)()->rewrap('staging', ['age1abc'], ($this->keys)([])))->toThrow(VaultException::class, '"age" binary');
});

it('fails when no private key is available', function (): void {
    ($this->fakeAge)();

    expect(fn () => ($this->manager)()->rewrap('staging', ['age1abc'], ($this->keys)([])))->toThrow(VaultException::class, 're-wrapping needs the current private key of environment "staging"');
    expect(is_file($this->dir.'/staging.decrypt.key.age'))->toBeFalse();
});

it('fails when age does not produce an armored file', function (): void {
    file_put_contents($this->bin.'/age', "#!/bin/sh\ncat >/dev/null\necho nope\n");
    chmod($this->bin.'/age', 0755);
    putenv('PATH='.$this->bin.':'.$this->path);

    expect(fn () => ($this->manager)()->rewrap('staging', ['age1abc'], ($this->keys)(['VAULT_DECRYPTION_KEY_STAGING' => $this->pair->secretKey()])))->toThrow(VaultException::class, 'armored');
});

it('wraps any secret for the recipients and returns the armored output without writing anything', function (): void {
    ($this->fakeAge)();

    $wrapped = ($this->manager)()->wrapSecret('a-seed', ['age1abc', 'age1def']);

    expect($wrapped)->toContain('BEGIN AGE ENCRYPTED FILE')
        ->and(trim(file_get_contents($this->bin.'/args')))->toBe('-e -a -r age1abc -r age1def')
        ->and(file_get_contents($this->bin.'/stdin'))->toBe("a-seed\n")
        ->and(glob($this->dir.'/*.age'))->toBe([]);
});

it('refuses to wrap a secret for no or invalid recipients, and when age prints no armor', function (): void {
    ($this->fakeAge)();

    expect(fn () => ($this->manager)()->wrapSecret('a-seed', []))->toThrow(VaultException::class)
        ->and(fn () => ($this->manager)()->wrapSecret('a-seed', ['nonsense']))->toThrow(VaultException::class, 'Invalid age recipient')
        ->and(is_file($this->bin.'/stdin'))->toBeFalse();

    file_put_contents($this->bin.'/age', "#!/bin/sh\ncat >/dev/null\necho nope\n");

    expect(fn () => ($this->manager)()->wrapSecret('a-seed', ['age1abc']))->toThrow(VaultException::class, 'armored');
});

it('writes the envelope of the given target', function (): void {
    $vault = new Vault($this->dir);

    $written = ($this->manager)()->writeEnvelope(KeyTarget::signing($vault), "-----BEGIN AGE ENCRYPTED FILE-----\n");

    expect($written->path)->toBe($this->dir.'/signing.key.age')
        ->and(is_file($this->dir.'/signing.key.age'))->toBeTrue();
});
