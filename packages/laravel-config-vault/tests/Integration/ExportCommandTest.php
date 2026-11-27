<?php

declare(strict_types=1);

use Dotenv\Loader\Loader;
use Dotenv\Parser\Parser;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Env;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\LaravelConfigVault\VaultBootstrapper;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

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

it('exports the resolved values as literals, exactly as the app sees them', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "APP_NAME=Staging\nMAIL_FROM_NAME=\"\${APP_NAME} Team\"\nLIT=\"a\\\\b \\\"q\\\" \\\$x zażółć\"\nS=".KeyPair::seal('staging', 'S', 'p${APP_NAME}', $this->pair->publicKey())."\n");

    $this->artisan('vault:export', ['env' => 'staging', '--output' => $this->out])->assertSuccessful();

    $exported = file_get_contents($this->out);
    expect($exported)->toContain('MAIL_FROM_NAME="Staging Team"')->not->toContain('${APP_NAME} Team');

    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    (new Loader)->load($repository, (new Parser)->parse($exported));

    expect($repository->get('MAIL_FROM_NAME'))->toBe('Staging Team')
        ->and($repository->get('LIT'))->toBe('a\\b "q" $x zażółć')
        ->and($repository->get('S'))->toBe('p${APP_NAME}');
});

it('fails for an unknown environment', function (): void {
    $this->artisan('vault:export', ['env' => 'nope'])->expectsOutputToContain('unknown environment "nope"')->assertFailed();
});

it('exports only the selected prefixes as json without needing the key', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_TITLE='Hi \"there\" zażółć'\nMIX_X=1\nAPP_NAME=Staging\nDB_PASSWORD=".KeyPair::seal('staging', 'DB_PASSWORD', 'x', $this->pair->publicKey())."\n");
    unlink(vaultTestDir().'/staging.decrypt.key');

    $this->artisan('vault:export', ['env' => 'staging', '--only' => ['VITE_', 'MIX_'], '--format' => 'json', '--output' => $this->out])->assertSuccessful();

    expect(json_decode((string) file_get_contents($this->out), true))->toBe(['VITE_TITLE' => 'Hi "there" zażółć', 'MIX_X' => '1']);
});

it('exports an empty json object when nothing matches', function (): void {
    $this->artisan('vault:export', ['env' => 'staging', '--only' => ['VITE_'], '--format' => 'json'])
        ->expectsOutputToContain('{}')
        ->assertSuccessful();
});

it('filters dotenv output with --only and rejects an unknown format', function (): void {
    $this->artisan('vault:export', ['env' => 'staging', '--only' => ['APP_'], '--output' => $this->out])->assertSuccessful();
    expect(file_get_contents($this->out))->toBe("APP_NAME=Staging\n");

    $this->artisan('vault:export', ['env' => 'staging', '--format' => 'yaml'])->assertFailed();
});

it('resolves references to variables that only the environment defines', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_APP_NAME=\"\${VT_EXPORT_NAME}\"\nOTHER=1\n");
    Env::getRepository()->set('VT_EXPORT_NAME', 'From env');

    try {
        $this->artisan('vault:export', ['env' => 'staging', '--only' => ['VITE_'], '--format' => 'json', '--output' => $this->out])->assertSuccessful();
    } finally {
        Env::getRepository()->clear('VT_EXPORT_NAME');
    }

    expect(json_decode((string) file_get_contents($this->out), true))->toBe(['VITE_APP_NAME' => 'From env']);
});

/**
 * Boots the vault in-process like a queue worker of another environment does, runs $test and restores
 * argv, APP_ENV and the given names (Env repository, $_ENV, $_SERVER, putenv).
 *
 * @param  list<string>  $names
 */
function vaultTestAsWorker(string $appEnv, array $names, Closure $test): void
{
    $saved = ['argv' => $_SERVER['argv'] ?? null, 'APP_ENV' => Env::get('APP_ENV')];
    Env::getRepository()->clear('APP_ENV');
    Env::getRepository()->set('APP_ENV', $appEnv);
    $_SERVER['argv'] = ['artisan', 'queue:work'];
    app()->forgetInstance(KeyResolver::class);

    try {
        VaultBootstrapper::boot(app());
        $test();
    } finally {
        VaultBootstrapper::forgetLoadedNames();

        foreach (['APP_ENV', ...$names] as $name) {
            Env::getRepository()->clear($name);
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }

        if (is_string($saved['APP_ENV'])) {
            Env::getRepository()->set('APP_ENV', $saved['APP_ENV']);
        }

        $_SERVER['argv'] = $saved['argv'];
    }
}

