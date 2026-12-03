<?php

declare(strict_types=1);

use App\Keys\KeyManager;
use App\Keys\RecipientsEditor;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-keyaccess-'.bin2hex(random_bytes(4));
    $this->bin = $this->dir.'-bin';
    mkdir($this->dir);
    mkdir($this->bin);
    $this->path = (string) getenv('PATH');
    $this->pair = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $this->pair->publicKey()."\n");
    file_put_contents($this->dir.'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'secret', $this->pair->publicKey())."\n");
    file_put_contents($this->bin.'/age', "#!/bin/sh\ncat >/dev/null\necho '-----BEGIN AGE ENCRYPTED FILE-----'\necho \"\$@\"\n");
    chmod($this->bin.'/age', 0755);
    putenv('PATH='.$this->bin.':'.$this->path);
    // true while another process could not take the vault lock
    $this->lockHeld = function (): bool {
        $handle = fopen($this->dir.'/.vault-lock', 'c');
        $free = flock($handle, LOCK_EX | LOCK_NB);

        if ($free) {
            flock($handle, LOCK_UN);
        }

        fclose($handle);

        return ! $free;
    };
});

afterEach(function (): void {
    putenv('PATH='.$this->path);
    array_map(unlink(...), glob($this->dir.'/{*,.[!.]*}', GLOB_BRACE) ?: []);
    rmdir($this->dir);
    array_map(unlink(...), glob($this->bin.'/*') ?: []);
    rmdir($this->bin);
});

it('resolves the current key (a possible PIN prompt) before it takes the vault lock when rotating', function (): void {
    $heldWhenAsked = [];
    $keys = new KeyResolver($this->dir, function (string $name) use (&$heldWhenAsked): ?string {
        if ($name === 'VAULT_DECRYPTION_KEY_STAGING') {
            $heldWhenAsked[] = ($this->lockHeld)();

            return $this->pair->secretKey();
        }

        return null;
    });

    (new KeyManager(new Vault($this->dir), $keys))->generate('staging', rotate: true, ageRecipients: ['age1abc']);

    expect($heldWhenAsked)->not->toBe([])->and(array_unique($heldWhenAsked))->toBe([false]);
});

it('refuses to rotate a managed environment when the manifest changed while the key was being resolved', function (): void {
    $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n";
    file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope);
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
    $managed = Recipients::read($this->dir.'/staging.recipients.json');
    $before = [file_get_contents($this->dir.'/staging.env'), file_get_contents($this->dir.'/staging.public.key'), $envelope];

    // the manifest is edited while the user types the PIN
    $keys = new KeyResolver($this->dir, function (string $name) use ($envelope): ?string {
        if ($name === 'VAULT_DECRYPTION_KEY_STAGING') {
            file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa', 'mallory' => 'age1mmm']), $envelope));

            return $this->pair->secretKey();
        }

        return null;
    });

    expect(fn () => (new KeyManager(new Vault($this->dir), $keys))->generate('staging', rotate: true, managed: $managed))
        ->toThrow(VaultException::class, 'changed by another process; nothing was written')
        ->and([file_get_contents($this->dir.'/staging.env'), file_get_contents($this->dir.'/staging.public.key'), file_get_contents($this->dir.'/staging.decrypt.key.age')])->toBe($before);
});

it('refuses to overwrite with a managed manifest that was already stale when generation started', function (): void {
    $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n";
    $path = $this->dir.'/staging.recipients.json';
    file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope);
    file_put_contents($path, RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
    $managed = Recipients::read($path);
    $updated = RecipientsEditor::render(Recipients::fromMap(['bob' => 'age1bbb']), $envelope);
    file_put_contents($path, $updated);

    $manager = new KeyManager(new Vault($this->dir), new KeyResolver($this->dir));

    expect(fn () => $manager->generate('staging', force: true, managed: $managed))
        ->toThrow(VaultException::class, 'changed while the command was running')
        ->and(file_get_contents($path))->toBe($updated)
        ->and(file_get_contents($this->dir.'/staging.decrypt.key.age'))->toBe($envelope)
        ->and(file_get_contents($this->dir.'/staging.public.key'))->toBe($this->pair->publicKey()."\n");
});

it('refuses to rotate a managed environment whose list was edited without a re-wrap', function (): void {
    $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n";
    file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope);
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
    $managed = Recipients::read($this->dir.'/staging.recipients.json');
    file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope."tampered\n"); // hash no longer matches

    $keys = new KeyResolver($this->dir, fn (string $name): ?string => $name === 'VAULT_DECRYPTION_KEY_STAGING' ? $this->pair->secretKey() : null);

    expect(fn () => (new KeyManager(new Vault($this->dir), $keys))->generate('staging', rotate: true, managed: $managed))
        ->toThrow(VaultException::class, 'hash mismatch');
});

it('refuses to generate an age-wrapped key pair next to a plain decrypt.key without a public key', function (): void {
    unlink($this->dir.'/staging.public.key');
    file_put_contents($this->dir.'/staging.decrypt.key', $this->pair->secretKey()."\n");

    expect(fn () => (new KeyManager(new Vault($this->dir), new KeyResolver($this->dir, fn (): ?string => null)))->generate('staging', ageRecipients: ['age1abc']))
        ->toThrow(VaultException::class, 'would be shadowed')
        ->and(file_get_contents($this->dir.'/staging.decrypt.key'))->toBe($this->pair->secretKey()."\n")
        ->and(is_file($this->dir.'/staging.public.key'))->toBeFalse()
        ->and(is_file($this->dir.'/staging.decrypt.key.age'))->toBeFalse();
});
