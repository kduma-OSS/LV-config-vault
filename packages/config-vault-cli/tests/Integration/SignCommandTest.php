<?php

declare(strict_types=1);

use App\Commands\VerifyCommand;
use App\Keys\SigningKeyResolver;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Vault;

require_once __DIR__.'/VaultCommandTestCase.php';
require_once __DIR__.'/AgeHelpers.php';

beforeEach(function (): void {
    vaultTestSetup();
    $this->dir = vaultTestDir();
    (new Vault($this->dir))->ensureGitignore([Vault::SIGNING_KEY_PATTERN]);
    file_put_contents($this->dir.'/dev.env', "APP_NAME=Dev\nVITE_X=1\n");
    file_put_contents($this->dir.'/prod.env', "APP_NAME=Prod\n");
    $this->key = SigningKey::generate();
    $this->kid = $this->key->keyId();
    file_put_contents($this->dir.'/signing.key', $this->key->seed()."\n");
    $this->read = fn (string $file): string => (string) file_get_contents($this->dir.'/'.$file);
    $this->env = function (string $name, string $value): void {
        Env::getRepository()->set($name, $value);
    };
    $this->trust = fn (?SigningKey $key = null) => ($this->env)('VAULT_SIGNING_PUBLIC_KEYS', ($key ?? $this->key)->publicKey());
});
afterEach(fn () => vaultTestTeardown());

it('signs an environment, printing the prior status first', function (): void {
    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('VAULT_SIGNING_PUBLIC_KEYS is not set here')
        ->expectsOutputToContain('dev: no signature')
        ->expectsOutputToContain('Signed dev as '.$this->kid)
        ->expectsOutputToContain('Commit vault/dev.sig')
        ->doesntExpectOutputToContain('prod')
        ->assertSuccessful();

    expect(is_file($this->dir.'/dev.sig'))->toBeTrue()->and(is_file($this->dir.'/prod.sig'))->toBeFalse()
        ->and(json_decode(($this->read)('dev.sig'), true)['signatures'][0]['kid'])->toBe($this->kid);
});

it('signs every environment with --all', function (): void {
    $this->artisan('sign', ['--all' => true])
        ->expectsOutputToContain('dev: no signature')
        ->expectsOutputToContain('prod: no signature')
        ->expectsOutputToContain('Signed dev as '.$this->kid)
        ->expectsOutputToContain('Signed prod as '.$this->kid)
        ->expectsOutputToContain('Commit vault/dev.sig, vault/prod.sig')
        ->assertSuccessful();
});

it('needs exactly one of an environment and --all', function (): void {
    $this->artisan('sign')->expectsOutputToContain('exactly one')->assertFailed();
    $this->artisan('sign', ['env' => 'dev', '--all' => true])->expectsOutputToContain('exactly one')->assertFailed();
    $this->artisan('sign', ['env' => 'nope'])->assertFailed();

    expect(glob($this->dir.'/*.sig'))->toBe([]);
});

it('says "already signed" the second time and does not rewrite the file', function (): void {
    $this->artisan('sign', ['env' => 'dev'])->assertSuccessful();
    $content = ($this->read)('dev.sig');
    touch($this->dir.'/dev.sig', time() - 1000);
    clearstatcache();
    $mtime = filemtime($this->dir.'/dev.sig');

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('dev: in step with the vault, unverified')
        ->expectsOutputToContain('dev: already signed by '.$this->kid)
        ->doesntExpectOutputToContain('Commit vault/')
        ->assertSuccessful();

    clearstatcache();
    expect(($this->read)('dev.sig'))->toBe($content)->and(filemtime($this->dir.'/dev.sig'))->toBe($mtime);
});

