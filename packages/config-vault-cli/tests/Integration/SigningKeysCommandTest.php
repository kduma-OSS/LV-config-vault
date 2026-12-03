<?php

declare(strict_types=1);

use App\Keys\KeyTarget;
use App\Keys\RecipientsEditor;
use App\Keys\RecipientsSignature;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Vault;

require_once __DIR__.'/VaultCommandTestCase.php';
require_once __DIR__.'/AgeHelpers.php';

beforeEach(function (): void {
    vaultTestSetup();
    $this->dir = vaultTestDir();
    $this->read = fn (string $file): string => (string) file_get_contents($this->dir.'/'.$file);
    $this->setEnv = function (string $name, string $value): void {
        Env::getRepository()->set($name, $value);
    };
});
afterEach(fn () => vaultTestTeardown());

it('generates a signing key: gitignore first, mode 0600, base64 seed, public key printed', function (): void {
    $this->artisan('keys', ['env' => 'signing.key'])
        ->expectsOutputToContain('Generated the signing key')
        ->expectsOutputToContain('Public key: ')
        ->expectsOutputToContain('VAULT_SIGNING_PUBLIC_KEYS')
        ->expectsOutputToContain('config-vault sign --all')
        ->assertSuccessful();

    $key = SigningKey::fromSeed(($this->read)('signing.key'));

    expect(fileperms($this->dir.'/signing.key') & 0777)->toBe(0600)
        ->and(($this->read)('signing.key'))->toBe($key->seed()."\n")
        ->and(strlen(trim(($this->read)('signing.key'))))->toBe(44)
        ->and(file($this->dir.'/.gitignore', FILE_IGNORE_NEW_LINES))->toContain('signing.key')
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('writes the .gitignore pattern before the key exists', function (): void {
    unlink($this->dir.'/.gitignore');
    $seen = null;
    $this->artisan('keys', ['env' => 'signing.key'])->assertSuccessful();

    // the pattern is in a file that existed before the key was created: the key file is newer or equal
    expect(file($this->dir.'/.gitignore', FILE_IGNORE_NEW_LINES))->toContain('signing.key', '*.decrypt.key')
        ->and(filemtime($this->dir.'/.gitignore'))->toBeLessThanOrEqual(filemtime($this->dir.'/signing.key'));
});

it('never prints the seed', function (): void {
    $this->artisan('keys', ['env' => 'signing.key'])->assertSuccessful();
    $seed = trim(($this->read)('signing.key'));

    $this->artisan('keys', ['env' => 'signing.key', '--force' => true])
        ->doesntExpectOutputToContain($seed)
        ->expectsConfirmation('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?', 'yes')
        ->assertSuccessful();

    expect(trim(($this->read)('signing.key')))->not->toBe($seed);
});

it('wraps the key with age recipients and writes only the envelope', function (): void {
    vaultTestSigningAge();

    $this->artisan('keys', ['env' => 'signing.key', '--wrap-age' => ['age1aaa', 'age1bbb']])
        ->expectsOutputToContain('signing.key.age')
        ->expectsOutputToContain('access init signing.key')
        ->assertSuccessful();

    $stdin = trim((string) file_get_contents($this->dir.'-bin/stdin'));

    expect(($this->read)('signing.key.age'))->toContain('BEGIN AGE ENCRYPTED FILE')->toContain('-r age1aaa -r age1bbb')
        ->and(is_file($this->dir.'/signing.key'))->toBeFalse()
        ->and(is_file($this->dir.'/signing.key.recipients.json'))->toBeFalse() // like an environment: `access init` makes the manifest
        ->and(SigningKey::fromSeed($stdin)->publicKey())->toBeString() // age was fed a valid seed
        ->and(file($this->dir.'/.gitignore', FILE_IGNORE_NEW_LINES))->toContain('signing.key')
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('refuses --wrap-age with an empty value', function (): void {
    $this->artisan('keys', ['env' => 'signing.key', '--wrap-age' => ['']])->assertFailed();

    expect(is_file($this->dir.'/signing.key'))->toBeFalse();
});

it('refuses to overwrite an existing key without --force', function (string $existing): void {
    file_put_contents($this->dir.'/'.$existing, 'old');

    $this->artisan('keys', ['env' => 'signing.key'])->expectsOutputToContain('already exists')->assertFailed();

    expect(($this->read)($existing))->toBe('old');
})->with(['signing.key', 'signing.key.age']);

it('overwrites with --force only after the confirmation', function (): void {
    $this->artisan('keys', ['env' => 'signing.key'])->assertSuccessful();
    $old = ($this->read)('signing.key');

    $this->artisan('keys', ['env' => 'signing.key', '--force' => true])
        ->expectsConfirmation('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?', 'no')
        ->assertFailed();

    expect(($this->read)('signing.key'))->toBe($old);

    $this->artisan('keys', ['env' => 'signing.key', '--force' => true])
        ->expectsConfirmation('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?', 'yes')
        ->assertSuccessful();

    expect(($this->read)('signing.key'))->not->toBe($old);
});

it('does not keep an old envelope with --force without --wrap-age, and removes a plain key that would shadow a new envelope', function (): void {
    vaultTestSigningAge();
    file_put_contents($this->dir.'/signing.key.age', 'old');

    $this->artisan('keys', ['env' => 'signing.key', '--force' => true])
        ->expectsOutputToContain('would keep the old key')
        ->assertFailed();

    unlink($this->dir.'/signing.key.age');
    file_put_contents($this->dir.'/signing.key', SigningKey::generate()->seed()."\n");

    $this->artisan('keys', ['env' => 'signing.key', '--force' => true, '--wrap-age' => ['age1aaa']])
        ->expectsConfirmation('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?', 'yes')
        ->expectsOutputToContain('belonged to the old key and was removed')
        ->assertSuccessful();

    expect(is_file($this->dir.'/signing.key'))->toBeFalse()->and(is_file($this->dir.'/signing.key.age'))->toBeTrue();
});

it('refuses --show and --rotate with guidance', function (): void {
    $this->artisan('keys', ['env' => 'signing.key', '--show' => true])->expectsOutputToContain('never printed')->assertFailed();
    $this->artisan('keys', ['env' => 'signing.key', '--rotate' => true])
        ->expectsOutputToContain('--force')
        ->expectsOutputToContain('VAULT_SIGNING_PUBLIC_KEYS')
        ->expectsOutputToContain('sign --all')
        ->assertFailed();

    expect(is_file($this->dir.'/signing.key'))->toBeFalse();
});

it('prints only the public key with --public, on stdout', function (): void {
    $key = SigningKey::generate();
    file_put_contents($this->dir.'/signing.key', $key->seed()."\n");

    $code = Artisan::call('keys', ['env' => 'signing.key', '--public' => true]);

    expect($code)->toBe(0)->and(Artisan::output())->toBe($key->publicKey()."\n");
});

it('prints the public key of an envelope-only key and sends the prompt note to stderr', function (): void {
    $key = SigningKey::generate();
    vaultTestSigningAge($key->seed());
    file_put_contents($this->dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");

    $code = Artisan::call('keys', ['env' => 'signing.key', '--public' => true]);

    // (the real stdout/stderr split is in tests/Feature/SigningTest.php: here both go to one buffer)
    expect($code)->toBe(0)->and(Artisan::output())->toContain($key->publicKey()."\n");
});

it('fails --public without a key', function (): void {
    $code = Artisan::call('keys', ['env' => 'signing.key', '--public' => true]);

    expect($code)->toBe(1)->and(Artisan::output())->toContain('there is no signing key');
});

it('refuses --public for an environment and next to other options', function (): void {
    $this->artisan('keys', ['env' => 'staging', '--public' => true])->expectsOutputToContain('only for signing.key')->assertFailed();
    $this->artisan('keys', ['env' => 'signing.key', '--public' => true, '--force' => true])->assertFailed();
});

it('re-wraps the signing key for new recipients through the resolver', function (): void {
    $key = SigningKey::generate();
    vaultTestSigningAge($key->seed());
    file_put_contents($this->dir.'/signing.key.age', "old\n");

    $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true, '--wrap-age' => ['age1ccc']])
        ->expectsOutputToContain('Resolving the signing key')
        ->expectsOutputToContain('Re-wrapped the signing key for 1 recipient(s)')
        ->assertSuccessful();

    expect(($this->read)('signing.key.age'))->toContain('-r age1ccc')
        ->and(trim((string) file_get_contents($this->dir.'-bin/stdin')))->toBe($key->seed());
});

it('needs recipients to re-wrap and a key to re-wrap', function (): void {
    $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true])->expectsOutputToContain('--wrap-age')->assertFailed();
    $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true, '--wrap-age' => ['age1aaa']])->expectsOutputToContain('there is no stored signing key')->assertFailed();
});

