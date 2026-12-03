<?php

declare(strict_types=1);

use App\Keys\AccessManager;
use App\Keys\AgeEnvelope;
use App\Keys\AgeIdentities;
use App\Keys\FileTransaction;
use App\Keys\KeyManager;
use App\Keys\KeyTarget;
use App\Keys\RecipientsEditor;
use App\Keys\RecipientsSignature;
use App\Keys\SigningKeyResolver;
use App\Keys\UserConfig;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-signing-race-'.bin2hex(random_bytes(4));
    $this->bin = $this->dir.'-bin';
    mkdir($this->dir);
    mkdir($this->bin);
    $this->path = (string) getenv('PATH');
    // an "age" that wraps nothing but leaves the recipients in the output
    file_put_contents($this->bin.'/age', "#!/bin/sh\ncat >/dev/null\necho '-----BEGIN AGE ENCRYPTED FILE-----'\necho \"\$@\"\n");
    chmod($this->bin.'/age', 0755);
    putenv('PATH='.$this->bin.':'.$this->path);
    $this->vault = new Vault($this->dir);
    $this->target = KeyTarget::signing($this->vault);
    $this->resolver = new KeyResolver($this->dir, fn (): ?string => null);
    $this->read = fn (string $file): string => (string) file_get_contents($this->dir.'/'.$file);
    $this->signingResolver = fn (): SigningKeyResolver => new SigningKeyResolver($this->dir, null, fn (): ?string => null);
});

afterEach(function (): void {
    putenv('PATH='.$this->path);
    $remove = function (string $path) use (&$remove): void {
        foreach (glob($path.'/{*,.[!.]*}', GLOB_BRACE) ?: [] as $entry) {
            is_dir($entry) ? $remove($entry) : unlink($entry);
        }

        rmdir($path);
    };
    $remove($this->dir);
    $remove($this->bin);
});

it('does not generate a second signing key when one appears between the check and the lock', function (): void {
    $other = SigningKey::generate();
    $manager = new KeyManager($this->vault, $this->resolver, beforeLock: fn () => file_put_contents($this->dir.'/signing.key', $other->seed()."\n"));

    expect(fn () => $manager->generateSigning())->toThrow(VaultException::class, 'changed while the command was running');
    expect(trim(($this->read)('signing.key')))->toBe($other->seed());
});

it('does not replace a key that changed after --force was confirmed for another state', function (): void {
    $first = SigningKey::generate();
    $other = SigningKey::generate();
    file_put_contents($this->dir.'/signing.key', $first->seed()."\n");
    $manager = new KeyManager($this->vault, $this->resolver, beforeLock: fn () => file_put_contents($this->dir.'/signing.key', $other->seed()."\n"));

    expect(fn () => $manager->generateSigning(force: true, confirmOverwrite: fn (): bool => true))->toThrow(VaultException::class, 'changed while the command was running');
    expect(trim(($this->read)('signing.key')))->toBe($other->seed());

    // without interference the confirmed state is replaced
    file_put_contents($this->dir.'/signing.key', $first->seed()."\n");
    $key = (new KeyManager($this->vault, $this->resolver))->generateSigning(force: true, confirmOverwrite: fn (): bool => true);
    expect(trim(($this->read)('signing.key')))->toBe($key->seed());
});

it('does not undo a rotation made after the key was read: unmanaged re-wrap', function (): void {
    $old = SigningKey::generate();
    file_put_contents($this->dir.'/signing.key', $old->seed()."\n");
    $resolver = ($this->signingResolver)();
    $key = $resolver->resolveStoredForOverwrite();
    $fingerprint = $resolver->storedFingerprint();
    $rotated = SigningKey::generate();
    file_put_contents($this->dir.'/signing.key.age', "rotated envelope\n"); // the other process wrote a new envelope ...
    file_put_contents($this->dir.'/signing.key', $rotated->seed()."\n"); // ... and key

    expect(fn () => (new KeyManager($this->vault, $this->resolver))->rewrapSigning($key, ['age1aaa'], $fingerprint))
        ->toThrow(VaultException::class, 'changed by another process');
    expect(($this->read)('signing.key.age'))->toBe("rotated envelope\n");
});

