<?php

declare(strict_types=1);

use Illuminate\Support\Env;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;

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
        ->expectsTable(['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env', 'Comment'], [
            ['VT_APP_NAME', 'Staging', KeyPair::fingerprint('Staging'), 'plain', 'staging.env', '', ''],
            ['VT_DB_PASSWORD', '******', KeyPair::fingerprint('hunter2'), 'encrypted', 'staging.env', '', ''],
        ])
        ->assertSuccessful();
});

it('works without any key when not revealing', function (): void {
    unlink(vaultTestDir().'/staging.decrypt.key');

    $this->artisan('vault:list', ['env' => 'staging'])->doesntExpectOutputToContain('hunter2')->assertSuccessful();
});

it('reveals values using the key from the file', function (): void {
    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->expectsTable(['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env', 'Comment'], [
            ['VT_APP_NAME', 'Staging', KeyPair::fingerprint('Staging'), 'plain', 'staging.env', '', ''],
            ['VT_DB_PASSWORD', 'hunter2', KeyPair::fingerprint('hunter2'), 'encrypted', 'staging.env', '', ''],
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
        ->expectsTable(['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env', 'Comment'], [
            ['VT_APP_NAME', 'Web', KeyPair::fingerprint('Web'), 'plain', 'staging.web.env', '', ''],
            ['VT_DB_PASSWORD', '******', KeyPair::fingerprint('hunter2'), 'encrypted', 'staging.env', '', ''],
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
            ->expectsTable(['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env', 'Comment'], [
                ['VT_APP_NAME', 'Staging', KeyPair::fingerprint('Staging'), 'plain', 'staging.env', 'yes', ''],
                ['VT_DB_PASSWORD', '******', KeyPair::fingerprint('hunter2'), 'encrypted', 'staging.env', '', ''],
            ])
            ->assertSuccessful();
    } finally {
        Env::getRepository()->clear('VT_APP_NAME');
    }
});

it('fails for an unknown environment', function (): void {
    $this->artisan('vault:list', ['env' => 'nope'])->expectsOutputToContain('unknown environment "nope"')->assertFailed();
});

it('shows values with console tags and control characters literally and safely', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VT_TAG=\"Ops <info>Team</info>\"\nVT_ESC=\"a\e[31mb\u{9b}c\u{202E}d\"\n");

    expect(Artisan::call('vault:list', ['env' => 'staging']))->toBe(0);

    $output = Artisan::output();

    expect($output)->toContain('Ops <info>Team</info>')->toContain('a?[31mb?c?d')->not->toContain("\e")->not->toContain("\u{9b}")->not->toContain("\u{202E}");
});

it('marks revealed values whose control characters were replaced', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VT_ESC=\"a\e[31mb\"\nVT_OK=fine\n");

    expect(Artisan::call('vault:list', ['env' => 'staging', '--reveal' => true]))->toBe(0);

    $output = Artisan::output();

    expect($output)->toContain('a?[31mb')->toContain('(?)')->toContain('Values of rows typed "(?)" contain control characters shown as ?; use export for the exact value.')
        ->and(substr_count($output, '(?)'))->toBe(2); // the marked row and the footnote
});

it('has no notice when no value was altered', function (): void {
    expect(Artisan::call('vault:list', ['env' => 'staging', '--reveal' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain('control characters');
});

it('notes that a key command is running before revealing, once, and only then', function (): void {
    Env::getRepository()->set('VAULT_DECRYPTION_KEY_COMMAND_STAGING', 'echo '.escapeshellarg($this->pair->secretKey()));

    try {
        $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
            ->expectsOutputToContain('Resolving the private key for staging… the terminal or YubiKey may ask for a PIN or touch.')
            ->assertSuccessful();

        // memoized now: the shared resolver does not run the command again, so no note
        $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
            ->doesntExpectOutputToContain('Resolving the private key')
            ->assertSuccessful();

        app()->forgetInstance(KeyResolver::class);

        // without --reveal no key is needed, so no note
        $this->artisan('vault:list', ['env' => 'staging'])->doesntExpectOutputToContain('Resolving the private key')->assertSuccessful();
    } finally {
        Env::getRepository()->clear('VAULT_DECRYPTION_KEY_COMMAND_STAGING');
    }
});

it('prints no key note when no key command is configured', function (): void {
    $this->artisan('vault:list', ['env' => 'staging', '--reveal' => true])
        ->doesntExpectOutputToContain('Resolving the private key')
        ->assertSuccessful();
});

it('shows the comments of the entries in a Comment column, line breaks as a marker', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "# Shown name\n# second line\nVT_APP_NAME=Staging # inline\nVT_OTHER=1 # <b>tag</b>\n");

    $this->artisan('vault:list', ['env' => 'staging'])
        ->expectsOutputToContain('Shown name ⏎ second line ⏎ inline')
        ->expectsOutputToContain('<b>tag</b>')
        ->assertSuccessful();
});

it('truncates a long comment', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', 'VT_APP_NAME=Staging # '.str_repeat('word ', 30)."\n");

    $this->artisan('vault:list', ['env' => 'staging'])
        ->doesntExpectOutputToContain(str_repeat('word ', 30))
        ->expectsOutputToContain('…')
        ->assertSuccessful();
});
