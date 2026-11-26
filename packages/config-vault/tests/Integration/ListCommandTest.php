<?php

declare(strict_types=1);

use Illuminate\Support\Env;
use KDuma\LaravelConfigVault\KeyPair;
use KDuma\LaravelConfigVault\Vault;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(function (): void {
    vaultTestSetup();
    $this->pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/default.env', "VT_APP_NAME=Default\n");
    file_put_contents(vaultTestDir().'/staging.env', 'VT_DB_PASSWORD='.KeyPair::seal('staging', 'VT_DB_PASSWORD', 'hunter2', $this->pair->publicKey())."\nVT_APP_NAME=Staging\n");
});
afterEach(fn () => vaultTestTeardown());

it('masks encrypted values and shows layers', function (): void {
    $this->artisan('vault:list', ['env' => 'staging'])
        ->expectsTable(['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env'], [
            ['VT_APP_NAME', 'Staging', KeyPair::fingerprint('Staging'), 'plain', 'staging.env', ''],
            ['VT_DB_PASSWORD', '******', KeyPair::fingerprint('hunter2'), 'encrypted', 'staging.env', ''],
        ])
        ->assertSuccessful();
});

it('works without any key when not revealing', function (): void {
    unlink(vaultTestDir().'/staging.decrypt.key');

    $this->artisan('vault:list', ['env' => 'staging'])->doesntExpectOutputToContain('hunter2')->assertSuccessful();
});

it('reveals values using the key from the file', function (): void {
    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->expectsTable(['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env'], [
            ['VT_APP_NAME', 'Staging', KeyPair::fingerprint('Staging'), 'plain', 'staging.env', ''],
            ['VT_DB_PASSWORD', 'hunter2', KeyPair::fingerprint('hunter2'), 'encrypted', 'staging.env', ''],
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
    file_put_contents(vaultTestDir().'/staging.web.env', "VT_APP_NAME=Web\n");

    $this->artisan('vault:list', ['env' => 'staging', '--variant' => 'web'])
        ->expectsTable(['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env'], [
            ['VT_APP_NAME', 'Web', KeyPair::fingerprint('Web'), 'plain', 'staging.web.env', ''],
            ['VT_DB_PASSWORD', '******', KeyPair::fingerprint('hunter2'), 'encrypted', 'staging.env', ''],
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
    file_put_contents(vaultTestDir().'/staging.env', 'VT_DB_PASSWORD='.$copied."\n");

    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->expectsOutputToContain('cannot decrypt "VT_DB_PASSWORD"')
        ->assertFailed();
});

it('marks entries that the real env or .env already define', function (): void {
    Env::getRepository()->set('VT_APP_NAME', '');

    try {
        $this->artisan('vault:list', ['env' => 'staging'])
            ->expectsTable(['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env'], [
                ['VT_APP_NAME', 'Staging', KeyPair::fingerprint('Staging'), 'plain', 'staging.env', 'yes'],
                ['VT_DB_PASSWORD', '******', KeyPair::fingerprint('hunter2'), 'encrypted', 'staging.env', ''],
            ])
            ->assertSuccessful();
    } finally {
        Env::getRepository()->clear('VT_APP_NAME');
    }
});

it('fails for an unknown environment', function (): void {
    $this->artisan('vault:list', ['env' => 'nope'])->expectsOutputToContain('unknown environment "nope"')->assertFailed();
});
