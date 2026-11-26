<?php

declare(strict_types=1);

use Support\Vault\KeyPair;
use Support\Vault\Vault;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(fn () => vaultTestSetup());
afterEach(fn () => vaultTestTeardown());

it('succeeds on a consistent vault without any private key', function (): void {
    $pair = vaultTestKeys('staging', withSecretFile: false);
    file_put_contents(vaultTestDir().'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'x', $pair->publicKey())."\n");

    $this->artisan('vault:check')->expectsOutputToContain('consistent')->assertSuccessful();
    $this->artisan('vault:check', ['env' => 'staging'])->assertSuccessful();
});

it('lists every problem and fails', function (): void {
    $pair = vaultTestKeys('staging', withSecretFile: false);
    file_put_contents(vaultTestDir().'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'x', KeyPair::generate()->publicKey())."\n");
    file_put_contents(vaultTestDir().'/default.env', 'B='.KeyPair::seal('staging', 'B', 'x', $pair->publicKey())."\n");

    $this->artisan('vault:check')
        ->expectsOutputToContain('different key')
        ->expectsOutputToContain('plain values only')
        ->assertFailed();
});

it('succeeds when the vault directory does not exist', function (): void {
    vaultTestTeardown();
    app()->instance(Vault::class, new Vault(sys_get_temp_dir().'/vault-cmd-missing-'.bin2hex(random_bytes(4))));

    $this->artisan('vault:check')->assertSuccessful();

    vaultTestSetup();
});