it('re-wraps a managed signing key from its manifest', function (): void {
    $key = SigningKey::generate();
    vaultTestSigningAge($key->seed());
    $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n";
    file_put_contents($this->dir.'/signing.key.age', $envelope);
    file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa', 'bob' => 'age1bbb']), $envelope));
    file_put_contents($this->dir.'/'.RecipientsSignature::FILE, RecipientsSignature::sign($key, ($this->read)('signing.key.recipients.json')));
    $sha = hash('sha256', ($this->read)('signing.key.age'));

    $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true])
        ->expectsOutputToContain('Recipients that will be able to read the signing key (2)')
        ->expectsOutputToContain('not covered by any signature')
        ->expectsConfirmation('Re-wrap the signing key for exactly these 2 recipient(s)?', 'yes')
        ->expectsOutputToContain('Re-wrapped the signing key for the 2 recipient(s) of vault/signing.key.recipients.json')
        ->assertSuccessful();

    expect(($this->read)('signing.key.age'))->toContain('-r age1aaa -r age1bbb')->and(hash('sha256', ($this->read)('signing.key.age')))->not->toBe($sha)
        ->and(RecipientsSignature::status(KeyTarget::signing(new Vault($this->dir)), $key))->toBe('valid')
        ->and(Recipients::read($this->dir.'/signing.key.recipients.json')->envelopeSha256())->toBe(Recipients::hashOf(($this->read)('signing.key.age')))
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('refuses --rewrap together with --force', function (): void {
    $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true, '--force' => true])->assertFailed();
});

