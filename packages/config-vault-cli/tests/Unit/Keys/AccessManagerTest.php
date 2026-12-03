<?php

declare(strict_types=1);

use App\Keys\AccessManager;
use App\Keys\InitMode;
use App\Keys\KeyManager;
use App\Keys\KeyTarget;
use App\Keys\RecipientsEditor;
use App\Keys\RecipientsSignature;
use App\Keys\SigningKeyResolver;
use App\Keys\VaultLock;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-access-'.bin2hex(random_bytes(4));
    $this->bin = $this->dir.'-bin';
    mkdir($this->dir);
    mkdir($this->bin);
    $this->path = (string) getenv('PATH');
    $this->pair = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $this->pair->publicKey()."\n");
    file_put_contents($this->dir.'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'secret', $this->pair->publicKey())."\n");
    // an "age" that wraps nothing but leaves the recipients in the output, so every set gives a different envelope
    $this->fakeAge = function (string $tail = ''): void {
        file_put_contents($this->bin.'/age', "#!/bin/sh\ncat >/dev/null\n".$tail."echo '-----BEGIN AGE ENCRYPTED FILE-----'\necho \"\$@\"\n");
        chmod($this->bin.'/age', 0755);
        putenv('PATH='.$this->bin.':'.$this->path);
    };
    $this->vault = new Vault($this->dir);
    $this->target = KeyTarget::env($this->vault, 'staging');
    $this->vault->ensureGitignore();
    $this->keys = new KeyResolver($this->dir, fn (string $k): ?string => $k === 'VAULT_DECRYPTION_KEY_STAGING' ? $this->pair->secretKey() : null);
    $this->access = fn (): AccessManager => new AccessManager($this->vault, new KeyManager($this->vault, $this->keys), $this->keys);
    $this->apply = function (AccessManager $access, Recipients $new): string {
        $path = $this->dir.'/staging.recipients.json';

        return $access->apply($this->target, $new, is_file($path) ? hash('sha256', (string) file_get_contents($path)) : null);
    };
    $this->snapshot = fn (): array => array_map(fn (string $f): string => (string) file_get_contents($f), glob($this->dir.'/{staging.public.key,staging.env}', GLOB_BRACE) ?: []);
});

afterEach(function (): void {
    putenv('PATH='.$this->path);
    array_map(unlink(...), glob($this->dir.'/{*,.[!.]*}', GLOB_BRACE) ?: []);
    rmdir($this->dir);
    array_map(unlink(...), glob($this->bin.'/*') ?: []);
    rmdir($this->bin);
});

it('migrates an existing envelope: init mode, apply writes envelope, then manifest with the hash', function (): void {
    ($this->fakeAge)();
    file_put_contents($this->dir.'/staging.decrypt.key.age', "old envelope\n");
    $before = ($this->snapshot)();
    $access = ($this->access)();

    expect($access->initMode($this->target))->toBe(InitMode::Rewrap);

    $wrapped = ($this->apply)($access, Recipients::fromMap(['alice' => 'age1aaa', 'bob' => 'age1bbb']));

    expect(file_get_contents($this->dir.'/staging.decrypt.key.age'))->toBe($wrapped)
        ->and($wrapped)->toContain('-r age1aaa -r age1bbb')
        ->and(Recipients::read($this->dir.'/staging.recipients.json')->envelopeSha256())->toBe(Recipients::hashOf($wrapped))
        ->and($access->problem($this->target))->toBeNull()
        ->and(($this->snapshot)())->toBe($before)
        ->and($this->vault->check())->toBe([])
        ->and(fn () => $access->initMode($this->target))->toThrow(VaultException::class, 'already exists');
});

it('keeps a plain decrypt.key when initialising from it', function (): void {
    ($this->fakeAge)();
    file_put_contents($this->dir.'/staging.decrypt.key', $this->pair->secretKey()."\n");

    ($this->apply)(($this->access)(), Recipients::fromMap(['alice' => 'age1aaa']));

    expect(file_get_contents($this->dir.'/staging.decrypt.key'))->toBe($this->pair->secretKey()."\n");
});