it('refuses an unmanaged signing re-wrap when a manifest matching the envelope appears before the lock', function (): void {
    $key = SigningKey::generate();
    file_put_contents($this->dir.'/signing.key', $key->seed()."\n");
    $resolver = ($this->signingResolver)();
    $stored = $resolver->resolveStoredForOverwrite();
    $fingerprint = $resolver->storedFingerprint();
    // the checkout brings a manifest in: the key files themselves are unchanged
    $manager = new KeyManager($this->vault, $this->resolver, beforeLock: fn () => file_put_contents($this->dir.'/signing.key.recipients.json', '{}'));

    expect(fn () => $manager->rewrapSigning($stored, ['age1aaa'], $fingerprint))->toThrow(VaultException::class, 'changed by another process');
    expect(is_file($this->dir.'/signing.key.age'))->toBeFalse();
});

it('refuses an environment re-wrap when a manifest appears after the key was read', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $pair->publicKey()."\n");
    $keys = new KeyResolver($this->dir, function (string $name) use ($pair): ?string {
        if ($name === 'VAULT_DECRYPTION_KEY_STAGING') {
            file_put_contents($this->dir.'/staging.recipients.json', '{}');

            return $pair->secretKey();
        }

        return null;
    });

    expect(fn () => (new KeyManager($this->vault, $keys))->rewrap('staging', ['age1aaa'], $keys))->toThrow(VaultException::class, 'changed by another process');
    expect(is_file($this->dir.'/staging.decrypt.key.age'))->toBeFalse();
});

it('keeps restoring the other files when one cannot be put back, and names it', function (): void {
    file_put_contents($this->dir.'/a', 'old a');
    file_put_contents($this->dir.'/b', 'old b');
    file_put_contents($this->dir.'/c', 'old c');
    $transaction = new FileTransaction(restoreFile: function (string $path, string $old, ?int $mode): void {
        if (basename($path) === 'b') {
            throw new VaultException('read-only');
        }

        file_put_contents($path, $old);
    });
    $transaction->add($this->dir.'/a', 'new a');
    $transaction->add($this->dir.'/b', 'new b');
    $transaction->add($this->dir.'/c', 'new c');
    mkdir($this->dir.'/d'); // the fourth rename fails
    $transaction->add($this->dir.'/d', 'new d');

    expect(fn () => $transaction->commit())->toThrow(VaultException::class, 'Could not put back: b (');
    $transaction->discard();

    expect(($this->read)('a'))->toBe('old a')
        ->and(($this->read)('c'))->toBe('old c')
        ->and(($this->read)('b'))->toBe('new b');
    rmdir($this->dir.'/d');
});

it('restores the other files when the removal of a plain file fails, without touching the file it could not remove', function (): void {
    file_put_contents($this->dir.'/a', 'old a');
    file_put_contents($this->dir.'/plain', 'plain');
    $restored = [];
    $transaction = new FileTransaction(
        unlink: static fn (string $path): bool => basename($path) !== 'plain' && unlink($path),
        restoreFile: function (string $path, string $old, ?int $mode) use (&$restored): void {
            $restored[] = basename($path);
            file_put_contents($path, $old);
        },
    );
    $transaction->add($this->dir.'/a', 'new a');
    $transaction->add($this->dir.'/b', 'new b');
    $transaction->remove($this->dir.'/plain');

    expect(fn () => $transaction->commit())->toThrow(VaultException::class, 'plain: cannot remove file');

    expect($restored)->toBe(['a'])
        ->and(($this->read)('a'))->toBe('old a')
        ->and(is_file($this->dir.'/b'))->toBeFalse()
        ->and(($this->read)('plain'))->toBe('plain');
});

it('does not undo a rotation made after the key was read: environment re-wrap', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $pair->publicKey()."\n");
    // reading the key is the moment the "other process" rotates
    $keys = new KeyResolver($this->dir, function (string $name) use ($pair): ?string {
        if ($name === 'VAULT_DECRYPTION_KEY_STAGING') {
            file_put_contents($this->dir.'/staging.decrypt.key.age', "rotated envelope\n");

            return $pair->secretKey();
        }

        return null;
    });

    expect(fn () => (new KeyManager($this->vault, $keys))->rewrap('staging', ['age1aaa'], $keys))->toThrow(VaultException::class, 'changed by another process');
    expect(($this->read)('staging.decrypt.key.age'))->toBe("rotated envelope\n");
});

