<?php

declare(strict_types=1);

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Env;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Signing\SignatureMode;
use KDuma\ConfigVault\Signing\SignaturePolicy;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultLoader;
use KDuma\LaravelConfigVault\Commands\VaultCommand;
use KDuma\LaravelConfigVault\ConfigVault;

require_once __DIR__.'/VaultCommandTestCase.php';

/** Writes default.env without going through vault:set (which refuses it) and notes stale signatures like set/remove. */
class VaultTestDefaultWriteCommand extends VaultCommand
{
    #[Override]
    protected $signature = 'vault:test-default-write';

    #[Override]
    protected function perform(): int
    {
        $envs = $this->vault()->environments();
        $before = $this->signatureHints($envs);
        file_put_contents($this->vault()->defaultPath(), "APP_NAME=Changed\n");
        $this->noteStaleSignatures($envs, $before);

        return self::SUCCESS;
    }
}

beforeEach(function (): void {
    vaultTestSetup();
    $this->pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/default.env', "APP_NAME=Default\n");
    file_put_contents(vaultTestDir().'/staging.env', 'DB_PASSWORD='.KeyPair::seal('staging', 'DB_PASSWORD', 'hunter 2', $this->pair->publicKey())."\nAPP_NAME=Staging\n");
    $this->tamper = fn () => file_put_contents(vaultTestDir().'/staging.env', "EVIL=1\n", FILE_APPEND);
    $this->trust = fn (SigningKey $key) => vaultTestSetEnv('VAULT_SIGNING_PUBLIC_KEYS', $key->publicKey());
});
afterEach(fn () => vaultTestTeardown());

describe('vault:check', function (): void {
    it('does not verify without --decrypt, even in enforce', function (): void {
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'enforce');

        $this->artisan('vault:check', ['env' => 'staging'])->assertSuccessful();
    });

    it('--decrypt in enforce rejects an unsigned vault and a tampered one', function (): void {
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'enforce');
        ($this->trust)(SigningKey::generate());

        $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->expectsOutputToContain('not signed')->assertFailed();

        $key = vaultTestSign('staging');
        ($this->trust)($key);
        $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->assertSuccessful();

        ($this->tamper)();
        $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->expectsOutputToContain('changed after it was signed')->assertFailed();
    });

    it('--decrypt in enforce with no trusted keys fails closed', function (): void {
        vaultTestSign('staging');
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'enforce');

        $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->expectsOutputToContain('no trusted signing keys')->assertFailed();
    });

    it('--decrypt in warn warns on stderr and still decrypts', function (): void {
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'warn');
        ($this->trust)(SigningKey::generate());

        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:check', ['env' => 'staging', '--decrypt' => true]);

        expect($code)->toBe(0)
            ->and($stderr)->toContain('[config-vault]')->toContain('not signed')
            ->and($stdout)->toContain('Decrypted 2 entries')->not->toContain('not signed');
    });

    it('--decrypt in off or unset mode does not look at signatures', function (?string $mode): void {
        $mode === null || vaultTestSetEnv('VAULT_SIGNATURE_MODE', $mode);
        ($this->tamper)();

        $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->assertSuccessful();
    })->with([null, 'off', '']);

    it('an invalid mode fails --decrypt', function (string $mode): void {
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', $mode);

        $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->expectsOutputToContain('must be "off", "warn" or "enforce"')->assertFailed();
    })->with(['true', 'false', 'null', 'enforced', '1']);
});

