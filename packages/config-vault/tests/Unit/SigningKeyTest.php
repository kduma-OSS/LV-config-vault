<?php

declare(strict_types=1);

use KDuma\ConfigVault\Signing\SignatureMode;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\VaultException;

it('signs and verifies, and round-trips the seed', function (): void {
    $key = SigningKey::generate();
    $again = SigningKey::fromSeed($key->seed());
    $signature = $key->sign('message');

    expect($again->publicKey())->toBe($key->publicKey())
        ->and(strlen((string) base64_decode($signature, true)))->toBe(64)
        ->and($again->sign('message'))->toBe($signature) // deterministic
        ->and(SigningKey::verify('message', $signature, $key->publicKey()))->toBeTrue()
        ->and(SigningKey::verify('other', $signature, $key->publicKey()))->toBeFalse()
        ->and(SigningKey::verify('message', 'garbage', $key->publicKey()))->toBeFalse()
        ->and(SigningKey::verify('message', $signature, SigningKey::generate()->publicKey()))->toBeFalse();
});

it('derives the kid as the first 8 hex of sha256 of the raw public key', function (): void {
    $key = SigningKey::generate();

    expect($key->keyId())->toBe(substr(hash('sha256', base64_decode($key->publicKey(), true)), 0, 8))
        ->and(SigningKey::keyIdOf($key->publicKey()))->toBe($key->keyId())
        ->and($key->keyId())->toMatch('/^[0-9a-f]{8}$/');
});

it('does not leak the seed through dumps', function (): void {
    $key = SigningKey::generate();

    expect(print_r($key, true))->not->toContain($key->seed())
        ->and(var_export($key->__debugInfo(), true))->not->toContain($key->seed());
});

it('rejects a malformed seed', function (string $seed): void {
    expect(fn () => SigningKey::fromSeed($seed))->toThrow(VaultException::class, 'not a valid key');
})->with([
    'not base64' => ['!!!notbase64!!!'],
    '31 bytes' => [fn () => base64_encode(random_bytes(31))],
    '33 bytes' => [fn () => base64_encode(random_bytes(33))],
    'unpadded' => ['QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVowMTIzNDU'],
    'empty' => [''],
]);

it('never puts the seed into an error message', function (): void {
    $seed = base64_encode(random_bytes(31));

    try {
        SigningKey::fromSeed($seed);
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain($seed);
    }
});

it('parses trusted keys', function (): void {
    $a = SigningKey::generate()->publicKey();
    $b = SigningKey::generate()->publicKey();
    $trusted = TrustedKeys::fromString(" $a , ,$b,$a,");

    expect($trusted->keys())->toBe([$a, $b])
        ->and($trusted->keyIds())->toBe([SigningKey::keyIdOf($a), SigningKey::keyIdOf($b)])
        ->and($trusted->isEmpty())->toBeFalse()
        ->and(TrustedKeys::fromString(null)->isEmpty())->toBeTrue()
        ->and(TrustedKeys::fromString(' , ')->isEmpty())->toBeTrue();
});

it('rejects a trusted key that is not base64 of 32 bytes without echoing it', function (string $list): void {
    try {
        TrustedKeys::fromString($list);
        $this->fail('expected an exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('VAULT_SIGNING_PUBLIC_KEYS')->not->toContain('junk');
    }
})->with([
    'junk' => ['junk'],
    'short' => [fn () => base64_encode(random_bytes(31))],
    'good then bad' => [fn () => SigningKey::generate()->publicKey().',junk!'],
]);

it('parses the signature mode and fails closed', function (mixed $raw, ?SignatureMode $expected): void {
    if ($expected === null) {
        expect(fn () => SignatureMode::fromRaw($raw))->toThrow(VaultException::class, 'VAULT_SIGNATURE_MODE');

        return;
    }

    expect(SignatureMode::fromRaw($raw))->toBe($expected);
})->with([
    'null' => [null, SignatureMode::Off],
    'empty' => ['', SignatureMode::Off],
    'blank' => [' ', SignatureMode::Off],
    'off' => ['off', SignatureMode::Off],
    'warn' => ['warn', SignatureMode::Warn],
    'Enforce' => ['Enforce', SignatureMode::Enforce],
    'enforce ' => ['enforce ', SignatureMode::Enforce],
    'true' => [true, null],
    'false' => [false, null],
    'zero' => [0, null],
    'yes' => ['yes', null],
]);

it('cannot be serialized, and var_export shows no seed', function (): void {
    $key = SigningKey::generate();

    expect(fn () => serialize($key))->toThrow(LogicException::class)
        ->and(fn () => unserialize('O:'.strlen(SigningKey::class).':"'.SigningKey::class.'":0:{}'))->toThrow(LogicException::class)
        ->and(var_export($key, true))->not->toContain($key->seed())->not->toContain(bin2hex(base64_decode($key->seed())))
        ->and(print_r($key, true))->not->toContain($key->seed());
});

it('trims a seed from the environment but not a base64 of a signature', function (): void {
    $key = SigningKey::generate();

    expect(SigningKey::fromSeed(" \n".$key->seed()."\n")->keyId())->toBe($key->keyId())
        ->and(SigningKey::verify('m', ' '.$key->sign('m'), $key->publicKey()))->toBeFalse()
        ->and(SigningKey::verify('m', $key->sign('m'), $key->publicKey().' '))->toBeFalse();
});