it('does not undo a rotation made after the key was read: managed access change', function (): void {
    $old = SigningKey::generate();
    $envelope = "old envelope\n";
    file_put_contents($this->dir.'/signing.key.age', $envelope);
    file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
    // an age that decrypts the envelope, and an identity to do it with
    file_put_contents($this->bin.'/age', "#!/bin/sh\nif [ \"\$1\" = \"-d\" ]; then echo ".$old->seed()."; exit 0; fi\ncat >/dev/null\necho '-----BEGIN AGE ENCRYPTED FILE-----'\n");
    mkdir($this->dir.'-xdg/config-vault', 0777, true);
    file_put_contents($this->dir.'-xdg/config-vault/identities.txt', "# name: t\nAGE-SECRET-KEY-1ABC\n");
    $identities = new AgeIdentities(new UserConfig(fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $this->dir.'-xdg' : null));
    $signing = new SigningKeyResolver($this->dir, new AgeEnvelope($this->dir, $identities), fn (): ?string => null);
    $access = new AccessManager($this->vault, new KeyManager($this->vault, $this->resolver), $this->resolver, $signing);
    $signing->resolveStored();
    $manifest = Recipients::read($this->dir.'/signing.key.recipients.json');
    $manifestFile = ($this->read)('signing.key.recipients.json');

    file_put_contents($this->dir.'/signing.key.age', "rotated envelope\n"); // rotated by another process, after the read

    try {
        expect(fn () => $access->apply($this->target, RecipientsEditor::with($manifest, 'bob', 'age1bbb'), $manifest->fileSha256(), $access->problem($this->target)))
            ->toThrow(VaultException::class, 'changed by another process');
    } finally {
        unlink($this->dir.'-xdg/config-vault/identities.txt');
        rmdir($this->dir.'-xdg/config-vault');
        rmdir($this->dir.'-xdg');
    }

    expect(($this->read)('signing.key.age'))->toBe("rotated envelope\n")
        ->and(($this->read)('signing.key.recipients.json'))->toBe($manifestFile)
        ->and(is_file($this->dir.'/'.RecipientsSignature::FILE))->toBeFalse();
});

it('keeps the old envelope, manifest and plain key when a key replacement fails halfway', function (): void {
    $old = SigningKey::generate();
    $envelope = "old envelope\n";
    file_put_contents($this->dir.'/signing.key', $old->seed()."\n"); // a leftover plain copy, removed by the replacement
    file_put_contents($this->dir.'/signing.key.age', $envelope);
    file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
    mkdir($this->dir.'/'.RecipientsSignature::FILE); // the last rename cannot succeed
    $manifest = ($this->read)('signing.key.recipients.json');
    $managed = Recipients::read($this->dir.'/signing.key.recipients.json');

    expect(fn () => (new KeyManager($this->vault, $this->resolver))->generateSigning(force: true, confirmOverwrite: fn (): bool => true, managed: $managed))
        ->toThrow(VaultException::class);

    expect(($this->read)('signing.key.age'))->toBe($envelope)
        ->and(($this->read)('signing.key.recipients.json'))->toBe($manifest)
        ->and(trim(($this->read)('signing.key')))->toBe($old->seed())
        ->and(glob($this->dir.'/.vault-*'))->toBe([$this->dir.'/.vault-lock']); // no staged file left behind
});

it('puts back the envelope and the manifest when the signature cannot be written by access', function (): void {
    $old = SigningKey::generate();
    $envelope = "old envelope\n";
    file_put_contents($this->dir.'/signing.key', $old->seed()."\n");
    file_put_contents($this->dir.'/signing.key.age', $envelope);
    $manifest = RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope);
    file_put_contents($this->dir.'/signing.key.recipients.json', $manifest);
    mkdir($this->dir.'/'.RecipientsSignature::FILE);
    $access = new AccessManager($this->vault, new KeyManager($this->vault, $this->resolver), $this->resolver, ($this->signingResolver)());
    $current = Recipients::read($this->dir.'/signing.key.recipients.json');

    expect(fn () => $access->apply($this->target, RecipientsEditor::with($current, 'bob', 'age1bbb'), $current->fileSha256()))->toThrow(VaultException::class);

    expect(($this->read)('signing.key.age'))->toBe($envelope)
        ->and(($this->read)('signing.key.recipients.json'))->toBe($manifest)
        ->and(is_dir($this->dir.'/'.RecipientsSignature::FILE))->toBeTrue();
});

