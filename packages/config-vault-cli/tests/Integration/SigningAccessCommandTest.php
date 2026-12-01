<?php

declare(strict_types=1);

use App\Keys\KeyTarget;
use App\Keys\RecipientsEditor;
use App\Keys\RecipientsSignature;
use Illuminate\Support\Env;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Vault;

require_once __DIR__.'/VaultCommandTestCase.php';
require_once __DIR__.'/AgeHelpers.php';

beforeEach(function (): void {
    vaultTestSetup();
    $this->dir = vaultTestDir();
    $this->key = SigningKey::generate();
    vaultTestSigningAge($this->key->seed());
    (new Vault($this->dir))->ensureGitignore([Vault::SIGNING_KEY_PATTERN]);
    $this->read = fn (string $file): string => (string) file_get_contents($this->dir.'/'.$file);
    $this->managed = function (array $map = ['alice' => 'age1aaa', 'bob' => 'age1bbb']): void {
        $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n";
        file_put_contents($this->dir.'/signing.key.age', $envelope);
        file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap($map), $envelope));
        file_put_contents($this->dir.'/'.RecipientsSignature::FILE, RecipientsSignature::sign($this->key, (string) file_get_contents($this->dir.'/signing.key.recipients.json')));
    };
});
afterEach(fn () => vaultTestTeardown());

it('lists the recipients of the signing key', function (): void {
    ($this->managed)();

    $this->artisan('access', ['action' => 'list', 'env' => 'signing.key'])
        ->expectsOutputToContain('alice  age1aaa')
        ->expectsOutputToContain('bob    age1bbb')
        ->assertSuccessful();
});

it('says what is missing when there is no manifest', function (): void {
    $this->artisan('access', ['action' => 'list', 'env' => 'signing.key'])
        ->expectsOutputToContain('signing.key has no recipients manifest (vault/signing.key.recipients.json)')
        ->assertFailed();
});