it('does not treat values a running app loaded from the vault as environment overrides', function (): void {
    $prod = vaultTestKeys('production');
    file_put_contents(vaultTestDir().'/production.env', "DB_HOST=prod-host\nDB_PASSWORD=".KeyPair::seal('production', 'DB_PASSWORD', 'prod-pw', $prod->publicKey())."\n");
    file_put_contents(vaultTestDir().'/staging.env', "DB_HOST=staging-host\nDB_URL=\"\${DB_HOST}\"\nDB_PASSWORD=".KeyPair::seal('staging', 'DB_PASSWORD', 'staging-pw', $this->pair->publicKey())."\n");

    vaultTestAsWorker('production', ['DB_HOST', 'DB_PASSWORD', 'DB_URL'], function (): void {
        expect(Env::get('DB_PASSWORD'))->toBe('prod-pw')->and(Env::get('DB_HOST'))->toBe('prod-host');

        $this->artisan('vault:export', ['env' => 'staging', '--format' => 'json', '--output' => $this->out])->assertSuccessful();

        expect(json_decode((string) file_get_contents($this->out), true))
            ->toEqual(['APP_NAME' => 'Default', 'DB_HOST' => 'staging-host', 'DB_URL' => 'staging-host', 'DB_PASSWORD' => 'staging-pw']);
    });
});

it('still lets a real environment value set before boot override the vault in the export', function (): void {
    file_put_contents(vaultTestDir().'/production.env', "DB_HOST=prod-host\n");
    file_put_contents(vaultTestDir().'/staging.env', "DB_HOST=staging-host\nDB_URL=\"\${DB_HOST}\"\n");
    Env::getRepository()->set('DB_HOST', 'real-host');

    vaultTestAsWorker('production', ['DB_HOST', 'DB_URL'], function (): void {
        expect(Env::get('DB_HOST'))->toBe('real-host');

        $this->artisan('vault:export', ['env' => 'staging', '--format' => 'json', '--output' => $this->out])->assertSuccessful();

        expect(json_decode((string) file_get_contents($this->out), true))->toEqual(['APP_NAME' => 'Default', 'DB_HOST' => 'real-host', 'DB_URL' => 'real-host']);
    });
});

it('marks the names a worker loaded from the vault in the environment for child processes', function (): void {
    file_put_contents(vaultTestDir().'/production.env', "DB_HOST=prod-host\nDB_PORT=5432\n");

    try {
        vaultTestAsWorker('production', ['DB_HOST', 'DB_PORT'], function (): void {
            $names = explode(',', (string) getenv('VAULT_LOADED'));

            expect($names)->toContain('DB_HOST', 'DB_PORT')
                ->and(explode(',', $_SERVER['VAULT_LOADED']))->toBe($names);
        });

        expect(getenv('VAULT_LOADED'))->toBeFalse()->and($_SERVER)->not->toHaveKey('VAULT_LOADED');
    } finally {
        VaultBootstrapper::forgetLoadedNames();
    }
});

it('does not take values inherited from a parent that loaded a vault for overrides', function (): void {
    $prod = vaultTestKeys('production');
    file_put_contents(vaultTestDir().'/production.env', "DB_HOST=prod-host\nDB_PASSWORD=".KeyPair::seal('production', 'DB_PASSWORD', 'prod-pw', $prod->publicKey())."\n");
    file_put_contents(vaultTestDir().'/staging.env', "DB_HOST=staging-host\nDB_PASSWORD=".KeyPair::seal('staging', 'DB_PASSWORD', 'staging-pw', $this->pair->publicKey())."\n");

    // what a child process sees: the parent's values and marker, but an empty static list
    VaultBootstrapper::forgetLoadedNames();
    $names = ['DB_HOST', 'DB_PASSWORD', 'VAULT_LOADED'];

    try {
        foreach (['DB_HOST' => 'prod-host', 'DB_PASSWORD' => 'prod-pw', 'VAULT_LOADED' => 'DB_PASSWORD,DB_HOST'] as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv($name.'='.$value);
        }

        $this->artisan('vault:export', ['env' => 'staging', '--format' => 'json', '--output' => $this->out])->assertSuccessful();

        expect(json_decode((string) file_get_contents($this->out), true))
            ->toEqual(['APP_NAME' => 'Default', 'DB_HOST' => 'staging-host', 'DB_PASSWORD' => 'staging-pw']);
    } finally {
        foreach ($names as $name) {
            Env::getRepository()->clear($name);
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
    }
});

/** Runs a command with a console output whose stderr is separate from stdout; returns [exit code, stdout, stderr]. */
function vaultTestRunSplit(string $command, array $parameters): array
{
    $output = new class extends StreamOutput implements ConsoleOutputInterface
    {
        private StreamOutput $error;

        public function __construct()
        {
            parent::__construct(fopen('php://memory', 'w+'));
            $this->error = new StreamOutput(fopen('php://memory', 'w+'));
        }

        public function getErrorOutput(): OutputInterface
        {
            return $this->error;
        }

        public function setErrorOutput(OutputInterface $error): void {}

        public function section(): ConsoleSectionOutput
        {
            throw new LogicException('unused');
        }

        public function contents(bool $error = false): string
        {
            $stream = $error ? $this->error->getStream() : $this->getStream();
            rewind($stream);

            return (string) stream_get_contents($stream);
        }
    };

    $code = app(Kernel::class)->call($command, $parameters, $output);

    return [$code, $output->contents(), $output->contents(true)];
}

it('exports with --public --allow-ref: pure json on stdout, override lines on stderr', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_LABEL=\"\${VT_LABEL}\"\nVITE_OK=vault\nVT_LABEL=app\nDB_PASSWORD=".KeyPair::seal('staging', 'DB_PASSWORD', 'hunter 2', $this->pair->publicKey())."\n");
    Env::getRepository()->set('VITE_OK', 'from-env');

    try {
        [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json', '--allow-ref' => ['VT_LABEL']]);
    } finally {
        Env::getRepository()->clear('VITE_OK');
    }

    expect($code)->toBe(0)
        ->and(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR))->toBe(['VITE_LABEL' => 'app', 'VITE_OK' => 'from-env'])
        ->and($stderr)->toBe("[config-vault] VITE_OK is set by the environment and overrides the vault; that value will be public\n");
});