it('generates for init when there is no key pair, refuses to overwrite an orphan envelope', function (): void {
    unlink($this->dir.'/staging.public.key');
    $access = ($this->access)();

    expect($access->initMode($this->target))->toBe(InitMode::Generate);

    file_put_contents($this->dir.'/staging.decrypt.key.age', 'x');
    expect(fn () => $access->initMode($this->target))->toThrow(VaultException::class, 'refusing to overwrite');
});

it('adds and removes a recipient through apply and sync repairs the envelope', function (): void {
    ($this->fakeAge)();
    $access = ($this->access)();
    ($this->apply)($access, Recipients::fromMap(['alice' => 'age1aaa']));

    ($this->apply)($access, RecipientsEditor::with($access->current($this->target), 'bob', 'age1bbb'));
    expect(array_keys($access->current($this->target)->all()))->toBe(['alice', 'bob']);

    ($this->apply)($access, RecipientsEditor::without($access->current($this->target), 'alice'));
    expect(array_keys($access->current($this->target)->all()))->toBe(['bob'])
        ->and(file_get_contents($this->dir.'/staging.decrypt.key.age'))->toContain('-r age1bbb')->not->toContain('age1aaa');
});

it('changes nothing when age fails midway', function (): void {
    ($this->fakeAge)();
    $access = ($this->access)();
    ($this->apply)($access, Recipients::fromMap(['alice' => 'age1aaa']));
    $files = fn () => [file_get_contents($this->dir.'/staging.decrypt.key.age'), file_get_contents($this->dir.'/staging.recipients.json')];
    $before = $files();

    ($this->fakeAge)("echo boom >&2\nexit 1\n");

    expect(fn () => ($this->apply)($access, RecipientsEditor::with($access->current($this->target), 'bob', 'age1bbb')))->toThrow(VaultException::class, 'age failed to encrypt')
        ->and($files())->toBe($before);
});

it('reports an interrupted write (envelope only) in check and sync repairs it', function (): void {
    ($this->fakeAge)();
    $access = ($this->access)();
    ($this->apply)($access, Recipients::fromMap(['alice' => 'age1aaa']));
    file_put_contents($this->dir.'/staging.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\nsomething else\n");

    expect($access->problem($this->target))->toContain('changed outside config-vault access')
        ->and($this->vault->check())->toHaveCount(1)->and($this->vault->check()[0])->toContain('hash mismatch')
        ->and($this->vault->check('staging'))->toHaveCount(1);

    expect(fn () => $access->sync($this->target))->toThrow(VaultException::class, 'differs from what you confirmed');

    $access->sync($this->target, $access->problem($this->target));

    expect($access->problem($this->target))->toBeNull()->and($this->vault->check())->toBe([])
        ->and(file_get_contents($this->dir.'/staging.decrypt.key.age'))->toContain('-r age1aaa');
});

it('reports a manifest without envelope and an invalid manifest', function (): void {
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['a' => 'age1aaa']), 'x'));

    expect($this->vault->check()[0])->toContain('staging.recipients.json exists but staging.decrypt.key.age does not');

    file_put_contents($this->dir.'/staging.recipients.json', '{broken');
    expect($this->vault->check()[0])->toContain('invalid file staging.recipients.json');

    file_put_contents($this->dir.'/Bad Name.recipients.json', '{}');
    expect(implode("\n", $this->vault->check()))->toContain('not a valid recipients manifest name');
    unlink($this->dir.'/Bad Name.recipients.json');
});

it('serialises on the vault lock and releases it', function (): void {
    $lock = VaultLock::acquire($this->dir);
    $other = fopen($this->dir.'/.vault-lock', 'c');

    expect(flock($other, LOCK_EX | LOCK_NB))->toBeFalse();

    $lock->release();
    $lock->release(); // idempotent

    expect(flock($other, LOCK_EX | LOCK_NB))->toBeTrue();
    fclose($other);
});