it('still handles an environment named signing next to the signing key', function (): void {
    $this->artisan('keys', ['env' => 'signing'])->expectsOutputToContain('Generated key pair for "signing"')->assertSuccessful();
    $this->artisan('keys', ['env' => 'signing.key'])->assertSuccessful();

    $dir = $this->dir;
    expect(is_file($dir.'/signing.public.key'))->toBeTrue()
        ->and(is_file($dir.'/signing.decrypt.key'))->toBeTrue()
        ->and(is_file($dir.'/signing.key'))->toBeTrue()
        ->and(KeyPair::fromSecretKey(file_get_contents($dir.'/signing.decrypt.key'))->publicKey())->toBe(trim(file_get_contents($dir.'/signing.public.key')))
        ->and((new Vault($dir))->check())->toBe([]);
});

it('still rejects names that are not environments', function (): void {
    $this->artisan('keys', ['env' => 'signing.keys'])->assertFailed();
    $this->artisan('keys', ['env' => 'Signing.key'])->assertFailed();
});

it('notes a stale signature after rotating the keys of a signed environment', function (): void {
    $this->artisan('keys', ['env' => 'dev'])->assertSuccessful();
    file_put_contents($this->dir.'/dev.env', 'A='.KeyPair::seal('dev', 'A', 'one', trim(($this->read)('dev.public.key')))."\n");
    $this->artisan('keys', ['env' => 'signing.key'])->assertSuccessful();
    $this->artisan('sign', ['env' => 'dev'])->assertSuccessful();

    $this->artisan('keys', ['env' => 'dev', '--rotate' => true])
        ->expectsOutputToContain('vault/dev.sig no longer matches the vault')
        ->assertSuccessful();
});

it('does not note anything when the environment was never signed', function (): void {
    $this->artisan('keys', ['env' => 'dev'])->doesntExpectOutputToContain('no longer matches')->assertSuccessful();
});