it('restores every committed file and removes the new ones when a transaction fails', function (): void {
    file_put_contents($this->dir.'/a', 'old a');
    file_put_contents($this->dir.'/shadow', 'shadow');
    chmod($this->dir.'/shadow', 0600);
    mkdir($this->dir.'/c');
    $transaction = new FileTransaction;
    $transaction->add($this->dir.'/a', 'new a');
    $transaction->add($this->dir.'/b', 'new b');
    $transaction->remove($this->dir.'/shadow');
    $transaction->add($this->dir.'/c', 'new c');

    expect(fn () => $transaction->commit())->toThrow(VaultException::class);
    $transaction->discard();

    expect(($this->read)('a'))->toBe('old a')
        ->and(is_file($this->dir.'/b'))->toBeFalse()
        ->and(($this->read)('shadow'))->toBe('shadow')
        ->and(fileperms($this->dir.'/shadow') & 0777)->toBe(0600);
    rmdir($this->dir.'/c');
});

it('does not overwrite an envelope it cannot read with the plain copy next to it', function (): void {
    $plain = SigningKey::generate();
    file_put_contents($this->dir.'/signing.key', $plain->seed()."\n");
    file_put_contents($this->dir.'/signing.key.age', "newer envelope\n");
    $resolver = ($this->signingResolver)(); // no envelope reader: this machine has no identity
    $access = new AccessManager($this->vault, new KeyManager($this->vault, $this->resolver), $this->resolver, $resolver);

    expect($resolver->resolveStored()?->publicKey())->toBe($plain->publicKey()); // still fine for reading
    $resolver->forget();
    expect(fn () => $resolver->resolveStoredForOverwrite())->toThrow(VaultException::class, 'cannot be read here');
    expect(fn () => $access->apply($this->target, Recipients::fromMap(['alice' => 'age1aaa']), null))->toThrow(VaultException::class, 'delete one of the two copies');

    expect(($this->read)('signing.key.age'))->toBe("newer envelope\n")
        ->and(is_file($this->dir.'/signing.key.recipients.json'))->toBeFalse();
});

describe('two keys with the same key id', function (): void {
    beforeEach(function (): void {
        $this->a = SigningKey::fromSeed('POBWd2DcTDPsgVbfILO0dq8/FyUT22DkYGKwj40PZSI=');
        $this->b = SigningKey::fromSeed('3RzOimqEtJFlGS9dC5Cwj3AgilY1//cfzF5SYEB+BCM=');
    });

    it('are different keys', function (): void {
        expect($this->a->keyId())->toBe($this->b->keyId())->and($this->a->publicKey())->not->toBe($this->b->publicKey());
    });

    it('is not trusted by the anchor of the other', function (): void {
        $envelope = "x\n";
        file_put_contents($this->dir.'/signing.key', $this->a->seed()."\n");
        file_put_contents($this->dir.'/signing.key.age', $envelope);
        file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
        file_put_contents(RecipientsSignature::path($this->target), RecipientsSignature::sign($this->a, ($this->read)('signing.key.recipients.json')));
        $access = new AccessManager($this->vault, new KeyManager($this->vault, $this->resolver), $this->resolver, ($this->signingResolver)());

        expect($access->recipientsWarning($this->target, TrustedKeys::fromString($this->a->publicKey())))->toBeNull()
            ->and($access->recipientsWarning($this->target, TrustedKeys::fromString($this->b->publicKey())))->toContain('not in VAULT_SIGNING_PUBLIC_KEYS');
    });

    it('are not taken for one key when the plain file and the envelope are compared', function (): void {
        file_put_contents($this->dir.'/signing.key', $this->a->seed()."\n");
        file_put_contents($this->dir.'/signing.key.age', "x\n");
        file_put_contents($this->bin.'/age', "#!/bin/sh\necho ".$this->b->seed()."\n");
        chmod($this->bin.'/age', 0755);
        $config = $this->dir.'-xdg/config-vault';
        mkdir($config, 0777, true);
        file_put_contents($config.'/identities.txt', "# name: t\nAGE-SECRET-KEY-1ABC\n");
        $identities = new AgeIdentities(new UserConfig(fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $this->dir.'-xdg' : null));
        $resolver = new SigningKeyResolver($this->dir, new AgeEnvelope($this->dir, $identities), fn (): ?string => null);

        try {
            expect(fn () => $resolver->resolveStored())->toThrow(VaultException::class, 'hold different signing keys');
        } finally {
            unlink($config.'/identities.txt');
            rmdir($config);
            rmdir($this->dir.'-xdg');
        }
    });
});