it('rewrap returns the written envelope and generate writes a manifest that matches it', function (): void {
    ($this->fakeAge)();
    $keys = new KeyManager($this->vault, $this->keys);

    $result = $keys->rewrap('staging', ['age1aaa'], $this->keys);
    expect(file_get_contents($result->path))->toBe($result->content);

    $managed = Recipients::fromMap(['alice' => 'age1aaa', 'bob' => 'age1bbb']);
    $keyResult = $keys->generate('staging', rotate: true, managed: $managed);

    expect($keyResult)->not->toBeNull()
        ->and(Recipients::read($this->dir.'/staging.recipients.json')->envelopeSha256())->toBe(Recipients::hashOf((string) file_get_contents($this->dir.'/staging.decrypt.key.age')))
        ->and(file_get_contents($this->dir.'/staging.decrypt.key.age'))->toContain('-r age1aaa -r age1bbb')
        ->and($this->vault->check())->toBe([])
        ->and($this->vault->publicKey('staging'))->toBe($keyResult->pair->publicKey())
        ->and(is_file($this->dir.'/staging.decrypt.key'))->toBeFalse();
});

it('has no problem without a manifest', function (): void {
    expect(($this->access)()->problem($this->target))->toBeNull()
        ->and(fn () => ($this->access)()->current($this->target))->toThrow(VaultException::class, 'config-vault access init');
});

it('keeps the old envelope and writes no manifest when the manifest cannot be committed', function (): void {
    ($this->fakeAge)();
    file_put_contents($this->dir.'/staging.decrypt.key.age', "old envelope\n");
    mkdir($this->dir.'/staging.recipients.json'); // a directory in the way: the rename fails
    $before = ($this->snapshot)();

    expect(fn () => ($this->access)()->apply($this->target, Recipients::fromMap(['alice' => 'age1aaa']), null))->toThrow(VaultException::class)
        ->and(file_get_contents($this->dir.'/staging.decrypt.key.age'))->toBe("old envelope\n")
        ->and(is_dir($this->dir.'/staging.recipients.json'))->toBeTrue()
        ->and(glob($this->dir.'/.vault-*'))->toBe([$this->dir.'/.vault-lock'])
        ->and(($this->snapshot)())->toBe($before);

    rmdir($this->dir.'/staging.recipients.json');
});

it('removes a new envelope again when the manifest cannot be committed', function (): void {
    ($this->fakeAge)();
    mkdir($this->dir.'/staging.recipients.json');

    expect(fn () => ($this->access)()->apply($this->target, Recipients::fromMap(['alice' => 'age1aaa']), null))->toThrow(VaultException::class)
        ->and(is_file($this->dir.'/staging.decrypt.key.age'))->toBeFalse();

    rmdir($this->dir.'/staging.recipients.json');
});

it('aborts when the manifest changed after it was planned', function (): void {
    ($this->fakeAge)();
    $access = ($this->access)();
    ($this->apply)($access, Recipients::fromMap(['alice' => 'age1aaa']));
    $planned = $access->current($this->target);
    $plan = RecipientsEditor::with($planned, 'bob', 'age1bbb');

    // someone edits the manifest while the user is confirming
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['mallory' => 'age1mmm']), 'x'));
    $files = [file_get_contents($this->dir.'/staging.decrypt.key.age'), file_get_contents($this->dir.'/staging.recipients.json')];

    expect(fn () => $access->apply($this->target, $plan, $planned->fileSha256()))->toThrow(VaultException::class, 'changed while you were confirming')
        ->and([file_get_contents($this->dir.'/staging.decrypt.key.age'), file_get_contents($this->dir.'/staging.recipients.json')])->toBe($files);

    // init expects no manifest at all
    expect(fn () => $access->apply($this->target, $plan, null))->toThrow(VaultException::class, 'changed while you were confirming');
});