it('verifies the prior status when the trust anchor is set here', function (): void {
    ($this->trust)();
    $this->artisan('sign', ['env' => 'dev'])->expectsOutputToContain('dev: missing')->assertSuccessful();

    file_put_contents($this->dir.'/dev.env', "APP_NAME=Changed\n");

    $this->artisan('sign', ['env' => 'dev'])
        ->doesntExpectOutputToContain('unverified')
        ->expectsOutputToContain('dev: stale')
        ->expectsOutputToContain('Signed dev as '.$this->kid)
        ->expectsOutputToContain('dropped 1 signature(s) made for an older state')
        ->assertSuccessful();

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('dev: valid (signed by '.$this->kid.')')
        ->expectsOutputToContain('dev: already signed by '.$this->kid)
        ->assertSuccessful();
});

it('warns when the local trust anchor lacks the key that signed', function (): void {
    ($this->trust)(SigningKey::generate());

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('Signed dev as '.$this->kid)
        ->expectsOutputToContain('is not in VAULT_SIGNING_PUBLIC_KEYS here')
        ->assertSuccessful();

    ($this->trust)();
    $this->artisan('sign', ['env' => 'prod'])->doesntExpectOutputToContain('is not in VAULT_SIGNING_PUBLIC_KEYS')->assertSuccessful();
});

it('compares full public keys with the anchor, not the 32-bit key id', function (): void {
    // two different keys with the same key id (found by a birthday search)
    $a = SigningKey::fromSeed('POBWd2DcTDPsgVbfILO0dq8/FyUT22DkYGKwj40PZSI=');
    $b = SigningKey::fromSeed('3RzOimqEtJFlGS9dC5Cwj3AgilY1//cfzF5SYEB+BCM=');
    expect($a->keyId())->toBe($b->keyId())->and($a->publicKey())->not->toBe($b->publicKey());
    file_put_contents($this->dir.'/signing.key', $a->seed()."\n");
    ($this->trust)($b);

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('is not in VAULT_SIGNING_PUBLIC_KEYS here')
        ->assertSuccessful();
});

it('warns about an unusable local anchor and carries on unverified', function (): void {
    ($this->env)('VAULT_SIGNING_PUBLIC_KEYS', 'not-a-key');

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('The prior status is shown unverified')
        ->expectsOutputToContain('Signed dev as '.$this->kid)
        ->assertSuccessful();
});

it('refuses environments with check problems unless --force, signing nothing', function (): void {
    $pair = vaultTestKeys('dev');
    file_put_contents($this->dir.'/default.env', 'SHARED='.KeyPair::seal('dev', 'SHARED', 'x', $pair->publicKey())."\n"); // encrypted value in default.env

    $this->artisan('sign', ['--all' => true])
        ->expectsOutputToContain('Refusing to sign while `config-vault check` reports problems')
        ->assertFailed();

    expect(glob($this->dir.'/*.sig'))->toBe([]);

    $this->artisan('sign', ['--all' => true, '--force' => true])->expectsOutputToContain('Signed dev as')->assertSuccessful();

    expect(glob($this->dir.'/*.sig'))->toHaveCount(2);
});

it('signs through a stand-in VAULT_SIGNING_KEY_COMMAND and forgets the key afterwards', function (): void {
    unlink($this->dir.'/signing.key');
    ($this->env)('VAULT_SIGNING_KEY_COMMAND', 'echo '.$this->key->seed());

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('Resolving the signing key… the terminal or YubiKey may ask for a PIN or touch.')
        ->expectsOutputToContain('Signed dev as '.$this->kid)
        ->assertSuccessful();

    expect(app(SigningKeyResolver::class)->isResolved())->toBeFalse();
});