it('keeps the stored key when VAULT_SIGNING_KEY holds another one: --rewrap, and the kid is printed', function (): void {
    $key = SigningKey::generate();
    vaultTestSigningAge($key->seed());
    file_put_contents($this->dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n");
    ($this->setEnv)('VAULT_SIGNING_KEY', SigningKey::generate()->seed());

    $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true, '--wrap-age' => ['age1aaa']])
        ->expectsOutputToContain('Re-wrapping the signing key with key id '.$key->keyId())
        ->assertSuccessful();

    expect(trim((string) file_get_contents($this->dir.'-bin/stdin')))->toBe($key->seed());
});

it('refuses to re-wrap when vault/signing.key and signing.key.age hold different keys', function (): void {
    $key = SigningKey::generate();
    vaultTestSigningAge($key->seed());
    file_put_contents($this->dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n");
    file_put_contents($this->dir.'/signing.key', SigningKey::generate()->seed()."\n");

    $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true, '--wrap-age' => ['age1aaa']])
        ->expectsOutputToContain('hold different signing keys')
        ->assertFailed();

    expect(is_file($this->dir.'-bin/stdin'))->toBeFalse();
});

it('names the signing key when age fails to encrypt it', function (): void {
    $key = SigningKey::generate();
    vaultTestSigningAge($key->seed());
    file_put_contents($this->dir.'/signing.key', $key->seed()."\n");
    file_put_contents($this->dir.'-bin/fail', '');

    $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true, '--wrap-age' => ['age1aaa']])
        ->expectsOutputToContain('age failed to encrypt the signing key')
        ->assertFailed();
});

describe('replacing a signing key that cannot be read here', function (): void {
    beforeEach(function (): void {
        $key = SigningKey::generate();
        vaultTestSigningAge($key->seed());
        $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n";
        file_put_contents($this->dir.'/signing.key.age', $envelope);
        file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
        file_put_contents($this->dir.'/'.RecipientsSignature::FILE, RecipientsSignature::sign($key, ($this->read)('signing.key.recipients.json')));
        // age can no longer decrypt (a lost YubiKey, a missing identity)
        $bin = $this->dir.'-bin';
        file_put_contents($bin.'/age', "#!/bin/sh\nif [ \"\$1\" = \"-d\" ]; then echo 'no identity matched' >&2; exit 1; fi\ncat > {$bin}/stdin\necho '-----BEGIN AGE ENCRYPTED FILE-----'\necho \"\$@\"\n");
    });

    it('asks the strong confirmation, then generates a new key', function (): void {
        $this->artisan('keys', ['env' => 'signing.key', '--force' => true])
            ->expectsOutputToContain('the recipient list is NOT authenticated (the current signing key cannot be read here')
            ->expectsConfirmation('The recipient list is NOT authenticated. I reviewed every recipient above and want to re-wrap the signing key for exactly these 1 recipient(s)?', 'yes')
            ->expectsConfirmation('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?', 'yes')
            ->assertSuccessful();

        expect(trim((string) file_get_contents($this->dir.'-bin/stdin')))->toHaveLength(44);
    });

    it('refuses without a terminal', function (): void {
        $before = ($this->read)('signing.key.age');

        $this->artisan('keys', ['env' => 'signing.key', '--force' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Cannot ask for confirmation')
            ->assertFailed();

        expect(($this->read)('signing.key.age'))->toBe($before);
    });

    it('still fails a re-wrap, which needs the stored key', function (): void {
        $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true])->assertFailed();
    });
});

it('names vault/signing.key, not the envelope, when the plain key is the stored one', function (): void {
    $key = SigningKey::generate();
    vaultTestSigningAge($key->seed());
    unlink($GLOBALS['vault_test_isolation']['config'].'/config-vault/identities.txt'); // the envelope cannot be tried here
    $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n";
    file_put_contents($this->dir.'/signing.key.age', $envelope);
    file_put_contents($this->dir.'/signing.key', $key->seed()."\n");
    file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
    file_put_contents($this->dir.'/'.RecipientsSignature::FILE, RecipientsSignature::sign($key, ($this->read)('signing.key.recipients.json')));
    ($this->setEnv)('VAULT_SIGNING_PUBLIC_KEYS', SigningKey::generate()->publicKey());

    $this->artisan('keys', ['env' => 'signing.key', '--rewrap' => true])
        ->expectsOutputToContain('vault/signing.key may have been replaced')
        ->expectsConfirmation('The recipient list is NOT authenticated. I reviewed every recipient above and want to re-wrap the signing key for exactly these 1 recipient(s)?', 'no')
        ->assertFailed();
});

