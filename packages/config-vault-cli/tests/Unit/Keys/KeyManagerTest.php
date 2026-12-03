<?php

declare(strict_types=1);

use App\Keys\KeyManager;
use KDuma\ConfigVault\KeyPair;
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

it('refuses to generate when another process creates the first key pair before the lock', function (): void {
    $public = $this->dir.'/dev.public.key';
    $private = $this->dir.'/dev.decrypt.key';
    $other = KeyPair::generate();
    $manager = new KeyManager($this->vault, $this->keys, beforeLock: function () use ($public, $private, $other): void {
        file_put_contents($private, $other->secretKey()."\n");
        file_put_contents($public, $other->publicKey()."\n");
    });

    expect(fn () => $manager->generate('dev'))->toThrow(VaultException::class, 'key files for "dev" changed by another process; nothing was written')
        ->and(file_get_contents($public))->toBe($other->publicKey()."\n")
        ->and(file_get_contents($private))->toBe($other->secretKey()."\n")
        ->and(is_file($private.'.bak'))->toBeFalse();
});

it('refuses to force an overwrite when the private key changes after confirmation', function (): void {
    $original = (new KeyManager($this->vault, $this->keys))->generate('dev')->pair;
    $public = $this->dir.'/dev.public.key';
    $private = $this->dir.'/dev.decrypt.key';
    $replacement = KeyPair::generate()->secretKey()."\n";
    $confirmed = false;
    $manager = new KeyManager($this->vault, $this->keys, beforeLock: function () use ($private, $replacement, &$confirmed): void {
        expect($confirmed)->toBeTrue();
        file_put_contents($private, $replacement);
    });
    $confirmOverwrite = function () use (&$confirmed): bool {
        $confirmed = true;

        return true;
    };

    expect(fn () => $manager->generate('dev', force: true, confirmOverwrite: $confirmOverwrite))
        ->toThrow(VaultException::class, 'key files for "dev" changed by another process; nothing was written')
        ->and(file_get_contents($public))->toBe($original->publicKey()."\n")
        ->and(file_get_contents($private))->toBe($replacement)
        ->and(is_file($private.'.bak'))->toBeFalse();
});

it('refuses to rotate when the pair is replaced after the old key was resolved', function (): void {
    $public = $this->dir.'/dev.public.key';
    $private = $this->dir.'/dev.decrypt.key';
    $layer = $this->dir.'/dev.env';
    $old = (new KeyManager($this->vault, $this->keys))->generate('dev')->pair;
    $layerContents = 'A='.KeyPair::seal('dev', 'A', 'secret', $old->publicKey())."\nB=plain\n";
    file_put_contents($layer, $layerContents);

    $other = KeyPair::generate();
    $manager = new KeyManager($this->vault, $this->keys, beforeLock: function () use ($public, $private, $old, $other): void {
        expect($this->keys->isResolved('dev'))->toBeTrue()
            ->and($this->keys->resolve('dev')?->publicKey())->toBe($old->publicKey());
        file_put_contents($private, $other->secretKey()."\n");
        file_put_contents($public, $other->publicKey()."\n");
    });

    expect(fn () => $manager->generate('dev', rotate: true))->toThrow(VaultException::class, 'key files for "dev" changed by another process; nothing was written')
        ->and(file_get_contents($public))->toBe($other->publicKey()."\n")
        ->and(file_get_contents($private))->toBe($other->secretKey()."\n")
        ->and(file_get_contents($layer))->toBe($layerContents)
        ->and(is_file($private.'.bak'))->toBeFalse();
});

it('refuses to generate when only an envelope or manifest appears before the lock', function (string $file, string $contents): void {
    $path = $this->dir.'/'.$file;
    $manager = new KeyManager($this->vault, $this->keys, beforeLock: function () use ($path, $contents): void {
        file_put_contents($path, $contents);
    });

    expect(fn () => $manager->generate('dev'))->toThrow(VaultException::class, 'key files for "dev" changed by another process; nothing was written')
        ->and(file_get_contents($path))->toBe($contents)
        ->and(is_file($this->dir.'/dev.public.key'))->toBeFalse()
        ->and(is_file($this->dir.'/dev.decrypt.key'))->toBeFalse()
        ->and(is_file($this->dir.'/dev.decrypt.key.bak'))->toBeFalse();
})->with([
    'envelope' => ['dev.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n"],
    'manifest' => ['dev.recipients.json', "{\"alice\":\"age1abc\"}\n"],
]);

it('refuses to generate when an existing key file cannot be read', function (): void {
    $private = $this->dir.'/dev.decrypt.key';
    $contents = KeyPair::generate()->secretKey()."\n";
    file_put_contents($private, $contents);
    chmod($private, 0000);
    set_error_handler(static fn (int $level, string $message): bool => str_contains($message, $private), E_WARNING);

    try {
        // A process with elevated permissions may still be able to open the file.
        if (file_get_contents($private) !== false) {
            $this->markTestSkipped('The process can read a file with no read permissions.');
        }

        $manager = new KeyManager($this->vault, $this->keys);
        expect(fn () => $manager->generate('dev'))->toThrow(VaultException::class, 'cannot read the file');
    } finally {
        restore_error_handler();
        chmod($private, 0600);
    }

    expect(file_get_contents($private))->toBe($contents)
        ->and(is_file($this->dir.'/dev.public.key'))->toBeFalse()
        ->and(is_file($private.'.bak'))->toBeFalse();
});
