<?php

declare(strict_types=1);

use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(fn () => vaultTestSetup());
afterEach(fn () => vaultTestTeardown());

it('sets a plain value', function (): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'APP_NAME', 'value' => 'My App', '--plain' => true, '--create' => true])->assertSuccessful();

    $entries = (new Vault(vaultTestDir()))->entries('staging', null);
    expect($entries['APP_NAME']->rawValue)->toBe('My App')->and($entries['APP_NAME']->encrypted)->toBeFalse();
});

it('encrypts a value from the argument using only the public key', function (): void {
    $pair = vaultTestKeys('staging', withSecretFile: false);

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'DB_PASSWORD', 'value' => 's3cr$t'])
        ->expectsOutputToContain('shell history')
        ->assertSuccessful();

    $entry = (new Vault(vaultTestDir()))->entries('staging', null)['DB_PASSWORD'];
    expect($entry->encrypted)->toBeTrue()->and($pair->open('staging', 'DB_PASSWORD', $entry->rawValue))->toBe('s3cr$t');
    expect(file_get_contents(vaultTestDir().'/staging.env'))->not->toContain('s3cr');
});

it('asks for the value with a hidden prompt', function (): void {
    $pair = vaultTestKeys('staging');

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'API_TOKEN'])
        ->expectsQuestion('Value for API_TOKEN', 'from-prompt')
        ->assertSuccessful();

    expect($pair->open('staging', 'API_TOKEN', (new Vault(vaultTestDir()))->entries('staging', null)['API_TOKEN']->rawValue))->toBe('from-prompt');
});

it('asks for a plain value with a text prompt', function (): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'MAIL_HOST', '--plain' => true, '--create' => true])
        ->expectsQuestion('Value for MAIL_HOST', 'smtp.example.com')
        ->assertSuccessful();

    expect((new Vault(vaultTestDir()))->entries('staging', null)['MAIL_HOST']->rawValue)->toBe('smtp.example.com');
});

it('writes to the variant layer and reports the override', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "FOO=base\n");
    file_put_contents(vaultTestDir().'/default.env', "FOO=default\n");

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'FOO', 'value' => 'web', '--plain' => true, '--variant' => 'web'])
        ->expectsOutputToContain('staging.web.env')
        ->expectsOutputToContain('Overrides the value from')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.web.env'))->toBe("FOO=web\n")
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->toBe("FOO=base\n");
});

it('reports when a variant layer shadows the new value', function (): void {
    file_put_contents(vaultTestDir().'/staging.web.env', "FOO=web\n");

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'FOO', 'value' => 'base', '--plain' => true, '--create' => true])
        ->expectsOutputToContain('Shadowed by the value in')
        ->assertSuccessful();
});

it('rejects invalid key names', function (string $name): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => $name, 'value' => 'x', '--plain' => true])->assertFailed();
    expect(is_file(vaultTestDir().'/staging.env'))->toBeFalse();
})->with(['lower', '1ABC', 'A-B', 'A B']);

it('fails to encrypt without a public key', function (): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'SECRET', 'value' => 'x'])->assertFailed();
});

it('never writes to default.env', function (): void {
    $this->artisan('vault:set', ['env' => 'default', 'key' => 'X', 'value' => 'x', '--plain' => true])->assertFailed();
    expect(is_file(vaultTestDir().'/default.env'))->toBeFalse();
});

it('rejects an empty value unless --allow-empty', function (): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'EMPTY', 'value' => '', '--plain' => true, '--create' => true])
        ->expectsOutputToContain('Empty value rejected')
        ->assertFailed();
    expect(is_file(vaultTestDir().'/staging.env'))->toBeFalse();

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'EMPTY', 'value' => '', '--plain' => true, '--allow-empty' => true, '--create' => true])->assertSuccessful();

    expect((new Vault(vaultTestDir()))->entries('staging', null)['EMPTY']->rawValue)->toBe('');
});

it('rejects an empty prompt answer', function (): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'EMPTY', '--plain' => true, '--create' => true])
        ->expectsQuestion('Value for EMPTY', '')
        ->assertFailed();
});

it('reads the value from a piped stdin and strips one trailing newline', function (): void {
    $pair = vaultTestKeys('staging', withSecretFile: false);
    vaultTestStdin("multi\nline secret\n\n");

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'PIPED'])->assertSuccessful();

    expect($pair->open('staging', 'PIPED', (new Vault(vaultTestDir()))->entries('staging', null)['PIPED']->rawValue))->toBe("multi\nline secret\n");
});

it('rejects an empty piped stdin', function (): void {
    vaultTestKeys('staging', withSecretFile: false);
    vaultTestStdin('');

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'PIPED'])
        ->expectsOutputToContain('Empty value rejected')
        ->assertFailed();

    expect(is_file(vaultTestDir().'/staging.env'))->toBeFalse();
});

it('accepts an empty piped stdin with --allow-empty', function (): void {
    vaultTestStdin('');

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'PIPED', '--plain' => true, '--allow-empty' => true, '--create' => true])->assertSuccessful();

    expect((new Vault(vaultTestDir()))->entries('staging', null)['PIPED']->rawValue)->toBe('');
});

it('rejects a plain value that looks like an encrypted one', function (string $value): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'X', 'value' => $value, '--plain' => true, '--create' => true])
        ->expectsOutputToContain('must not start with "vault:"')
        ->assertFailed();

    expect(file_exists(vaultTestDir().'/staging.env'))->toBeFalse();
})->with(['vault:v1:AAAA', 'vault:whatever']);