describe('vault:export', function (): void {
    it('--public in enforce rejects an unsigned state before exporting anything', function (): void {
        file_put_contents(vaultTestDir().'/staging.env', "VITE_A=1\n");
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'enforce');
        ($this->trust)(SigningKey::generate());

        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json']);

        expect($code)->toBe(1)->and($stdout)->not->toContain('VITE_A')->and($stdout.$stderr)->toContain('not signed');
    });

    it('--public in enforce exports a validly signed vault', function (): void {
        file_put_contents(vaultTestDir().'/staging.env', "VITE_A=1\n");
        ($this->trust)(vaultTestSign('staging'));
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'enforce');

        [$code, $stdout] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json']);

        expect($code)->toBe(0)->and(json_decode($stdout, true))->toBe(['VITE_A' => '1']);
    });

    it('--public in warn: warning on stderr only, stdout stays parseable json, exit 0', function (): void {
        file_put_contents(vaultTestDir().'/staging.env', "VITE_A=1\n");
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'warn');
        ($this->trust)(SigningKey::generate());

        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json']);

        expect($code)->toBe(0)
            ->and(json_decode($stdout, true))->toBe(['VITE_A' => '1'])
            ->and($stderr)->toContain('[config-vault] Vault: environment "staging" is not signed');
    });

    it('--public in off does nothing', function (): void {
        file_put_contents(vaultTestDir().'/staging.env', "VITE_A=1\n");

        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json']);

        expect($code)->toBe(0)->and(json_decode($stdout, true))->toBe(['VITE_A' => '1'])->and($stderr)->toBe('');
    });

    it('a decrypting export is verified too', function (): void {
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'enforce');
        $key = vaultTestSign('staging');
        ($this->trust)($key);

        $this->artisan('vault:export', ['env' => 'staging'])->expectsOutputToContain('hunter 2')->assertSuccessful();

        ($this->tamper)();
        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging']);

        expect($code)->toBe(1)->and($stdout)->not->toContain('hunter')->and($stdout.$stderr)->toContain('changed after it was signed');
    });

    it('reports a rejected export on stderr only: stdout stays empty, also when redirected to a file', function (): void {
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'enforce');
        ($this->trust)(SigningKey::generate());

        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging']);

        expect($code)->toBe(1)->and($stdout)->toBe('')->and($stderr)->toContain('not signed');

        vaultTestSetEnv('VAULT_SIGNATURE_MODE');
        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--format' => 'xml']);

        expect($code)->toBe(1)->and($stdout)->toBe('')->and($stderr)->toContain('Unknown --format');
    });

    it('--require-signature fails an unsigned vault although the mode is off', function (): void {
        ($this->trust)(SigningKey::generate());

        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--require-signature' => true]);

        expect($code)->toBe(1)->and($stdout)->toBe('')->and($stderr)->toContain('not signed');
    });

    it('--require-signature fails without a trust anchor and on a tampered vault, passes a valid one', function (): void {
        $key = vaultTestSign('staging');

        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--require-signature' => true]);

        expect($code)->toBe(1)->and($stdout)->toBe('')->and($stderr)->toContain('VAULT_SIGNING_PUBLIC_KEYS');

        ($this->trust)($key);
        [$code, $stdout] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--require-signature' => true]);

        expect($code)->toBe(0)->and($stdout)->toContain('hunter 2');

        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'warn'); // the flag wins over a lax mode
        ($this->tamper)();
        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--require-signature' => true]);

        expect($code)->toBe(1)->and($stdout)->toBe('')->and($stderr)->toContain('changed after it was signed');
    });

    it('an invalid mode fails the export in every format', function (string $format): void {
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'true');

        [$code, $stdout] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--format' => $format]);

        expect($code)->toBe(1)->and($stdout)->not->toContain('hunter');
    })->with(['dotenv', 'json']);
});

