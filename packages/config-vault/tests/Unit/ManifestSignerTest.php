<?php

declare(strict_types=1);

use KDuma\ConfigVault\Signing\Manifest;
use KDuma\ConfigVault\Signing\ManifestSigner;
use KDuma\ConfigVault\Signing\ManifestVerifier;
use KDuma\ConfigVault\Signing\SignatureFile;
use KDuma\ConfigVault\Signing\SignatureStatus;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-sign-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    file_put_contents($this->dir.'/dev.env', "A=1\n");
    $this->vault = new Vault($this->dir);
    $this->time = new DateTimeImmutable('2026-12-01 10:00:00', new DateTimeZone('Europe/Warsaw'));
    $this->signer = new ManifestSigner($this->vault, fn (): DateTimeImmutable => $this->time);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/{,.}[!.]*', GLOB_BRACE) ?: []);
    rmdir($this->dir);
});

it('writes a signature file with an UTC time and mode 0644', function (): void {
    $key = SigningKey::generate();

    $result = $this->signer->sign('dev', $key);
    $file = SignatureFile::read($this->dir.'/dev.sig');

    expect($result)->toBe(['env' => 'dev', 'kid' => $key->keyId(), 'changed' => true, 'dropped' => 0])
        ->and($file->signatures()[0]['signed_at'])->toBe('2026-12-01T09:00:00Z')
        ->and($file->manifestSha256())->toBe(Manifest::sha256(Manifest::build($this->vault, 'dev')))
        ->and(substr(sprintf('%o', fileperms($this->dir.'/dev.sig')), -4))->toBe('0644')
        ->and(file_get_contents($this->dir.'/dev.sig'))->toStartWith("{\n    \"version\": 1,")->toEndWith("}\n");
});

it('does not rewrite the file when the same key signs again', function (): void {
    $key = SigningKey::generate();
    $this->signer->sign('dev', $key);
    $before = file_get_contents($this->dir.'/dev.sig');
    $this->time = $this->time->modify('+1 day');
    touch($this->dir.'/dev.sig', 1000);

    $result = $this->signer->sign('dev', SigningKey::fromSeed($key->seed()));

    expect($result['changed'])->toBeFalse()
        ->and($result['dropped'])->toBe(0)
        ->and(file_get_contents($this->dir.'/dev.sig'))->toBe($before)
        ->and(filemtime($this->dir.'/dev.sig'))->toBe(1000);
});

it('adds a second key and keeps the first while the manifest is unchanged', function (): void {
    $a = SigningKey::generate();
    $b = SigningKey::generate();
    $this->signer->sign('dev', $a);
    $result = $this->signer->sign('dev', $b);
    $kids = array_column(SignatureFile::read($this->dir.'/dev.sig')->signatures(), 'kid');

    expect($result['changed'])->toBeTrue()->and($result['dropped'])->toBe(0)
        ->and($kids)->toBe([$a->keyId(), $b->keyId()]);
});

it('drops stale signatures when the manifest changed', function (): void {
    $a = SigningKey::generate();
    $b = SigningKey::generate();
    $this->signer->sign('dev', $a);
    $this->signer->sign('dev', $b);
    file_put_contents($this->dir.'/dev.env', "A=2\n");

    $result = $this->signer->sign('dev', $a);
    $file = SignatureFile::read($this->dir.'/dev.sig');

    expect($result['dropped'])->toBe(2)->and($result['changed'])->toBeTrue()
        ->and(array_column($file->signatures(), 'kid'))->toBe([$a->keyId()])
        ->and((new ManifestVerifier($this->vault))->verify('dev', TrustedKeys::fromString($b->publicKey()))->status)->toBe(SignatureStatus::Untrusted);
});

it('replaces a bad signature of the same kid', function (): void {
    $key = SigningKey::generate();
    $this->signer->sign('dev', $key);
    $file = SignatureFile::read($this->dir.'/dev.sig');
    $bad = ['signature' => base64_encode(random_bytes(64))] + $file->signatures()[0];
    file_put_contents($this->dir.'/dev.sig', json_encode(['version' => 1, 'manifest_sha256' => $file->manifestSha256(), 'signatures' => [$bad]]));

    $result = $this->signer->sign('dev', $key);

    expect($result['changed'])->toBeTrue()->and($result['dropped'])->toBe(0)
        ->and(SignatureFile::read($this->dir.'/dev.sig')->signatures())->toHaveCount(1)
        ->and((new ManifestVerifier($this->vault))->verify('dev', TrustedKeys::fromString($key->publicKey()))->valid())->toBeTrue();
});

it('replaces a malformed signature file and counts it as dropped', function (): void {
    file_put_contents($this->dir.'/dev.sig', 'garbage');

    $result = $this->signer->sign('dev', SigningKey::generate());

    expect($result['dropped'])->toBe(1)->and($result['changed'])->toBeTrue()
        ->and(SignatureFile::read($this->dir.'/dev.sig'))->not->toBeNull();
});

it('refuses to sign when the manifest is not the one that was reviewed', function (): void {
    $key = SigningKey::generate();
    $expected = Manifest::sha256(Manifest::build($this->vault, 'dev'));
    file_put_contents($this->dir.'/dev.env', "A=changed\n");

    expect(fn () => $this->signer->sign('dev', $key, $expected))->toThrow(VaultException::class, 'changed since it was reviewed')
        ->and(file_exists($this->dir.'/dev.sig'))->toBeFalse();

    $this->signer->sign('dev', $key, Manifest::sha256(Manifest::build($this->vault, 'dev')));

    expect(file_exists($this->dir.'/dev.sig'))->toBeTrue();
});

it('refuses to sign through a frozen vault and writes nothing', function (): void {
    $signer = new ManifestSigner($this->vault->frozen());

    expect(fn () => $signer->sign('dev', SigningKey::generate()))->toThrow(LogicException::class)
        ->and(file_exists($this->dir.'/dev.sig'))->toBeFalse();
});