it('does not take the lock while the private key is looked up', function (): void {
    ($this->fakeAge)();
    $lockFree = null;
    $keys = new KeyResolver($this->dir, function (string $k) use (&$lockFree): ?string {
        if ($k === 'VAULT_DECRYPTION_KEY_STAGING') {
            $other = fopen($this->dir.'/.vault-lock', 'c');
            $lockFree = flock($other, LOCK_EX | LOCK_NB);
            fclose($other);

            return $this->pair->secretKey();
        }

        return null;
    });
    $access = new AccessManager($this->vault, new KeyManager($this->vault, $keys), $keys);
    $access->apply($this->target, Recipients::fromMap(['alice' => 'age1aaa']), null);

    expect($lockFree)->toBeTrue();
});

it('refuses to rewrap or regenerate a managed environment without the manifest', function (): void {
    ($this->fakeAge)();
    ($this->apply)(($this->access)(), Recipients::fromMap(['alice' => 'age1aaa']));
    $keys = new KeyManager($this->vault, $this->keys);
    $state = file_get_contents($this->dir.'/staging.decrypt.key.age');

    expect(fn () => $keys->rewrap('staging', ['age1bbb'], $this->keys))->toThrow(VaultException::class, 'managed')
        ->and(fn () => $keys->generate('staging', rotate: true, ageRecipients: ['age1bbb']))->toThrow(VaultException::class, 'managed')
        ->and(fn () => $keys->generate('staging', force: true))->toThrow(VaultException::class, 'managed')
        ->and(file_get_contents($this->dir.'/staging.decrypt.key.age'))->toBe($state);
});

it('resolves the key of an unmanaged rewrap before it takes the lock', function (): void {
    ($this->fakeAge)();
    $lockFree = null;
    $keys = new KeyResolver($this->dir, function (string $k) use (&$lockFree): ?string {
        if ($k === 'VAULT_DECRYPTION_KEY_STAGING') {
            $other = fopen($this->dir.'/.vault-lock', 'c');
            $lockFree = flock($other, LOCK_EX | LOCK_NB);
            fclose($other);

            return $this->pair->secretKey();
        }

        return null;
    });

    (new KeyManager($this->vault, $keys))->rewrap('staging', ['age1bbb'], $keys);

    expect($lockFree)->toBeTrue();
});

it('creates the gitignore before the lock file', function (): void {
    ($this->fakeAge)();
    unlink($this->dir.'/.gitignore');

    (new KeyManager($this->vault, $this->keys))->rewrap('staging', ['age1bbb'], $this->keys);

    expect($this->vault->missingGitignorePatterns())->toBe([]);
});

it('counts the recipient stanzas of a real envelope without any key and flags a manifest-only edit', function (): void {
    $age = trim((string) shell_exec('command -v age'));

    if ($age === '') {
        $this->markTestSkipped('age is not installed');
    }

    $recipient = fn (): string => trim((string) shell_exec('age-keygen 2>&1 | sed -n "s/^# public key: //p"'));
    [$one, $two] = [$recipient(), $recipient()];
    $wrap = fn (array $r): string => (string) shell_exec('echo secret | age -e -a '.implode(' ', array_map(fn (string $x): string => '-r '.escapeshellarg($x), $r)));
    $envelope = $wrap([$one, $two]);

    expect(Recipients::stanzaCount($envelope))->toBe(2)
        ->and(Recipients::stanzaCount($wrap([$one])))->toBe(1)
        ->and(Recipients::stanzaCount(str_replace("\n", "\r\n", $envelope)))->toBe(2)
        ->and(Recipients::stanzaCount('not an envelope'))->toBeNull()
        ->and(Recipients::stanzaCount("-----BEGIN AGE ENCRYPTED FILE-----\n!!!\n-----END AGE ENCRYPTED FILE-----\n"))->toBeNull();

    // the manifest lists a third recipient although the envelope was not re-wrapped: hash fine, count differs
    file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope);
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['a' => $one, 'b' => $two, 'mallory' => 'age1mmm']), $envelope));

    expect(($this->access)()->problem($this->target))->toContain('wrapped for 2 recipient(s), but staging.recipients.json lists 3')->not->toContain('config-vault access sync')
        ->and($this->vault->check()[0])->toContain('wrapped for 2 recipient(s)');

    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['a' => $one, 'b' => $two]), $envelope));
    expect(($this->access)()->problem($this->target))->toBeNull();
});