describe('vault:verify', function (): void {
    beforeEach(function (): void {
        $pair = vaultTestKeys('prod', withSecretFile: false);
        file_put_contents(vaultTestDir().'/prod.env', "A=1\n");
        $this->key = SigningKey::generate();
        vaultTestSign('staging', $this->key);
        vaultTestSign('prod', $this->key);
        ($this->trust)($this->key);
    });

    it('verifies every environment and prints one line each', function (): void {
        $this->artisan('vault:verify')
            ->expectsOutputToContain('OK prod: signed by '.$this->key->keyId())
            ->expectsOutputToContain('OK staging: signed by '.$this->key->keyId())
            ->assertSuccessful();
    });

    it('verifies one environment', function (): void {
        $this->artisan('vault:verify', ['env' => 'staging'])->expectsOutputToContain('OK staging')->assertSuccessful();
    });

    it('fails the whole run when one environment is bad, and still reports the good ones', function (): void {
        ($this->tamper)();

        $this->artisan('vault:verify')
            ->expectsOutputToContain('OK prod')
            ->expectsOutputToContain('changed after it was signed')
            ->assertFailed();
    });

    it('ignores the mode', function (): void {
        ($this->tamper)();
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'off');

        $this->artisan('vault:verify', ['env' => 'staging'])->assertFailed();
    });

    it('--public-key replaces VAULT_SIGNING_PUBLIC_KEYS', function (): void {
        ($this->trust)(SigningKey::generate());
        $this->artisan('vault:verify', ['env' => 'staging'])->expectsOutputToContain('none of which is trusted')->assertFailed();

        $this->artisan('vault:verify', ['env' => 'staging', '--public-key' => [$this->key->publicKey()]])->assertSuccessful();
    });

    it('an empty --public-key falls back to the environment anchor', function (): void {
        ($this->trust)($this->key);

        $this->artisan('vault:verify', ['env' => 'staging', '--public-key' => ['']])->expectsOutputToContain('OK staging')->assertSuccessful();
        $this->artisan('vault:verify', ['env' => 'staging', '--public-key' => ['', ' ']])->assertSuccessful();
    });

    it('fails without any trusted key', function (): void {
        vaultTestSetEnv('VAULT_SIGNING_PUBLIC_KEYS');

        $this->artisan('vault:verify')->expectsOutputToContain('no trusted signing keys')->assertFailed();
    });

    it('fails with an untrusted signer, naming the key ids', function (): void {
        $other = SigningKey::generate();
        ($this->trust)($other);

        $this->artisan('vault:verify', ['env' => 'staging'])
            ->expectsOutputToContain('is signed by '.$this->key->keyId().', none of which is trusted')
            ->assertFailed();
    });

    it('fails for an unsigned environment', function (): void {
        unlink(vaultTestDir().'/prod.sig');

        $this->artisan('vault:verify')->expectsOutputToContain('OK staging')->expectsOutputToContain('"prod" is not signed')->assertFailed();
    });

    it('fails clearly when there are no environments', function (): void {
        foreach (glob(vaultTestDir().'/*') as $file) {
            unlink($file);
        }

        $this->artisan('vault:verify')->expectsOutputToContain('no environments to verify')->assertFailed();
    });

    it('rejects an unknown environment and a malformed --public-key', function (): void {
        $this->artisan('vault:verify', ['env' => 'nosuch'])->expectsOutputToContain('unknown environment')->assertFailed();
        $this->artisan('vault:verify', ['--public-key' => ['bogus']])->expectsOutputToContain('VAULT_SIGNING_PUBLIC_KEYS is invalid')->assertFailed();
    });
});

describe('stale notes', function (): void {
    beforeEach(function (): void {
        vaultTestSign('staging');
        app(Kernel::class)->registerCommand(new VaultTestDefaultWriteCommand);
    });

    it('vault:set tells that the signature no longer matches', function (): void {
        $this->artisan('vault:set', ['env' => 'staging', 'key' => 'NEW', 'value' => '1', '--plain' => true])
            ->expectsOutputToContain('vault/staging.sig no longer matches the vault; review and run `config-vault sign staging`')
            ->assertSuccessful();
    });

    it('vault:remove tells too', function (): void {
        $this->artisan('vault:remove', ['env' => 'staging', 'key' => 'APP_NAME'])
            ->expectsOutputToContain('vault/staging.sig no longer matches')
            ->assertSuccessful();
    });

    it('vault:disable and vault:enable note it: a parked definition is not loaded, a restored one is', function (): void {
        $this->artisan('vault:disable', ['env' => 'staging', 'key' => 'APP_NAME'])
            ->expectsOutputToContain('vault/staging.sig no longer matches the vault; review and run `config-vault sign staging`')
            ->assertSuccessful();

        vaultTestSign('staging');

        $this->artisan('vault:enable', ['env' => 'staging', 'key' => 'APP_NAME'])
            ->expectsOutputToContain('vault/staging.sig no longer matches')
            ->assertSuccessful();
    });

    it('vault:disable on default notes every signed environment', function (): void {
        vaultTestKeys('prod', withSecretFile: false);
        file_put_contents(vaultTestDir().'/prod.env', "A=1\n");
        file_put_contents(vaultTestDir().'/default.env', "SHARED=1\n");
        vaultTestSign('prod');
        vaultTestSign('staging');

        $this->artisan('vault:disable', ['env' => 'default', 'key' => 'SHARED'])
            ->expectsOutputToContain('vault/prod.sig no longer matches')
            ->expectsOutputToContain('vault/staging.sig no longer matches')
            ->assertSuccessful();
    });

    it('vault:comment with a description never notes: layout is not signed', function (): void {
        $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'APP_NAME', 'comment' => 'the app name'])
            ->doesntExpectOutputToContain('no longer matches')
            ->assertSuccessful();
    });

    it('is silent without a .sig and when the vault was not in step before', function (): void {
        unlink(vaultTestDir().'/staging.sig');
        $this->artisan('vault:set', ['env' => 'staging', 'key' => 'NEW', 'value' => '1', '--plain' => true])
            ->doesntExpectOutputToContain('no longer matches')
            ->assertSuccessful();

        vaultTestSign('staging');
        ($this->tamper)(); // already stale
        $this->artisan('vault:set', ['env' => 'staging', 'key' => 'NEW2', 'value' => '1', '--plain' => true])
            ->doesntExpectOutputToContain('no longer matches')
            ->assertSuccessful();
    });

    it('vault:comment never notes: comments are not signed', function (): void {
        $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'APP_NAME', 'comment' => 'the app name'])
            ->doesntExpectOutputToContain('no longer matches')
            ->assertSuccessful();

        $this->artisan('vault:verify', ['env' => 'staging', '--public-key' => [vaultTestSign('staging')->publicKey()]])->assertSuccessful();
    });

    it('a default.env change notes every signed environment', function (): void {
        $this->pair2 = vaultTestKeys('prod', withSecretFile: false);
        file_put_contents(vaultTestDir().'/prod.env', "A=1\n");
        vaultTestSign('prod');
        vaultTestKeys('dev', withSecretFile: false);
        file_put_contents(vaultTestDir().'/dev.env', "A=1\n"); // never signed

        $this->artisan('vault:test-default-write')
            ->expectsOutputToContain('vault/prod.sig no longer matches')
            ->expectsOutputToContain('vault/staging.sig no longer matches')
            ->doesntExpectOutputToContain('vault/dev.sig')
            ->assertSuccessful();
    });
});