it('migrates an existing plain signing key with init: the seed is wrapped, the manifest written', function (): void {
    file_put_contents($this->dir.'/signing.key', $this->key->seed()."\n");

    $this->artisan('access', ['action' => 'init', 'env' => 'signing.key', 'args' => ['bob=age1bbb', 'alice=age1aaa']])
        ->expectsOutputToContain('Recipients that will be able to read the signing key (2)')
        ->expectsOutputToContain('alice  age1aaa')
        ->expectsOutputToContain('not covered by any signature')
        ->expectsConfirmation('Re-wrap the signing key for exactly these 2 recipient(s)?', 'yes')
        ->expectsOutputToContain('The signing key is now managed through vault/signing.key.recipients.json.')
        ->expectsOutputToContain('still exists in plain text')
        ->assertSuccessful();

    $manifest = Recipients::read($this->dir.'/signing.key.recipients.json');

    expect($manifest->all())->toBe(['alice' => 'age1aaa', 'bob' => 'age1bbb'])
        ->and($manifest->envelopeSha256())->toBe(Recipients::hashOf(($this->read)('signing.key.age')))
        ->and(($this->read)('signing.key.age'))->toContain('-r age1aaa -r age1bbb')
        ->and(trim((string) file_get_contents($this->dir.'-bin/stdin')))->toBe($this->key->seed())
        ->and(($this->read)('signing.key'))->toBe($this->key->seed()."\n")
        ->and(file($this->dir.'/.gitignore', FILE_IGNORE_NEW_LINES))->toContain('signing.key')
        ->and(RecipientsSignature::status(KeyTarget::signing(new Vault($this->dir)), $this->key))->toBe('valid')
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('generates the key with init when there is none: only the envelope and the manifest are written', function (): void {
    $this->artisan('access', ['action' => 'init', 'env' => 'signing.key', 'args' => ['alice=age1aaa']])
        ->expectsConfirmation('Re-wrap the signing key for exactly these 1 recipient(s)?', 'yes')
        ->expectsOutputToContain('Generated the signing key')
        ->expectsOutputToContain('Public key: ')
        ->expectsOutputToContain('commit it together with vault/signing.key.age')
        ->assertSuccessful();

    $seed = trim((string) file_get_contents($this->dir.'-bin/stdin'));

    expect(is_file($this->dir.'/signing.key'))->toBeFalse()
        ->and(SigningKey::fromSeed($seed)->keyId())->toHaveLength(8)
        ->and(Recipients::read($this->dir.'/signing.key.recipients.json')->envelopeSha256())->toBe(Recipients::hashOf(($this->read)('signing.key.age')))
        ->and(file($this->dir.'/.gitignore', FILE_IGNORE_NEW_LINES))->toContain('signing.key')
        ->and(RecipientsSignature::status(KeyTarget::signing(new Vault($this->dir)), SigningKey::fromSeed($seed)))->toBe('valid')
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('refuses init when the manifest exists', function (): void {
    ($this->managed)();

    $this->artisan('access', ['action' => 'init', 'env' => 'signing.key', 'args' => ['alice=age1aaa'], '--force' => true])
        ->expectsOutputToContain('vault/signing.key.recipients.json already exists')
        ->assertFailed();
});

it('adds a recipient after showing the complete list, wrapping the resolved seed', function (): void {
    ($this->managed)();

    $this->artisan('access', ['action' => 'add', 'env' => 'signing.key', 'args' => ['carol-backup', 'age1ccc']])
        ->expectsOutputToContain('Recipients that will be able to read the signing key (3)')
        ->expectsOutputToContain('carol-backup  age1ccc')
        ->expectsConfirmation('Re-wrap the signing key for exactly these 3 recipient(s)?', 'yes')
        ->expectsOutputToContain('Resolving the signing key')
        ->expectsOutputToContain('Added "carol-backup".')
        ->expectsOutputToContain('Commit vault/signing.key.age, vault/signing.key.recipients.json and vault/signing.key.recipients.signature together')
        ->assertSuccessful();

    expect(array_keys(Recipients::read($this->dir.'/signing.key.recipients.json')->all()))->toBe(['alice', 'bob', 'carol-backup'])
        ->and(($this->read)('signing.key.age'))->toContain('-r age1aaa -r age1bbb -r age1ccc')
        ->and(trim((string) file_get_contents($this->dir.'-bin/stdin')))->toBe($this->key->seed())
        ->and(RecipientsSignature::status(KeyTarget::signing(new Vault($this->dir)), $this->key))->toBe('valid')
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('removes a recipient and warns that this does not revoke it', function (): void {
    ($this->managed)();

    $this->artisan('access', ['action' => 'remove', 'env' => 'signing.key', 'args' => ['bob']])
        ->expectsOutputToContain('Only one recipient is left')
        ->expectsConfirmation('Re-wrap the signing key for exactly these 1 recipient(s)?', 'yes')
        ->expectsOutputToContain('--force')
        ->expectsOutputToContain('refuse to boot')
        ->assertSuccessful();

    expect(array_keys(Recipients::read($this->dir.'/signing.key.recipients.json')->all()))->toBe(['alice'])
        ->and(($this->read)('signing.key.age'))->toContain('-r age1aaa')->not->toContain('age1bbb')
        ->and(RecipientsSignature::status(KeyTarget::signing(new Vault($this->dir)), $this->key))->toBe('valid');
});

it('syncs the envelope with an edited manifest only interactively after the problem is shown', function (): void {
    ($this->managed)();
    $manifest = Recipients::read($this->dir.'/signing.key.recipients.json');
    file_put_contents($this->dir.'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa', 'mallory' => 'age1mmm']), "other\n"));

    $this->artisan('access', ['action' => 'add', 'env' => 'signing.key', 'args' => ['carol', 'age1ccc']])
        ->expectsOutputToContain('Refusing to re-wrap while vault/signing.key.recipients.json and signing.key.age disagree')
        ->assertFailed();

    expect(($this->read)('signing.key.age'))->toBe("-----BEGIN AGE ENCRYPTED FILE-----\nseed\n");

    $this->artisan('access', ['action' => 'sync', 'env' => 'signing.key', '--no-interaction' => true])
        ->expectsOutputToContain('do not apply while the problem above exists')
        ->assertFailed();

    $this->artisan('access', ['action' => 'sync', 'env' => 'signing.key'])
        ->expectsConfirmation('The problem above exists. I reviewed vault/signing.key.recipients.json and want to re-wrap the signing key for exactly these 2 recipient(s) anyway?', 'yes')
        ->expectsOutputToContain('Synchronised the envelope with the manifest.')
        ->assertSuccessful();

    expect(($this->read)('signing.key.age'))->toContain('-r age1aaa -r age1mmm')
        ->and(RecipientsSignature::status(KeyTarget::signing(new Vault($this->dir)), $this->key))->toBe('valid')
        ->and((new Vault($this->dir))->check())->toBe([])
        ->and($manifest->count())->toBe(2);
});

it('fails without a signing key to wrap and writes nothing', function (): void {
    ($this->managed)();
    unlink($this->dir.'-bin/secret'); // age -d would fail; still the envelope is unreadable without identities:
    unlink($this->dir.'-bin/age');
    $before = [($this->read)('signing.key.age'), ($this->read)('signing.key.recipients.json')];
    $config = $GLOBALS['vault_test_isolation']['config'].'/config-vault/identities.txt';
    unlink($config);

    $this->artisan('access', ['action' => 'add', 'env' => 'signing.key', 'args' => ['carol', 'age1ccc']])
        ->expectsOutputToContain('there is no stored signing key')
        ->assertFailed();

    expect([($this->read)('signing.key.age'), ($this->read)('signing.key.recipients.json')])->toBe($before);
});

it('keeps the messages of environments unchanged', function (): void {
    $pair = vaultTestKeys('staging');
    file_put_contents($this->dir.'/staging.env', "A=1\n");
    $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nold\n";
    file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope);
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
    file_put_contents($this->dir.'-bin/secret', $pair->secretKey()."\n");

    $this->artisan('access', ['action' => 'add', 'env' => 'staging', 'args' => ['bob', 'age1bbb']])
        ->expectsOutputToContain('Recipients that will be able to read the private key of "staging" (2)')
        ->expectsConfirmation('Re-wrap the private key of "staging" for exactly these 2 recipient(s)?', 'yes')
        ->expectsOutputToContain('Added "bob". The private key of "staging" is wrapped for 2 recipient(s) in vault/staging.decrypt.key.age; vault/staging.recipients.json is updated (commit both). The key pair, the secrets and the servers\' VAULT_DECRYPTION_KEY are unchanged.')
        ->doesntExpectOutputToContain('not covered by any signature')
        ->assertSuccessful();
});

it('notes a stale environment signature after an access change', function (): void {
    $pair = vaultTestKeys('staging');
    file_put_contents($this->dir.'/staging.env', "A=1\n");
    $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nold\n";
    file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope);
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa']), $envelope));
    file_put_contents($this->dir.'-bin/secret', $pair->secretKey()."\n");
    file_put_contents($this->dir.'/signing.key', $this->key->seed()."\n");
    $this->artisan('sign', ['env' => 'staging'])->assertSuccessful();

    $this->artisan('access', ['action' => 'add', 'env' => 'staging', 'args' => ['bob', 'age1bbb'], '--force' => true])
        ->expectsOutputToContain('vault/staging.sig no longer matches the vault')
        ->assertSuccessful();
});

it('does not touch signatures when the signing key changes hands', function (): void {
    ($this->managed)();
    file_put_contents($this->dir.'/dev.env', "A=1\n");
    file_put_contents($this->dir.'/signing.key', $this->key->seed()."\n");
    $this->artisan('sign', ['env' => 'dev'])->assertSuccessful();
    $sig = ($this->read)('dev.sig');

    $this->artisan('access', ['action' => 'add', 'env' => 'signing.key', 'args' => ['carol', 'age1ccc']])
        ->expectsConfirmation('Re-wrap the signing key for exactly these 3 recipient(s)?', 'yes')
        ->doesntExpectOutputToContain('no longer matches')
        ->assertSuccessful();

    expect(($this->read)('dev.sig'))->toBe($sig);
});

it('keeps the stored key when VAULT_SIGNING_KEY holds another one (access sync, add)', function (): void {
    ($this->managed)();
    $other = SigningKey::generate();
    Env::getRepository()->set('VAULT_SIGNING_KEY', $other->seed());

    $this->artisan('access', ['action' => 'sync', 'env' => 'signing.key'])
        ->expectsOutputToContain('Re-wrapping the signing key with key id '.$this->key->keyId())
        ->expectsConfirmation('Re-wrap the signing key for exactly these 2 recipient(s)?', 'yes')
        ->assertSuccessful();

    expect(trim((string) file_get_contents($this->dir.'-bin/stdin')))->toBe($this->key->seed())
        ->and(RecipientsSignature::status(KeyTarget::signing(new Vault($this->dir)), $this->key))->toBe('valid')
        ->and(RecipientsSignature::status(KeyTarget::signing(new Vault($this->dir)), $other))->toBe('invalid');

    Env::getRepository()->clear('VAULT_SIGNING_KEY');
});

it('ignores --force for the signing key: the list is shown and confirmed, declining writes nothing', function (): void {
    ($this->managed)();
    $before = [($this->read)('signing.key.age'), ($this->read)('signing.key.recipients.json'), ($this->read)(RecipientsSignature::FILE)];

    $this->artisan('access', ['action' => 'add', 'env' => 'signing.key', 'args' => ['carol', 'age1ccc'], '--force' => true])
        ->expectsOutputToContain('--force is ignored for signing.key')
        ->expectsOutputToContain('carol  age1ccc')
        ->expectsConfirmation('Re-wrap the signing key for exactly these 3 recipient(s)?', 'no')
        ->assertFailed();

    expect([($this->read)('signing.key.age'), ($this->read)('signing.key.recipients.json'), ($this->read)(RecipientsSignature::FILE)])->toBe($before);
});

it('refuses --force without a terminal for the signing key', function (): void {
    ($this->managed)();
    $before = ($this->read)('signing.key.age');

    $this->artisan('access', ['action' => 'sync', 'env' => 'signing.key', '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('--force does not apply to signing.key')
        ->assertFailed();

    expect(($this->read)('signing.key.age'))->toBe($before);
});

it('warns loudly about a swapped recipient and asks a stronger question', function (): void {
    ($this->managed)();
    file_put_contents($this->dir.'/signing.key.recipients.json', str_replace('age1bbb', 'age1mmm', ($this->read)('signing.key.recipients.json')));
    $before = ($this->read)('signing.key.age');

    $this->artisan('access', ['action' => 'sync', 'env' => 'signing.key', '--force' => true])
        ->expectsOutputToContain('the recipient list of the signing key was changed by someone without the signing key; review every recipient')
        ->expectsConfirmation('The recipient list is NOT authenticated. I reviewed every recipient above and want to re-wrap the signing key for exactly these 2 recipient(s)?', 'no')
        ->assertFailed();

    expect(($this->read)('signing.key.age'))->toBe($before);

    $this->artisan('access', ['action' => 'sync', 'env' => 'signing.key'])
        ->expectsConfirmation('The recipient list is NOT authenticated. I reviewed every recipient above and want to re-wrap the signing key for exactly these 2 recipient(s)?', 'yes')
        ->assertSuccessful();

    expect(($this->read)('signing.key.age'))->toContain('age1mmm')
        ->and(RecipientsSignature::status(KeyTarget::signing(new Vault($this->dir)), $this->key))->toBe('valid');
});

it('warns when the recipient list has no signature at all', function (): void {
    ($this->managed)();
    unlink($this->dir.'/'.RecipientsSignature::FILE);

    $this->artisan('access', ['action' => 'sync', 'env' => 'signing.key'])
        ->expectsOutputToContain('was never signed, or the signature was removed')
        ->expectsConfirmation('The recipient list is NOT authenticated. I reviewed every recipient above and want to re-wrap the signing key for exactly these 2 recipient(s)?', 'no')
        ->assertFailed();
});

it('reports a recipient list that does not verify against the local trust anchor, and the signature file is no invalid *.sig', function (): void {
    ($this->managed)();
    $vault = new Vault($this->dir);

    expect($vault->check())->toBe([]);

    Env::getRepository()->set('VAULT_SIGNING_PUBLIC_KEYS', $this->key->publicKey());
    $this->artisan('access', ['action' => 'list', 'env' => 'signing.key'])->doesntExpectOutputToContain('does not verify')->assertSuccessful();

    file_put_contents($this->dir.'/signing.key.recipients.json', str_replace('age1bbb', 'age1mmm', ($this->read)('signing.key.recipients.json')));
    $this->artisan('access', ['action' => 'list', 'env' => 'signing.key'])
        ->expectsOutputToContain('does not verify against VAULT_SIGNING_PUBLIC_KEYS')
        ->assertSuccessful();

    Env::getRepository()->clear('VAULT_SIGNING_PUBLIC_KEYS');
});