it('reports the count mismatch together with the hash mismatch and never recommends sync for it', function (): void {
    $age = trim((string) shell_exec('command -v age'));

    if ($age === '') {
        $this->markTestSkipped('age is not installed');
    }

    $recipient = fn (): string => trim((string) shell_exec('age-keygen 2>&1 | sed -n "s/^# public key: //p"'));
    [$one, $two] = [$recipient(), $recipient()];
    $envelope = (string) shell_exec('echo secret | age -e -a -r '.escapeshellarg($one).' -r '.escapeshellarg($two));
    file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope);
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['a' => $one, 'b' => $two]), $envelope));

    // an attacker appends a newline to the .age (hash mismatch) and adds a recipient to the manifest (count mismatch)
    file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope."\n");
    file_put_contents($this->dir.'/staging.recipients.json', preg_replace('/"b":/', '"mallory": "age1mmm", "b":', (string) file_get_contents($this->dir.'/staging.recipients.json')));

    $problem = ($this->access)()->problem($this->target);

    expect($problem)->toContain('hash mismatch')->toContain('wrapped for 2 recipient(s), but staging.recipients.json lists 3')
        ->not->toContain('config-vault access sync')->toContain('Review');

    // the hash alone (the usual interrupted write) still points to sync
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['a' => $one, 'b' => $two]), $envelope));

    expect(($this->access)()->problem($this->target))->toContain('hash mismatch')->toContain('config-vault access sync')->not->toContain('lists 3');
});

it('manages the signing key: no manifest yet, init mode follows the key files, apply needs the signing resolver', function (): void {
    $access = ($this->access)();
    $signing = KeyTarget::signing($this->vault);

    expect($access->find($signing))->toBeNull()
        ->and($access->problem($signing))->toBeNull()
        ->and(fn () => $access->current($signing))->toThrow(VaultException::class, 'Vault: signing.key has no recipients manifest (vault/signing.key.recipients.json). Create it with `config-vault access init signing.key <name>=<recipient>...`.')
        ->and($access->initMode($signing))->toBe(InitMode::Generate)
        ->and(fn () => $access->apply($signing, Recipients::fromMap(['alice' => 'age1aaa']), null))->toThrow(LogicException::class, 'needs a SigningKeyResolver');

    file_put_contents($this->dir.'/signing.key', "x\n");
    expect($access->initMode($signing))->toBe(InitMode::Rewrap);
    unlink($this->dir.'/signing.key');

    file_put_contents($this->dir.'/signing.key.age', "x\n"); // an envelope alone is a key too
    expect($access->initMode($signing))->toBe(InitMode::Rewrap);

    file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), "x\n"));
    expect(fn () => $access->initMode($signing))->toThrow(VaultException::class, 'already exists');
});

it('wraps the seed of the resolved signing key, leaving the environment key alone', function (): void {
    file_put_contents($this->bin.'/age', "#!/bin/sh\ncat > {$this->dir}-seed\necho '-----BEGIN AGE ENCRYPTED FILE-----'\necho \"\$@\"\n");
    chmod($this->bin.'/age', 0755);
    putenv('PATH='.$this->bin.':'.$this->path);
    $key = SigningKey::generate();
    $signing = KeyTarget::signing($this->vault);
    file_put_contents($this->dir.'/signing.key', $key->seed()."\n");
    $other = SigningKey::generate();
    $resolver = new SigningKeyResolver($this->dir, null, fn (string $k): ?string => $k === 'VAULT_SIGNING_KEY' ? $other->seed() : null); // never used for a re-wrap
    $access = new AccessManager($this->vault, new KeyManager($this->vault, $this->keys), $this->keys, $resolver);

    $wrapped = $access->apply($signing, Recipients::fromMap(['alice' => 'age1aaa']), null);

    expect($wrapped)->toContain('-r age1aaa')
        ->and(trim((string) file_get_contents($this->dir.'-seed')))->toBe($key->seed())
        ->and(file_get_contents($this->dir.'/signing.key.age'))->toBe($wrapped)
        ->and(Recipients::read($this->dir.'/signing.key.recipients.json')->envelopeSha256())->toBe(Recipients::hashOf($wrapped))
        ->and(file($this->dir.'/.gitignore', FILE_IGNORE_NEW_LINES))->toContain('signing.key')
        ->and(is_file($this->dir.'/staging.decrypt.key.age'))->toBeFalse()
        ->and(RecipientsSignature::status($signing, $key))->toBe('valid')
        ->and(RecipientsSignature::status($signing, $other))->toBe('invalid');

    @unlink($this->dir.'-seed');
});