it('registers vault:verify', function (): void {
    expect(array_keys(app(Kernel::class)->all()))->toContain('vault:verify');
});

it('reads the mode raw: the policy sees "true" and "null" as strings', function (): void {
    foreach (['true', 'false', 'null', '(empty)'] as $value) {
        vaultTestSetEnv('VAULT_SIGNATURE_MODE', $value);

        expect(fn () => app(SignaturePolicy::class)->mode())->toThrow(VaultException::class);
        expect(Env::get('VAULT_SIGNATURE_MODE'))->not->toBe($value); // what a coercing reader would have seen
    }

    vaultTestSetEnv('VAULT_SIGNATURE_MODE', ' Enforce ');
    expect(app(SignaturePolicy::class)->mode())->toBe(SignatureMode::Enforce);
});

it('verifies and loads the same frozen bytes, whatever happens to a layer in between', function (): void {
    $key = vaultTestSign('staging');
    ($this->trust)($key);
    vaultTestSetEnv('VAULT_SIGNATURE_MODE', 'enforce');

    $frozen = app(Vault::class)->frozen();
    ConfigVault::policy($frozen)->check('staging'); // verified

    ($this->tamper)(); // the layer is swapped after the verification
    expect(fn () => ConfigVault::policy(app(Vault::class))->check('staging'))->toThrow(VaultException::class);

    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    (new VaultLoader($frozen, $repository))->load('staging', null);

    expect($repository->get('APP_NAME'))->toBe('Staging')
        ->and($repository->has('EVIL'))->toBeFalse();
});

it('keeps the configured policy over the snapshot: withVault keeps the reader', function (): void {
    $policy = new SignaturePolicy(app(Vault::class), static fn (string $name): ?string => $name === 'VAULT_SIGNATURE_MODE' ? 'enforce' : null);
    $frozen = app(Vault::class)->frozen();

    expect($policy->withVault($frozen)->mode())->toBe(SignatureMode::Enforce)
        ->and($policy->withVault($frozen))->not->toBe($policy);
});

it('honours a policy bound by the application in vault:export and vault:check --decrypt', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_A=1\n");
    // the environment says nothing; the bound policy enforces and trusts only a foreign key
    $foreign = SigningKey::generate()->publicKey();
    app()->bind(SignaturePolicy::class, static fn (): SignaturePolicy => new SignaturePolicy(
        app(Vault::class),
        static fn (string $name): ?string => match ($name) {
            'VAULT_SIGNATURE_MODE' => 'enforce',
            'VAULT_SIGNING_PUBLIC_KEYS' => $foreign,
            default => null,
        },
    ));

    [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json']);
    expect($code)->toBe(1)->and($stdout)->not->toContain('VITE_A')->and($stdout.$stderr)->toContain('not signed');

    $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->expectsOutputToContain('not signed')->assertFailed();
});
