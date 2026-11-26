<?php

declare(strict_types=1);

use KDuma\LaravelConfigVault\KeyPair;
use KDuma\LaravelConfigVault\VaultException;

it('round trips a value', function (): void {
    $pair = KeyPair::generate();
    $sealed = KeyPair::seal('local', 'A', "sekret \${X} \n zażółć", $pair->publicKey());

    expect($sealed)->toStartWith('vault:v1:')
        ->and($pair->open('local', 'A', $sealed))->toBe("sekret \${X} \n zażółć");
});

it('restores a pair from the secret key', function (): void {
    $pair = KeyPair::generate();
    $restored = KeyPair::fromSecretKey($pair->secretKey());

    expect($restored->publicKey())->toBe($pair->publicKey())
        ->and($restored->open('local', 'A', KeyPair::seal('local', 'A', 'a', $pair->publicKey())))->toBe('a');
});

it('fails with a wrong key', function (): void {
    $sealed = KeyPair::seal('local', 'A', 'a', KeyPair::generate()->publicKey());

    KeyPair::generate()->open('local', 'A', $sealed);
})->throws(VaultException::class);

it('fails on tampered payload', function (): void {
    $pair = KeyPair::generate();
    $raw = base64_decode(substr(KeyPair::seal('local', 'A', 'abc', $pair->publicKey()), 27));
    $raw[strlen($raw) - 1] = $raw[strlen($raw) - 1] ^ "\x01";

    $pair->open('local', 'A', 'vault:v1:'.KeyPair::keyId($pair->publicKey()).':'.KeyPair::fingerprint('abc').':'.base64_encode($raw));
})->throws(VaultException::class);

it('rejects bad prefix, version and base64', function (string $value): void {
    KeyPair::generate()->open('local', 'A', $value);
})->with(['plain', 'vault:v2:AAAA', 'vault:v1:***not base64***', 'vault:v1:', 'vault:v1:AAAA', 'vault:v1:'.'0123abcd:', 'vault:v1:0123abcd:QUFB', 'vault:v1:0123abcd:xyz:QUFB'])->throws(VaultException::class);

it('validates key length', function (): void {
    KeyPair::fromSecretKey(base64_encode('short'));
})->throws(VaultException::class);

it('does not leak plaintext in exception messages', function (): void {
    try {
        KeyPair::generate()->open('local', 'A', KeyPair::seal('local', 'A', 'TOPSECRET', KeyPair::generate()->publicKey()));
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain('TOPSECRET');
    }
});

it('binds the ciphertext to the environment and the key name', function (string $env, string $name): void {
    $pair = KeyPair::generate();
    $sealed = KeyPair::seal('local', 'DB_PASSWORD', 'secret', $pair->publicKey());

    expect($pair->open('local', 'DB_PASSWORD', $sealed))->toBe('secret')
        ->and(fn () => $pair->open($env, $name, $sealed))->toThrow(VaultException::class, 'different environment or key name');
})->with([
    'other env' => ['staging', 'DB_PASSWORD'],
    'other name' => ['local', 'DB_PASSWORD_2'],
    'name as env' => ['DB_PASSWORD', 'local'],
]);

it('keeps NUL bytes inside the value', function (): void {
    $pair = KeyPair::generate();

    expect($pair->open('local', 'A', KeyPair::seal('local', 'A', "a\0b\0", $pair->publicKey())))->toBe("a\0b\0");
});

it('puts the key id in the ciphertext and names both ids when the key differs', function (): void {
    $pair = KeyPair::generate();
    $other = KeyPair::generate();
    $sealed = KeyPair::seal('local', 'A', 'a', $pair->publicKey());
    $kid = KeyPair::keyId($pair->publicKey());

    expect($sealed)->toStartWith('vault:v1:'.$kid.':')
        ->and(KeyPair::ciphertextKeyId($sealed))->toBe($kid)
        ->and(KeyPair::ciphertextKeyId('vault:v1:AAAA'))->toBeNull()
        ->and(fn () => $other->open('local', 'A', $sealed))->toThrow(
            VaultException::class,
            sprintf('encrypted with a different key (kid %s, current %s)', $kid, KeyPair::keyId($other->publicKey())),
        );
});

it('rejects a payload that was sealed without binding', function (): void {
    $pair = KeyPair::generate();
    $unbound = 'vault:v1:'.KeyPair::keyId($pair->publicKey()).':'.KeyPair::fingerprint('plain').':'.base64_encode(sodium_crypto_box_seal('plain', base64_decode($pair->publicKey())));

    $pair->open('local', 'A', $unbound);
})->throws(VaultException::class, 'different environment or key name');

it('puts the same fingerprint on the same plaintext in any env under any key', function (): void {
    $a = KeyPair::generate();
    $b = KeyPair::generate();
    $one = KeyPair::seal('local', 'A', 'same', $a->publicKey());
    $two = KeyPair::seal('production', 'B', 'same', $b->publicKey());
    $three = KeyPair::seal('local', 'A', 'other', $a->publicKey());

    expect(KeyPair::ciphertextFingerprint($one))->toBe(KeyPair::ciphertextFingerprint($two))
        ->and(KeyPair::ciphertextFingerprint($one))->toBe(KeyPair::fingerprint('same'))
        ->and(KeyPair::fingerprint('same'))->toBe(substr(hash('sha256', "config-vault:fp:v1\0same"), 0, 8))
        ->and(KeyPair::ciphertextFingerprint($three))->not->toBe(KeyPair::ciphertextFingerprint($one))
        ->and($one)->not->toBe($two)
        ->and(KeyPair::ciphertextFingerprint('vault:v1:AAAA'))->toBeNull();
});

it('detects a tampered fingerprint when decrypting', function (): void {
    $pair = KeyPair::generate();
    $sealed = KeyPair::seal('local', 'A', 'abc', $pair->publicKey());
    $fp = KeyPair::ciphertextFingerprint($sealed);
    $tampered = str_replace(':'.$fp.':', ':'.($fp === '00000000' ? '11111111' : '00000000').':', $sealed);

    expect($pair->open('local', 'A', $sealed))->toBe('abc')
        ->and(fn () => $pair->open('local', 'A', $tampered))->toThrow(VaultException::class, 'fingerprint does not match');
});
