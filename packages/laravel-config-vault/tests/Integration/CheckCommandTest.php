<?php

declare(strict_types=1);

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;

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

it('fails for an unknown environment', function (): void {
    vaultTestKeys('staging');

    $this->artisan('vault:check', ['env' => 'nosuch'])->expectsOutputToContain('unknown environment')->assertFailed();
});

it('decrypts every entry with --decrypt', function (): void {
    $pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'x', $pair->publicKey())."\nB=plain\n");
    file_put_contents(vaultTestDir().'/staging.web.env', 'C='.KeyPair::seal('staging', 'C', 'y', $pair->publicKey())."\n");

    $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->expectsOutputToContain('Decrypted 2 entries')->assertSuccessful();
    $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true, '--variant' => 'web'])->expectsOutputToContain('Decrypted 3 entries')->assertSuccessful();
    $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true, '--variant' => 'nosuch'])->expectsOutputToContain('does not exist')->assertFailed();
});

it('defaults --decrypt to APP_ENV when no environment is given', function (): void {
    $pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'x', $pair->publicKey())."\n");
    $saved = [$_SERVER['APP_ENV'] ?? null, $_ENV['APP_ENV'] ?? null];
    $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'staging';

    try {
        $this->artisan('vault:check', ['--decrypt' => true])->expectsOutputToContain('Decrypted 1 entries of "staging"')->assertSuccessful();
    } finally {
        [$_SERVER['APP_ENV'], $_ENV['APP_ENV']] = $saved;
    }
});

it('fails --decrypt without the key or with a ciphertext of another key, without touching config', function (): void {
    $pair = vaultTestKeys('staging', withSecretFile: false);
    file_put_contents(vaultTestDir().'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'x', $pair->publicKey())."\n");

    $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->expectsOutputToContain('no decryption key')->assertFailed();

    file_put_contents(vaultTestDir().'/staging.decrypt.key', KeyPair::generate()->secretKey()."\n");
    app()->forgetInstance(KeyResolver::class);
    $this->artisan('vault:check', ['env' => 'staging', '--decrypt' => true])->expectsOutputToContain('wrong environment key')->assertFailed();
});

it('reports a corrupt public key by file name', function (): void {
    file_put_contents(vaultTestDir().'/staging.public.key', "garbage\n");
    file_put_contents(vaultTestDir().'/staging.env', 'A=vault:v1:abcdef01:12345678:QUFB'."\n");

    $this->artisan('vault:check')->expectsOutputToContain('staging.public.key is not a valid key')->assertFailed();
});

it('reports a missing or incomplete vault/.gitignore once the vault has files', function (): void {
    vaultTestKeys('staging', withSecretFile: false);
    unlink(vaultTestDir().'/.gitignore');

    $this->artisan('vault:check')->expectsOutputToContain('.gitignore')->assertFailed();

    file_put_contents(vaultTestDir().'/.gitignore', "*.decrypt.key\n*.bak\n");
    $this->artisan('vault:check')->expectsOutputToContain('.vault-*')->assertFailed();

    file_put_contents(vaultTestDir().'/.gitignore', "*.decrypt.key\n*.bak\n.vault-*\n");
    $this->artisan('vault:check')->assertSuccessful();
});

it('does not require vault/.gitignore for a directory without layers or keys', function (): void {
    $this->artisan('vault:check')->assertSuccessful();
});

it('fails on an encrypted VITE_ value and on a malformed fingerprint', function (): void {
    $pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/staging.env', 'VITE_A='.KeyPair::seal('staging', 'VITE_A', 'x', $pair->publicKey())."\n");

    $this->artisan('vault:check')->expectsOutputToContain('VITE_A would be public')->assertFailed();

    file_put_contents(vaultTestDir().'/staging.env', 'A=vault:v1:'.KeyPair::keyId($pair->publicKey()).":ZZZZZZZZ:QUFB\n");
    $this->artisan('vault:check')->expectsOutputToContain('<kid>:<fp>:<base64>')->assertFailed();
});

it('fails on a public name that references an encrypted entry, directly or through plain entries', function (): void {
    $pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/staging.env', "VITE_DSN=\"https://\${DB_URL}\"\nDB_URL=\"\${DB_PASSWORD}@x\"\nMIX_OK=\"\${PLAIN}\"\nPLAIN=1\nDB_PASSWORD=".KeyPair::seal('staging', 'DB_PASSWORD', 'x', $pair->publicKey())."\n");

    $this->artisan('vault:check', ['--allow-ref' => ['DB_URL', 'PLAIN']])->expectsOutputToContain('VITE_DSN -> DB_URL -> DB_PASSWORD (encrypted) would be public in the bundle')->assertFailed();

    file_put_contents(vaultTestDir().'/staging.env', "VITE_DSN=\"\${PLAIN}\"\nPLAIN=1\nDB_PASSWORD=".KeyPair::seal('staging', 'DB_PASSWORD', 'x', $pair->publicKey())."\n");
    $this->artisan('vault:check', ['--allow-ref' => ['PLAIN']])->assertSuccessful();
});

it('fails on a public reference that is neither exported nor allowed, unless --allow-ref lists it', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_NAME=\"\${APP_NAME}\"\n");

    $this->artisan('vault:check')->expectsOutputToContain('--allow-ref=APP_NAME')->assertFailed();
    $this->artisan('vault:check', ['--allow-ref' => ['APP_NAME']])->assertSuccessful();
    $this->artisan('vault:check', ['--allow-ref' => ['APP_KEY']])->expectsOutputToContain('a key can never be public')->assertFailed();
});

it('accepts public references listed in vault/config.json without flags, and reports its problems', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_NAME=\"\${APP_NAME}\"\n");
    file_put_contents(vaultTestDir().'/config.json', '{"public": {"references": ["APP_NAME"]}}');

    $this->artisan('vault:check')->assertSuccessful();

    file_put_contents(vaultTestDir().'/config.json', '{"public": {"references": ["APP_KEY"]}}');
    $this->artisan('vault:check')->expectsOutputToContain('public.references[0]: APP_KEY: a key can never be public')->assertFailed();
});

it('lints the public prefixes declared in vault/config.json', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "PUSHER_KEY=\"\${NOPE}\"\n");
    $this->artisan('vault:check')->assertSuccessful();

    file_put_contents(vaultTestDir().'/config.json', '{"public": {"prefixes": ["PUSHER_"]}}');
    $this->artisan('vault:check')->expectsOutputToContain('PUSHER_KEY -> NOPE')->assertFailed();
});

it('prints file names with console tags and escapes escaped and safe', function (): void {
    file_put_contents(vaultTestDir().'/default.env', "A=1\n");
    file_put_contents(vaultTestDir().'/staging.<error>.env', "B=1\n");
    file_put_contents(vaultTestDir()."/x\e[31my.env", "B=1\n");

    expect(Artisan::call('vault:check'))->toBe(1);

    $output = Artisan::output();

    expect($output)->toContain('staging.\x3Cerror\x3E.env')->toContain('x\x1B[31my.env')->not->toContain("\e");
});