it('lists the recipients signature in the commit hint when it replaces a managed key', function (): void {
    $key = SigningKey::generate();
    vaultTestSigningAge($key->seed());
    $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n";
    file_put_contents($this->dir.'/signing.key.age', $envelope);
    file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
    file_put_contents($this->dir.'/'.RecipientsSignature::FILE, RecipientsSignature::sign($key, ($this->read)('signing.key.recipients.json')));

    $this->artisan('keys', ['env' => 'signing.key', '--force' => true])
        ->expectsConfirmation('Re-wrap the signing key for exactly these 1 recipient(s)?', 'yes')
        ->expectsConfirmation('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?', 'yes')
        ->expectsOutputToContain('commit it together with vault/signing.key.age and vault/signing.key.recipients.signature')
        ->assertSuccessful();
});

it('tells to keep the old public key in the anchor until the re-signed release is deployed', function (): void {
    Artisan::call('keys', ['env' => 'signing.key', '--rotate' => true]);
    $output = preg_replace('/\s+/', ' ', Artisan::output());

    expect(strpos($output, 'next to the old one (keep the old one)'))->toBeInt()
        ->and(strpos($output, 'sign --all'))->toBeGreaterThan(strpos($output, 'keep the old one'))
        ->and(strpos($output, 'only then remove the old public key from VAULT_SIGNING_PUBLIC_KEYS'))->toBeGreaterThan(strpos($output, 'sign --all'));
});

it('warns after --force that VAULT_SIGNING_KEY takes precedence over the new key', function (): void {
    $old = SigningKey::generate();
    file_put_contents($this->dir.'/signing.key', $old->seed()."\n");
    ($this->setEnv)('VAULT_SIGNING_KEY', $old->seed());

    $this->artisan('keys', ['env' => 'signing.key', '--force' => true])
        ->expectsConfirmation('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?', 'yes')
        ->expectsOutputToContain('VAULT_SIGNING_KEY(_COMMAND) is set (VAULT_SIGNING_KEY) and takes precedence: `sign` would use that key (kid '.$old->keyId().'), not the new one (kid ')
        ->assertSuccessful();
});

it('names the command variable without running it when --force leaves it set', function (): void {
    file_put_contents($this->dir.'/signing.key', SigningKey::generate()->seed()."\n");
    ($this->setEnv)('VAULT_SIGNING_KEY_COMMAND', 'touch '.$this->dir.'/ran');

    $this->artisan('keys', ['env' => 'signing.key', '--force' => true])
        ->expectsConfirmation('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?', 'yes')
        ->expectsOutputToContain('VAULT_SIGNING_KEY(_COMMAND) is set (VAULT_SIGNING_KEY_COMMAND) and takes precedence: `sign` would use that key, not the new one')
        ->assertSuccessful();

    expect(is_file($this->dir.'/ran'))->toBeFalse();
});

it('does not warn after --force when no signing variable is set', function (): void {
    file_put_contents($this->dir.'/signing.key', SigningKey::generate()->seed()."\n");

    $this->artisan('keys', ['env' => 'signing.key', '--force' => true])
        ->expectsConfirmation('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?', 'yes')
        ->doesntExpectOutputToContain('takes precedence')
        ->assertSuccessful();
});

it('warns in sign when VAULT_SIGNING_KEY is not the key stored on disk', function (): void {
    $stored = SigningKey::generate();
    $other = SigningKey::generate();
    file_put_contents($this->dir.'/signing.key', $stored->seed()."\n");
    file_put_contents($this->dir.'/dev.env', "APP_NAME=Dev\n");
    (new Vault($this->dir))->ensureGitignore([Vault::SIGNING_KEY_PATTERN]);
    ($this->setEnv)('VAULT_SIGNING_KEY', $other->seed());
    ($this->setEnv)('VAULT_SIGNING_PUBLIC_KEYS', $other->publicKey());

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('would use that key (kid '.$other->keyId().'), not the stored one (kid '.$stored->keyId().')')
        ->assertSuccessful();
});
