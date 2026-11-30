<?php

declare(strict_types=1);

use App\Keys\KeyManager;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-km-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->vault = new Vault($this->dir);
    $this->keys = new KeyResolver($this->dir, static fn (string $k): ?string => null);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/{,.}[!.]*', GLOB_BRACE) ?: []);
    rmdir($this->dir);
});

it('generates a key pair, then refuses to overwrite without --force', function (): void {
    $manager = new KeyManager($this->vault, $this->keys);

    $result = $manager->generate('staging');

    expect($result->wrapped)->toBeFalse()
        ->and(trim((string) file_get_contents($this->dir.'/staging.public.key')))->toBe($result->pair->publicKey())
        ->and(trim((string) file_get_contents($this->dir.'/staging.decrypt.key')))->toBe($result->pair->secretKey())
        ->and(decoct(fileperms($this->dir.'/staging.decrypt.key') & 0777))->toBe('600')
        ->and(file_get_contents($this->dir.'/.gitignore'))->toContain('*.decrypt.key');

    expect(fn () => $manager->generate('staging'))->toThrow(VaultException::class, 'already exists');
    expect($manager->generate('staging', force: true, confirmOverwrite: fn (): bool => false))->toBeNull();
});

it('rotates keys and re-encrypts the layers', function (): void {
    $manager = new KeyManager($this->vault, new KeyResolver($this->dir, static fn (): ?string => null));
    $old = $manager->generate('staging')->pair;
    file_put_contents($this->dir.'/staging.env', 'A='.$this->vault->encrypt('staging', 'A', 'secret')."\nB=plain\n");

    $result = (new KeyManager($this->vault, new KeyResolver($this->dir)))->generate('staging', rotate: true);

    expect($result->rotated)->toBeTrue()
        ->and($result->reencryptedFiles)->toBe(1)
        ->and($result->pair->publicKey())->not->toBe($old->publicKey())
        ->and(is_file($this->dir.'/staging.decrypt.key.bak'))->toBeFalse()
        ->and($this->vault->check('staging'))->toBe([])
        ->and($result->pair->open('staging', 'A', $this->vault->entries('staging', null)['A']->rawValue))->toBe('secret');
});

it('validates age recipients and rotation preconditions', function (): void {
    $manager = new KeyManager($this->vault, $this->keys);

    expect(fn () => $manager->generate('staging', ageRecipients: ['nope']))->toThrow(VaultException::class, 'Invalid age recipient')
        ->and(fn () => $manager->generate('staging', rotate: true))->toThrow(VaultException::class, 'nothing to rotate');
});
