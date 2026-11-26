<?php

declare(strict_types=1);

use Support\Vault\KeyPair;
use Support\Vault\VaultException;

it('round trips a value', function (): void {
    $pair = KeyPair::generate();
    $sealed = KeyPair::seal("sekret \${X} \n zażółć", $pair->publicKey());

    expect($sealed)->toStartWith('vault:v1:')
        ->and($pair->open($sealed))->toBe("sekret \${X} \n zażółć");
});

it('restores a pair from the secret key', function (): void {
    $pair = KeyPair::generate();
    $restored = KeyPair::fromSecretKey($pair->secretKey());

    expect($restored->publicKey())->toBe($pair->publicKey())
        ->and($restored->open(KeyPair::seal('a', $pair->publicKey())))->toBe('a');
});

it('fails with a wrong key', function (): void {
    $sealed = KeyPair::seal('a', KeyPair::generate()->publicKey());

    KeyPair::generate()->open($sealed);
})->throws(VaultException::class);

it('fails on tampered payload', function (): void {
    $pair = KeyPair::generate();
    $raw = base64_decode(substr(KeyPair::seal('abc', $pair->publicKey()), 9));
    $raw[strlen($raw) - 1] = $raw[strlen($raw) - 1] ^ "\x01";

    $pair->open('vault:v1:'.base64_encode($raw));
})->throws(VaultException::class);

it('rejects bad prefix, version and base64', function (string $value): void {
    KeyPair::generate()->open($value);
})->with(['plain', 'vault:v2:AAAA', 'vault:v1:***not base64***', 'vault:v1:'])->throws(VaultException::class);

it('validates key length', function (): void {
    KeyPair::fromSecretKey(base64_encode('short'));
})->throws(VaultException::class);

it('does not leak plaintext in exception messages', function (): void {
    try {
        KeyPair::generate()->open(KeyPair::seal('TOPSECRET', KeyPair::generate()->publicKey()));
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain('TOPSECRET');
    }
});