it('signs with the key from the age envelope', function (): void {
    unlink($this->dir.'/signing.key');
    vaultTestSigningAge($this->key->seed());
    file_put_contents($this->dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('Resolving the signing key')
        ->expectsOutputToContain('Signed dev as '.$this->kid)
        ->assertSuccessful();

    expect(vaultTestAgeCalls())->toBe(1);
});

it('does not announce a prompt for a key that is just read', function (): void {
    $this->artisan('sign', ['env' => 'dev'])->doesntExpectOutputToContain('Resolving the signing key')->assertSuccessful();
});

it('fails clearly without any key source', function (): void {
    unlink($this->dir.'/signing.key');

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('there is no signing key')
        ->expectsOutputToContain('VAULT_SIGNING_KEY_COMMAND')
        ->assertFailed();

    expect(is_file($this->dir.'/dev.sig'))->toBeFalse();
});

it('says why an envelope cannot be used when there are no identities', function (): void {
    unlink($this->dir.'/signing.key');
    file_put_contents($this->dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");

    $this->artisan('sign', ['env' => 'dev'])->expectsOutputToContain('config-vault yubikey setup')->assertFailed();
});

it('does not print the seed when a stand-in command fails', function (): void {
    unlink($this->dir.'/signing.key');
    ($this->env)('VAULT_SIGNING_KEY_COMMAND', 'echo not-a-seed');

    $this->artisan('sign', ['env' => 'dev'])
        ->expectsOutputToContain('not a valid key')
        ->doesntExpectOutputToContain('not-a-seed')
        ->assertFailed();
});

it('registers verify as a CLI command with the vault:verify behaviour', function (): void {
    $command = Artisan::all()['verify'] ?? null;

    expect($command)->toBeInstanceOf(VerifyCommand::class)->and($command->getName())->toBe('verify')
        ->and(Artisan::all())->not->toHaveKey('vault:verify');
});

it('verifies after signing with the anchor and fails after tampering', function (): void {
    $this->artisan('sign', ['--all' => true])->assertSuccessful();
    ($this->trust)();

    $this->artisan('verify', ['env' => 'dev'])->expectsOutputToContain('OK dev: signed by '.$this->kid)->assertSuccessful();
    $this->artisan('verify')->expectsOutputToContain('OK prod')->assertSuccessful();

    file_put_contents($this->dir.'/dev.env', "FOO2=x\n", FILE_APPEND);

    $this->artisan('verify', ['env' => 'dev'])->expectsOutputToContain('changed after it was signed')->assertFailed();
    $this->artisan('verify', ['env' => 'prod'])->assertSuccessful();
});

it('fails verify without a trust anchor and accepts --public-key', function (): void {
    $this->artisan('sign', ['env' => 'dev'])->assertSuccessful();

    $this->artisan('verify', ['env' => 'dev'])->expectsOutputToContain('no trusted signing keys')->assertFailed();
    $this->artisan('verify', ['env' => 'dev', '--public-key' => [$this->key->publicKey()]])->assertSuccessful();
});

it('makes export and check --decrypt honour VAULT_SIGNATURE_MODE=enforce', function (): void {
    ($this->trust)();
    ($this->env)('VAULT_SIGNATURE_MODE', 'enforce');

    $this->artisan('export', ['env' => 'dev'])->expectsOutputToContain('signature check failed')->assertFailed();
    $this->artisan('check', ['env' => 'dev', '--decrypt' => true])->expectsOutputToContain('signature check failed')->assertFailed();

    $this->artisan('sign', ['env' => 'dev'])->assertSuccessful();

    $this->artisan('export', ['env' => 'dev'])->expectsOutputToContain('APP_NAME=Dev')->assertSuccessful();
    $this->artisan('check', ['env' => 'dev', '--decrypt' => true])->assertSuccessful();

    file_put_contents($this->dir.'/dev.env', "FOO2=x\n", FILE_APPEND);

    $this->artisan('export', ['env' => 'dev', '--public' => true])->expectsOutputToContain('signature check failed')->assertFailed();
    $this->artisan('check', ['env' => 'dev', '--decrypt' => true])->expectsOutputToContain('signature check failed')->assertFailed();
});

it('signs nothing when one environment of --all cannot be read (--force skips check, not the manifest build)', function (): void {
    file_put_contents($this->dir.'/prod.env', "A='unterminated\nB=1\n");

    $this->artisan('sign', ['--all' => true, '--force' => true])->assertFailed();

    expect(glob($this->dir.'/*.sig'))->toBe([]);
});