it('fails --public on a reference that is neither exported nor allowed', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_LABEL=\"\${CI_TOKEN}\"\n");

    [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json']);

    expect($code)->toBe(1)
        ->and($stdout.$stderr)->toContain('VITE_LABEL -> CI_TOKEN is neither exported nor allowed', '--allow-ref=CI_TOKEN');
});

it('exports --public with the references of vault/config.json and no flags; an invalid entry fails', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_LABEL=\"\${VT_LABEL}\"\nVT_LABEL=app\n");
    file_put_contents(vaultTestDir().'/config.json', '{"public": {"references": ["VT_LABEL"]}}');

    [$code, $stdout] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json']);
    expect($code)->toBe(0)->and(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR))->toBe(['VITE_LABEL' => 'app']);

    file_put_contents(vaultTestDir().'/config.json', '{"public": {"references": ["VT_LABEL", "APP_KEY"]}}');
    [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json']);
    expect($code)->toBe(1)->and($stdout.$stderr)->toContain('public.references[1]: APP_KEY: a key can never be public');
});

it('exports --public without --only by the vault prefixes: never a plain DB_HOST', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "DB_HOST=db\nVITE_A=1\nMIX_B=2\nPUSHER_KEY=3\n");

    [$code, $stdout] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--format' => 'json']);
    expect($code)->toBe(0)->and(array_keys(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)))->toBe(['VITE_A', 'MIX_B']);

    file_put_contents(vaultTestDir().'/config.json', '{"public": {"prefixes": ["VITE_", "PUSHER_"]}}');
    [$code, $stdout] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--format' => 'json']);
    expect($code)->toBe(0)->and(array_keys(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)))->toBe(['VITE_A', 'PUSHER_KEY']);

    [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['DB_'], '--format' => 'json']);
    expect($code)->toBe(1)->and($stdout.$stderr)->toContain('--only=DB_ is not a public prefix of the vault; add it to public.prefixes in vault/config.json');
});

it('rejects --allow-ref without --public and keys in the list', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "A=1\n");

    [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--allow-ref' => ['A']]);
    expect($code)->toBe(1)->and($stdout.$stderr)->toContain('--allow-ref is only valid with --public');

    [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--allow-ref' => ['APP_KEY']]);
    expect($code)->toBe(1)->and($stdout.$stderr)->toContain('--allow-ref=APP_KEY: a key can never be public');
});

it('accepts --strict only together with --public', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_A=1\n");

    [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--strict' => true, '--only' => ['VITE_'], '--format' => 'json']);
    expect($code)->toBe(1)->and($stdout.$stderr)->toContain('--strict is only valid with --public');

    [$code, $stdout] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--strict' => true, '--only' => ['VITE_'], '--format' => 'json']);
    expect($code)->toBe(0)->and(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR))->toBe(['VITE_A' => '1']);

    file_put_contents(vaultTestDir().'/staging.env', "VITE_A=\"\${NOPE}\"\n");
    [$code] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--strict' => true, '--only' => ['VITE_'], '--format' => 'json']);
    expect($code)->toBe(1);
});

it('reports every public violation on its own error line', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_A=\"\${NOPE}\"\nVITE_B=\"\${NOPE2}\"\n");

    [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--strict' => true, '--only' => ['VITE_'], '--format' => 'json']);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout.$stderr))));

    expect($code)->toBe(1)
        ->and($lines)->toContain(
            'ERROR  VITE_A -> NOPE is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=NOPE (or add NOPE to public.references in vault/config.json) if it is meant to be public.',
            'ERROR  VITE_B -> NOPE2 is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=NOPE2 (or add NOPE2 to public.references in vault/config.json) if it is meant to be public.',
        );
});

it('fails --public when a selected entry references an encrypted one', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "VITE_DSN=\"https://\${DB_PASSWORD}@x\"\nDB_PASSWORD=".KeyPair::seal('staging', 'DB_PASSWORD', 'hunter 2', $this->pair->publicKey())."\n");

    [$code, $stdout, $stderr] = vaultTestRunSplit('vault:export', ['env' => 'staging', '--public' => true, '--only' => ['VITE_'], '--format' => 'json']);

    expect($code)->not->toBe(0)
        ->and($stdout.$stderr)->toContain('VITE_DSN -> DB_PASSWORD (encrypted) would be public in the bundle')
        ->and($stdout.$stderr)->not->toContain('hunter');
});
