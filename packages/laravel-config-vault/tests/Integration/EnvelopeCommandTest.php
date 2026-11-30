<?php

declare(strict_types=1);

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(function (): void {
    vaultTestSetup();
    $this->pair = vaultTestKeys('staging', withSecretFile: false);
    file_put_contents(vaultTestDir().'/staging.env', "APP_NAME=Staging\nVITE_X=1\nDB_PASSWORD=".KeyPair::seal('staging', 'DB_PASSWORD', 'hunter 2', $this->pair->publicKey())."\n");
});
afterEach(fn () => vaultTestTeardown());

it('reveals through the age envelope and announces the prompt once', function (): void {
    vaultTestEnvelope('staging', $this->pair);

    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->expectsOutputToContain('Resolving the private key for staging… the terminal or YubiKey may ask for a PIN or touch.')
        ->expectsOutputToContain('hunter 2')
        ->assertSuccessful();

    expect(vaultTestAgeCalls())->toBe(1);

    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->doesntExpectOutputToContain('Resolving the private key')
        ->assertSuccessful();

    expect(vaultTestAgeCalls())->toBe(1); // memoized in the shared resolver
});

it('finds the key through the envelope although the app boot already memoized "no key"', function (): void {
    vaultTestEnvelope('staging', $this->pair);
    $resolver = app(KeyResolver::class);
    expect($resolver->resolve('staging'))->toBeNull(); // what a boot without the envelope leaves behind

    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])->expectsOutputToContain('hunter 2')->assertSuccessful();
});

it('exports and checks --decrypt through the envelope, with a note', function (): void {
    vaultTestEnvelope('staging', $this->pair);

    $this->artisan('vault:export', ['env' => 'staging'])
        ->expectsOutputToContain('Resolving the private key for staging')
        ->expectsOutputToContain('DB_PASSWORD="hunter 2"')
        ->assertSuccessful();

    app()->forgetInstance(KeyResolver::class);

    $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])
        ->expectsOutputToContain('Resolving the private key for staging')
        ->expectsOutputToContain('Decrypted 3 entries')
        ->assertSuccessful();
});

it('does not announce anything for a public export or without identities', function (): void {
    vaultTestEnvelope('staging', $this->pair, identities: false);

    $this->artisan('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_']])
        ->doesntExpectOutputToContain('Resolving the private key')
        ->assertSuccessful();

    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->doesntExpectOutputToContain('Resolving the private key')
        ->expectsOutputToContain('config-vault yubikey setup')
        ->assertFailed();

    expect(vaultTestAgeCalls())->toBe(0);
});

it('never calls age when setting a value', function (): void {
    vaultTestEnvelope('staging', $this->pair);
    vaultTestStdin("new secret\n");

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'API_TOKEN'])->assertSuccessful();

    expect(vaultTestAgeCalls())->toBe(0);
});

it('reads a key wrapped by the real age with an identity from age-keygen', function (): void {
    $config = $GLOBALS['vault_test_isolation']['config'].'/config-vault';
    mkdir($config, 0700, true);
    shell_exec('age-keygen -o '.escapeshellarg($config.'/identities.txt').' 2>/dev/null');
    $recipient = trim((string) shell_exec('age-keygen -y '.escapeshellarg($config.'/identities.txt')));
    $dir = vaultTestDir();
    unlink($dir.'/staging.public.key');
    unlink($dir.'/staging.env');

    $this->artisan('vault:keys', ['env' => 'staging', '--wrap-age' => [$recipient]])->assertSuccessful();
    $public = trim(file_get_contents($dir.'/staging.public.key'));
    file_put_contents($dir.'/staging.env', 'TOKEN='.KeyPair::seal('staging', 'TOKEN', 'from age', $public)."\n");
    app()->forgetInstance(KeyResolver::class);

    expect(is_file($dir.'/staging.decrypt.key'))->toBeFalse();

    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->expectsOutputToContain('from age')
        ->assertSuccessful();

    app()->forgetInstance(KeyResolver::class);

    // rotating reads the current key through the envelope too
    $this->artisan('vault:keys', ['env' => 'staging', '--rotate' => true, '--wrap-age' => [$recipient]])
        ->expectsOutputToContain('Resolving the private key for staging')
        ->assertSuccessful();
})->skip(fn () => trim((string) shell_exec('command -v age && command -v age-keygen')) === '', 'age is not installed');

it('recommends vault:yubikey setup in the key instructions', function (): void {
    $recipient = trim((string) shell_exec('age-keygen 2>&1 | sed -n "s/^# public key: //p"'));

    $this->artisan('vault:keys', ['env' => 'prod', '--wrap-age' => [$recipient]])
        ->expectsOutputToContain('config-vault yubikey setup')
        ->expectsOutputToContain('VAULT_DECRYPTION_KEY_COMMAND_PROD')
        ->assertSuccessful();
})->skip(fn () => trim((string) shell_exec('command -v age && command -v age-keygen')) === '', 'age is not installed');