it('says what to do when the signing key cannot be found while wrapping it', function (): void {
    ($this->fakeAge)();
    $resolver = new SigningKeyResolver($this->dir, null, fn (): ?string => null);
    $access = new AccessManager($this->vault, new KeyManager($this->vault, $this->keys), $this->keys, $resolver);

    expect(fn () => $access->apply(KeyTarget::signing($this->vault), Recipients::fromMap(['alice' => 'age1aaa']), null))
        ->toThrow(VaultException::class, 'there is no stored signing key');
    expect(is_file($this->dir.'/signing.key.age'))->toBeFalse();

    // a key in the environment is not a stored key
    $env = SigningKey::generate();
    $resolver = new SigningKeyResolver($this->dir, null, fn (string $k): ?string => $k === 'VAULT_SIGNING_KEY' ? $env->seed() : null);
    $access = new AccessManager($this->vault, new KeyManager($this->vault, $this->keys), $this->keys, $resolver);

    expect(fn () => $access->apply(KeyTarget::signing($this->vault), Recipients::fromMap(['alice' => 'age1aaa']), null))
        ->toThrow(VaultException::class, 'never takes the key from VAULT_SIGNING_KEY');
});

it('warns about a signing recipient list that is unsigned, re-signed by nobody or from an untrusted key', function (): void {
    ($this->fakeAge)();
    $key = SigningKey::generate();
    $signing = KeyTarget::signing($this->vault);
    file_put_contents($this->dir.'/signing.key', $key->seed()."\n");
    file_put_contents($this->dir.'/signing.key.age', "x\n");
    file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), "x\n"));
    $access = new AccessManager($this->vault, new KeyManager($this->vault, $this->keys), $this->keys, new SigningKeyResolver($this->dir, null, fn (): ?string => null));

    expect($access->recipientsWarning($signing))->toContain('is missing');

    file_put_contents(RecipientsSignature::path($signing), RecipientsSignature::sign($key, (string) file_get_contents($signing->recipientsPath())));
    expect($access->recipientsWarning($signing))->toBeNull();

    // someone swaps a recipient string
    file_put_contents($signing->recipientsPath(), str_replace('age1aaa', 'age1mmm', (string) file_get_contents($signing->recipientsPath())));
    expect($access->recipientsWarning($signing))->toContain('changed by someone without the signing key');

    // CRLF normalisation does not invalidate a signature
    file_put_contents(RecipientsSignature::path($signing), RecipientsSignature::sign($key, (string) file_get_contents($signing->recipientsPath())));
    file_put_contents($signing->recipientsPath(), str_replace("\n", "\r\n", (string) file_get_contents($signing->recipientsPath())));
    expect($access->recipientsWarning($signing))->toBeNull()
        ->and($access->recipientsWarning($signing, TrustedKeys::fromString(SigningKey::generate()->publicKey())))->toContain('not in VAULT_SIGNING_PUBLIC_KEYS');
});

it('reports an inconsistent signing manifest with the signing file names', function (): void {
    file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), 'x'));

    expect(($this->access)()->problem(KeyTarget::signing($this->vault)))
        ->toBe('Vault: signing.key.recipients.json exists but signing.key.age does not (run `config-vault access sync signing.key`, or init again after deleting the manifest).');
});
