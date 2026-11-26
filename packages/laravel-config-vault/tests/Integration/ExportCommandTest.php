<?php

declare(strict_types=1);

use Dotenv\Loader\Loader;
use Dotenv\Parser\Parser;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Support\Vault\KeyPair;
use Support\Vault\Vault;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(function (): void {
    vaultTestSetup();
    $this->pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/default.env', "APP_NAME=Default\n");
    file_put_contents(vaultTestDir().'/staging.env', 'DB_PASSWORD='.KeyPair::seal('staging', 'DB_PASSWORD', 'hunter 2', $this->pair->publicKey())."\nAPP_NAME=Staging\n");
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

it('refuses to write inside public/ or storage/app/public', function (string $path): void {
    $this->artisan('vault:export', ['env' => 'staging', '--output' => $path])
        ->expectsOutputToContain('Refusing to write')
        ->assertFailed();

    expect(is_file($path))->toBeFalse();
})->with([
    'public' => fn () => public_path('leak.env'),
    'storage public' => fn () => storage_path('app/public/leak.env'),
    'dot segments' => fn () => public_path('../public/leak.env'),
]);

it('refuses relative paths that lead into public/', function (): void {
    $cwd = getcwd();
    chdir(base_path());

    try {
        $this->artisan('vault:export', ['env' => 'staging', '--output' => 'public/leak.env'])
            ->expectsOutputToContain('Refusing to write')
            ->assertFailed();
    } finally {
        chdir($cwd);
    }

    expect(is_file(public_path('leak.env')))->toBeFalse();
});

it('refuses an existing directory inside storage/app/public', function (): void {
    $dir = storage_path('app/public/vault-export-test');
    mkdir($dir);

    try {
        $this->artisan('vault:export', ['env' => 'staging', '--output' => $dir.'/x.env'])
            ->expectsOutputToContain('Refusing to write')
            ->assertFailed();

        expect(is_file($dir.'/x.env'))->toBeFalse();
    } finally {
        rmdir($dir);
    }
});

it('does not create missing directories for the output file', function (string $path): void {
    $this->artisan('vault:export', ['env' => 'staging', '--output' => $path])
        ->expectsOutputToContain('does not exist')
        ->assertFailed();

    expect(file_exists(dirname($path)))->toBeFalse();
})->with([
    'public' => fn () => public_path('vault-newdir/x.env'),
    'storage public nested' => fn () => storage_path('app/public/a/b/x.env'),
    'elsewhere' => fn () => sys_get_temp_dir().'/vault-export-missing-'.bin2hex(random_bytes(4)).'/x.env',
]);

it('exports a secret that ends with a newline and round trips it', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', 'NL='.KeyPair::seal('staging', 'NL', "line\n", $this->pair->publicKey())."\n");

    $this->artisan('vault:export', ['env' => 'staging', '--output' => $this->out])->assertSuccessful();

    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    (new Loader)->load($repository, (new Parser)->parse(file_get_contents($this->out)));

    expect($repository->get('NL'))->toBe("line\n");
});

it('overwrites an existing output file and tightens its mode to 0600', function (): void {
    file_put_contents($this->out, 'old');
    chmod($this->out, 0644);

    $this->artisan('vault:export', ['env' => 'staging', '--output' => $this->out])
        ->expectsConfirmation($this->out.' exists. Overwrite?', 'yes')
        ->assertSuccessful();

    clearstatcache();
    expect(fileperms($this->out) & 0777)->toBe(0600)->and(file_get_contents($this->out))->toContain('APP_NAME=Staging');
});

it('round trips a value that mixes literal and active ${X} references', function (): void {
    // the literal \${X} and the active ${X} sit in one value
    file_put_contents(vaultTestDir().'/staging.env', "X=real\nMIX=\"lit \\\${X} act \${X} \\\\ \\\"q\\\"\"\n");
    $entries = (new Vault(vaultTestDir()))->entries('staging', null);
    expect($entries['MIX']->rawValue)->toBe('lit ${X} act ${X} \\ "q"');

    $this->artisan('vault:export', ['env' => 'staging', '--output' => $this->out])->assertSuccessful();

    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    (new Loader)->load($repository, (new Parser)->parse(file_get_contents($this->out)));
    $original = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    (new Loader)->load($original, (new Parser)->parse(file_get_contents(vaultTestDir().'/staging.env')));

    expect($repository->get('MIX'))->toBe('lit ${X} act real \\ "q"')
        ->and($repository->get('MIX'))->toBe($original->get('MIX'));
});

it('keeps multibyte text before an active reference intact', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "X=real\nMB=\"zażółć \${X} \\\${X}\"\n");

    $this->artisan('vault:export', ['env' => 'staging', '--output' => $this->out])->assertSuccessful();

    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    (new Loader)->load($repository, (new Parser)->parse(file_get_contents($this->out)));

    expect($repository->get('MB'))->toBe('zażółć real ${X}');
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
    file_put_contents(vaultTestDir().'/staging.env', "APP_NAME=Staging\nMAIL_FROM_NAME=\"\${APP_NAME} Team\"\nLIT=\"a\\\\b \\\"q\\\" \\\$x\"\nS=".KeyPair::seal('staging', 'S', 'p${APP_NAME}', $this->pair->publicKey())."\n");

    $this->artisan('vault:export', ['env' => 'staging', '--output' => $this->out])->assertSuccessful();

    $exported = file_get_contents($this->out);
    expect($exported)->toContain('MAIL_FROM_NAME="${APP_NAME} Team"');

    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    (new Loader)->load($repository, (new Parser)->parse($exported));

    expect($repository->get('MAIL_FROM_NAME'))->toBe('Staging Team')
        ->and($repository->get('LIT'))->toBe('a\\b "q" $x')
        ->and($repository->get('S'))->toBe('p${APP_NAME}');
});
