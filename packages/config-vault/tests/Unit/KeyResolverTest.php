<?php

declare(strict_types=1);

use Support\Vault\KeyPair;
use Support\Vault\KeyResolver;
use Support\Vault\VaultException;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-keys-'.bin2hex(random_bytes(4));
    $this->dir = $this->root.'/vault';
    mkdir($this->dir, 0777, true);
    $this->pair = KeyPair::generate();
    $this->reader = fn (array $env) => fn (string $k): ?string => $env[$k] ?? null;
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
    array_map(unlink(...), glob($this->root.'/*.txt') ?: []);
    rmdir($this->root);
});

it('returns null when nothing is configured', function (): void {
    expect((new KeyResolver($this->dir, ($this->reader)([])))->resolve('local'))->toBeNull();
});

it('prefers the env var over command and file', function (): void {
    $other = KeyPair::generate();
    file_put_contents($this->dir.'/local.decrypt.key', $other->secretKey());
    $resolver = new KeyResolver($this->dir, ($this->reader)([
        'VAULT_DECRYPTION_KEY' => $this->pair->secretKey(),
        'VAULT_DECRYPTION_KEY_COMMAND' => 'exit 3',
    ]));

    expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey());
});

it('runs the command in the repo root and trims output', function (): void {
    file_put_contents($this->root.'/key.txt', $this->pair->secretKey()."\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND' => 'cat key.txt']));

    expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey());
});

it('fails with the exit code but not the output when the command fails', function (): void {
    $resolver = new KeyResolver($this->dir, ($this->reader)([
        'VAULT_DECRYPTION_KEY_COMMAND' => 'echo TOPSECRET; exit 3',
    ]));

    try {
        $resolver->resolve('local');
        $this->fail('expected exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('exit code 3')->not->toContain('TOPSECRET');
    }
});

it('fails on empty command output', function (): void {
    (new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND' => 'true'])))->resolve('local');
})->throws(VaultException::class, 'empty output');

it('reads the key file', function (): void {
    file_put_contents($this->dir.'/local.decrypt.key', $this->pair->secretKey()."\n");

    expect((new KeyResolver($this->dir, ($this->reader)([])))->resolve('local')?->publicKey())
        ->toBe($this->pair->publicKey());
});

it('memoizes the command per env', function (): void {
    $counter = $this->root.'/count';
    $cmd = sprintf('echo x >> %s; printf %%s %s', escapeshellarg($counter), escapeshellarg($this->pair->secretKey()));
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND' => $cmd]));
    $resolver->resolve('local');
    $resolver->resolve('local');

    expect(file($counter))->toHaveCount(1);
    unlink($counter);
});

it('throws when the key does not match the public key file', function (): void {
    file_put_contents($this->dir.'/production.public.key', KeyPair::generate()->publicKey()."\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()]));

    $resolver->resolve('production');
})->throws(VaultException::class, 'does not match');

it('accepts a key that matches the public key file', function (): void {
    file_put_contents($this->dir.'/production.public.key', $this->pair->publicKey()."\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()]));

    expect($resolver->resolve('production'))->not->toBeNull();
});
