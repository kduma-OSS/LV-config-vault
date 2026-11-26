<?php

declare(strict_types=1);

use Dotenv\Loader\Loader;
use Dotenv\Parser\Parser;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Support\Vault\KeyPair;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(function (): void {
    vaultTestSetup();
    $this->pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/default.env', "APP_NAME=Default\n");
    file_put_contents(vaultTestDir().'/staging.env', 'DB_PASSWORD='.KeyPair::seal('hunter 2', $this->pair->publicKey())."\nAPP_NAME=Staging\n");
    $this->out = vaultTestDir().'-out.env';
});
afterEach(function (): void {
    if (is_file($this->out)) {
        unlink($this->out);
    }
    vaultTestTeardown();
});

it('prints the merged decrypted dotenv to stdout', function (): void {
    $this->artisan('vault:export', ['env' => 'staging'])
        ->expectsOutputToContain('DB_PASSWORD="hunter 2"')
        ->expectsOutputToContain('APP_NAME=Staging')
        ->assertSuccessful();
});

it('writes to a file with mode 0600', function (): void {
    $this->artisan('vault:export', ['env' => 'staging', '--output' => $this->out])->assertSuccessful();

    expect(file_get_contents($this->out))->toBe("APP_NAME=Staging\nDB_PASSWORD=\"hunter 2\"\n")
        ->and(fileperms($this->out) & 0777)->toBe(0600);
});

it('asks before overwriting the output file', function (): void {
    file_put_contents($this->out, 'old');

    $this->artisan('vault:export', ['env' => 'staging', '--output' => $this->out])
        ->expectsConfirmation($this->out.' exists. Overwrite?', 'no')
        ->assertFailed();

    expect(file_get_contents($this->out))->toBe('old');
});

it('refuses to write inside public/', function (): void {
    $this->artisan('vault:export', ['env' => 'staging', '--output' => public_path('leak.env')])->assertFailed();

    expect(is_file(public_path('leak.env')))->toBeFalse();
});

it('fails clearly without a key when values are encrypted', function (): void {
    unlink(vaultTestDir().'/staging.decrypt.key');

    $this->artisan('vault:export', ['env' => 'staging'])
        ->expectsOutputToContain('no decryption key')
        ->assertFailed();
});

it('needs no key for plain-only vaults', function (): void {
    unlink(vaultTestDir().'/staging.decrypt.key');
    file_put_contents(vaultTestDir().'/staging.env', "A=1\n");

    $this->artisan('vault:export', ['env' => 'staging'])->expectsOutputToContain('A=1')->assertSuccessful();
});

it('keeps ${VAR} interpolation of plain entries so the export loads like the vault', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "APP_NAME=Staging\nMAIL_FROM_NAME=\"\${APP_NAME} Team\"\nLIT=\"a\\\\b \\\"q\\\" \\\$x\"\nS=".KeyPair::seal('p${APP_NAME}', $this->pair->publicKey())."\n");

    $this->artisan('vault:export', ['env' => 'staging', '--output' => $this->out])->assertSuccessful();

    $exported = file_get_contents($this->out);
    expect($exported)->toContain('MAIL_FROM_NAME="${APP_NAME} Team"');

    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    (new Loader)->load($repository, (new Parser)->parse($exported));

    expect($repository->get('MAIL_FROM_NAME'))->toBe('Staging Team')
        ->and($repository->get('LIT'))->toBe('a\\b "q" $x')
        ->and($repository->get('S'))->toBe('p${APP_NAME}');
});
