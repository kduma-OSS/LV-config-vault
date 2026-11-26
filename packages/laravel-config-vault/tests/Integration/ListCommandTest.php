<?php

declare(strict_types=1);

use Support\Vault\KeyPair;
use Support\Vault\Vault;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(function (): void {
    vaultTestSetup();
    $this->pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/default.env', "APP_NAME=Default\n");
    file_put_contents(vaultTestDir().'/staging.env', 'DB_PASSWORD='.KeyPair::seal('staging', 'DB_PASSWORD', 'hunter2', $this->pair->publicKey())."\nAPP_NAME=Staging\n");
});
afterEach(fn () => vaultTestTeardown());

it('masks encrypted values and shows layers', function (): void {
    $this->artisan('vault:list', ['env' => 'staging'])
        ->expectsTable(['Key', 'Value', 'Type', 'Layer'], [
            ['APP_NAME', 'Staging', 'plain', 'staging.env'],
            ['DB_PASSWORD', '******', 'encrypted', 'staging.env'],
        ])
        ->assertSuccessful();
});

it('works without any key when not revealing', function (): void {
    unlink(vaultTestDir().'/staging.decrypt.key');

    $this->artisan('vault:list', ['env' => 'staging'])->doesntExpectOutputToContain('hunter2')->assertSuccessful();
});

it('reveals values using the key from the file', function (): void {
    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->expectsTable(['Key', 'Value', 'Type', 'Layer'], [
            ['APP_NAME', 'Staging', 'plain', 'staging.env'],
            ['DB_PASSWORD', 'hunter2', 'encrypted', 'staging.env'],
        ])
        ->assertSuccessful();
});

it('fails clearly when revealing without a key', function (): void {
    unlink(vaultTestDir().'/staging.decrypt.key');

    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->expectsOutputToContain('no decryption key')
        ->assertFailed();
});

it('lists the variant layer', function (): void {
    file_put_contents(vaultTestDir().'/staging.web.env', "APP_NAME=Web\n");

    $this->artisan('vault:list', ['env' => 'staging', '--variant' => 'web'])
        ->expectsTable(['Key', 'Value', 'Type', 'Layer'], [
            ['APP_NAME', 'Web', 'plain', 'staging.web.env'],
            ['DB_PASSWORD', '******', 'encrypted', 'staging.env'],
        ])
        ->assertSuccessful();
});

it('reports unexpected I/O errors without their message', function (): void {
    $dir = vaultTestDir();
    app()->bind(Vault::class, static fn () => throw new ErrorException('boom TOPSECRET'));

    try {
        $this->artisan('vault:list', ['env' => 'staging'])
            ->expectsOutputToContain('ErrorException')
            ->doesntExpectOutputToContain('TOPSECRET')
            ->assertFailed();
    } finally {
        app()->instance(Vault::class, new Vault($dir));
    }
});

it('does not reveal a ciphertext copied to another key name', function (): void {
    $copied = KeyPair::seal('staging', 'OTHER_NAME', 'hunter2', $this->pair->publicKey());
    file_put_contents(vaultTestDir().'/staging.env', 'DB_PASSWORD='.$copied."\n");

    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->expectsOutputToContain('cannot decrypt "DB_PASSWORD"')
        ->assertFailed();
});