it('creates a new environment with --plain only when asked or when it has a key pair', function (): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'A', 'value' => '1', '--plain' => true])
        ->expectsOutputToContain('unknown environment "staging"')
        ->assertFailed();
    expect(is_file(vaultTestDir().'/staging.env'))->toBeFalse();

    vaultTestKeys('staging');
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'A', 'value' => '1', '--plain' => true])->assertSuccessful();
});

it('checks the public key before asking for an encrypted value', function (): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'SECRET'])
        ->expectsOutputToContain('public key for environment "staging" not found')
        ->assertFailed();
});

it('binds the encrypted value to the environment and the key name', function (): void {
    $pair = vaultTestKeys('staging', withSecretFile: false);

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'ONE', 'value' => 'v'])->assertSuccessful();

    $raw = (new Vault(vaultTestDir()))->entries('staging', null)['ONE']->rawValue;

    expect($pair->open('staging', 'ONE', $raw))->toBe('v')
        ->and(fn () => $pair->open('staging', 'TWO', $raw))->toThrow(VaultException::class)
        ->and(fn () => $pair->open('local', 'ONE', $raw))->toThrow(VaultException::class);
});

it('creates vault/.gitignore when it creates the vault directory', function (): void {
    vaultTestTeardown();
    $dir = sys_get_temp_dir().'/vault-cmd-new-'.bin2hex(random_bytes(4));
    app()->instance(Vault::class, new Vault($dir));

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'A', 'value' => 'x', '--plain' => true, '--create' => true])->assertSuccessful();

    expect((new Vault($dir))->missingGitignorePatterns())->toBe([]);
    exec('rm -rf '.escapeshellarg($dir));
    vaultTestSetup();
});

it('refuses to encrypt a VITE_ or MIX_ value but stores it plain', function (): void {
    vaultTestKeys('staging');

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'VITE_TOKEN', 'value' => 'x'])
        ->expectsOutputToContain('would be public in the JS bundle')
        ->assertFailed();
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'MIX_TOKEN', 'value' => 'x'])->assertFailed();
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'VITE_TITLE', 'value' => 'x', '--plain' => true])->assertSuccessful();
});

it('writes --comment as an inline comment', function (): void {
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'APP_NAME', 'value' => 'My App', '--plain' => true, '--create' => true, '--comment' => 'The name'])
        ->expectsOutputToContain('Comment set.')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("APP_NAME=\"My App\" # The name\n");
});

it('removes the comment with an empty --comment', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "# above\nAPP_NAME=x # inline\n");

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'APP_NAME', 'value' => 'y', '--plain' => true, '--comment' => ''])
        ->expectsOutputToContain('Comment removed.')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("APP_NAME=y\n");
});

it('rejects an invalid comment before asking for the value and without echoing it', function (): void {
    $text = "bad \x01 secret-looking";

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'APP_NAME', '--plain' => true, '--create' => true, '--comment' => $text])
        ->doesntExpectOutputToContain('secret-looking')
        ->assertFailed(); // an unexpected prompt would fail the test

    expect(is_file(vaultTestDir().'/staging.env'))->toBeFalse();
});

it('keeps the existing comment when the value changes without --comment', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "# above\nAPP_NAME=old # inline\n");

    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'APP_NAME', 'value' => 'new', '--plain' => true])->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# above\nAPP_NAME=new # inline\n");
});

it('disables and enables an environment and its variants without changing the shared layer', function (): void {
    $dir = vaultTestDir();
    file_put_contents($dir.'/default.env', "FEATURE=default\n");
    file_put_contents($dir.'/staging.env', "FEATURE=base\n");
    file_put_contents($dir.'/staging.web.env', "FEATURE=web\n");
    $vault = new Vault($dir);

    $this->artisan('vault:disable', ['env' => 'staging', 'key' => 'FEATURE', '--variant' => 'web'])->assertSuccessful();
    expect($vault->entries('staging', 'web')['FEATURE']->rawValue)->toBe('base');

    $this->artisan('vault:disable', ['env' => 'staging', 'key' => 'FEATURE', '--everywhere' => true])->assertSuccessful();
    expect($vault->entries('staging', 'web')['FEATURE']->rawValue)->toBe('default');

    $this->artisan('vault:disable', ['env' => 'default', 'key' => 'FEATURE'])->assertSuccessful();
    expect($vault->entries('staging', 'web'))->not->toHaveKey('FEATURE');

    $this->artisan('vault:enable', ['env' => 'staging', 'key' => 'FEATURE', '--everywhere' => true])->assertSuccessful();
    expect($vault->entries('staging', 'web')['FEATURE']->rawValue)->toBe('web')
        ->and($vault->entries('staging', null)['FEATURE']->rawValue)->toBe('base');
});

it('preflights every layer before disabling an environment everywhere', function (): void {
    $dir = vaultTestDir();
    $base = "FEATURE=base\n";
    $variant = "FEATURE=\"first\nsecond\"\n";
    file_put_contents($dir.'/staging.env', $base);
    file_put_contents($dir.'/staging.web.env', $variant);

    $this->artisan('vault:disable', ['env' => 'staging', 'key' => 'FEATURE', '--everywhere' => true])->assertFailed();

    expect(file_get_contents($dir.'/staging.env'))->toBe($base)
        ->and(file_get_contents($dir.'/staging.web.env'))->toBe($variant);
});
