<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Support\Env;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\LaravelConfigVault\ConfigVault;
use Symfony\Component\Process\Process;

const VAULT_TEST_VARS = [
    'APP_ENV', 'VAULT_FORCE', 'VAULT_TEST_PLAIN', 'VAULT_TEST_SECRET', 'VAULT_VARIANT', 'VAULT_SKIP_ENCRYPTED',
    'VAULT_DECRYPTION_KEY', 'VAULT_DECRYPTION_KEY_VAULTTEST', 'VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST',
];

beforeEach(function (): void {
    $this->argv = $_SERVER['argv'] ?? null;
    $_SERVER['argv'] = ['artisan', 'about'];
    $this->base = sys_get_temp_dir().'/vault-app-'.bin2hex(random_bytes(4));
    mkdir($this->base.'/vault', 0777, true);
    mkdir($this->base.'/bootstrap/cache', 0777, true);

    $this->saved = [];
    foreach (VAULT_TEST_VARS as $name) {
        $this->saved[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
    }

    $this->setEnv = function (string $name, ?string $value): void {
        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);

            return;
        }
        $_ENV[$name] = $_SERVER[$name] = $value;
        putenv($name.'='.$value);
    };

    $this->pair = $pair = KeyPair::generate();
    file_put_contents($this->base.'/vault/vaulttest.env', 'VAULT_TEST_PLAIN=hello'."\n".'VAULT_TEST_SECRET='.KeyPair::seal('vaulttest', 'VAULT_TEST_SECRET', 's3cret', $pair->publicKey())."\n");

    foreach (VAULT_TEST_VARS as $name) {
        ($this->setEnv)($name, null);
    }
    ($this->setEnv)('APP_ENV', 'vaulttest');
    ($this->setEnv)('VAULT_DECRYPTION_KEY', $pair->secretKey());

    $this->bootstrap = function (): Application {
        $app = new Application($this->base);
        ConfigVault::register($app);
        $app->bootstrapWith([LoadEnvironmentVariables::class]);

        return $app;
    };

    // a key command that counts its runs
    $this->counter = $this->base.'/runs';
    $this->countingCommand = sprintf('echo x >> %s; printf %%s %s', escapeshellarg($this->counter), escapeshellarg($pair->secretKey()));
    $this->runs = fn (): int => is_file($this->counter) ? count(file($this->counter)) : 0;
});

afterEach(function (): void {
    if ($this->argv === null) {
        unset($_SERVER['argv']);
    } else {
        $_SERVER['argv'] = $this->argv;
    }

    foreach (VAULT_TEST_VARS as $name) {
        Env::getRepository()->clear($name);
        [$env, $server, $getenv] = $this->saved[$name];
        ($this->setEnv)($name, null);
        if ($env !== null) {
            $_ENV[$name] = $env;
        }
        if ($server !== null) {
            $_SERVER[$name] = $server;
        }
        if ($getenv !== false) {
            putenv($name.'='.$getenv);
        }
    }

    exec('rm -rf '.escapeshellarg($this->base));
});

it('never runs age at boot, even with an envelope and identities in place', function (): void {
    $bin = $this->base.'/bin';
    mkdir($bin);
    file_put_contents($bin.'/age', "#!/bin/sh\necho ran >> {$this->base}/age-ran\ncat {$this->base}/secret\n");
    chmod($bin.'/age', 0755);
    file_put_contents($this->base.'/secret', $this->pair->secretKey()."\n");
    file_put_contents($this->base.'/vault/vaulttest.public.key', $this->pair->publicKey()."\n");
    file_put_contents($this->base.'/vault/vaulttest.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    mkdir($this->base.'/config/config-vault', 0777, true);
    file_put_contents($this->base.'/config/config-vault/identities.txt', "AGE-SECRET-KEY-1TEST\n");

    $process = vaultBootstrapInSubprocess($this->base, [
        'APP_ENV' => 'vaulttest',
        'XDG_CONFIG_HOME' => $this->base.'/config',
        'PATH' => $bin.':'.getenv('PATH'),
    ]);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('no decryption key')
        ->and(is_file($this->base.'/age-ran'))->toBeFalse();
});

it('loads vault values through the application hook', function (): void {
    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello')
        ->and(Env::get('VAULT_TEST_SECRET'))->toBe('s3cret');
});

it('skips the vault when configuration is cached', function (): void {
    file_put_contents($this->base.'/bootstrap/cache/config.php', '<?php return [];');

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBeNull();
});

it('skips the vault in the testing environment unless forced', function (): void {
    ($this->setEnv)('APP_ENV', 'testing');
    file_put_contents($this->base.'/vault/testing.env', 'VAULT_TEST_PLAIN=hello'."\n".'VAULT_TEST_SECRET='.KeyPair::seal('testing', 'VAULT_TEST_SECRET', 's3cret', $this->pair->publicKey())."\n");

    ($this->bootstrap)();
    expect(Env::get('VAULT_TEST_PLAIN'))->toBeNull();

    ($this->setEnv)('VAULT_FORCE', '1');
    ($this->bootstrap)();
    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello');
});

it('does nothing without a vault directory', function (): void {
    exec('rm -rf '.escapeshellarg($this->base.'/vault'));

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBeNull();
});

it('treats a vault directory holding only .gitignore as no vault', function (): void {
    exec('rm -rf '.escapeshellarg($this->base.'/vault'));
    mkdir($this->base.'/vault');
    file_put_contents($this->base.'/vault/.gitignore', "*.decrypt.key\n");
    ($this->setEnv)('APP_ENV', null);

    ($this->bootstrap)(); // would die on the missing APP_ENV if the vault counted as existing

    expect(Env::get('VAULT_TEST_PLAIN'))->toBeNull();
});

it('uses --env when APP_ENV is not set', function (): void {
    ($this->setEnv)('APP_ENV', null);
    $_SERVER['argv'] = ['artisan', '--env=vaulttest', 'about'];

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello')
        ->and(Env::get('VAULT_TEST_SECRET'))->toBe('s3cret');
});

it('lets --env win over APP_ENV', function (): void {
    ($this->setEnv)('APP_ENV', 'other');
    $_SERVER['argv'] = ['artisan', 'about', '--env=vaulttest'];

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello');
});

it('leaves the vault alone for vault:* commands and never resolves a key', function (array $argv): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    ($this->setEnv)('VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST', $this->countingCommand);
    $_SERVER['argv'] = $argv;

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBeNull()
        ->and(Env::get('VAULT_TEST_SECRET'))->toBeNull()
        ->and(($this->runs)())->toBe(0);
})->with([
    'plain order' => [['artisan', 'vault:list', 'vaulttest']],
    '--env before the command' => [['artisan', '--env=vaulttest', 'vault:export', 'vaulttest']],
    '--env separate, before the command' => [['artisan', '--env', 'vaulttest', 'vault:list', 'vaulttest']],
    '--env after the command' => [['artisan', 'vault:set', 'vaulttest', 'X', '--env=vaulttest']],
]);

it('loads .env for vault:* commands when the config is cached, but not the vault', function (): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    file_put_contents($this->base.'/bootstrap/cache/config.php', '<?php return [];');
    file_put_contents($this->base.'/.env', "VAULT_DECRYPTION_KEY=from-dotenv\n");
    $_SERVER['argv'] = ['artisan', 'vault:list', 'vaulttest'];

    ($this->bootstrap)();

    expect(Env::get('VAULT_DECRYPTION_KEY'))->toBe('from-dotenv')
        ->and(Env::get('VAULT_TEST_PLAIN'))->toBeNull();
});

it('reads --env given as a separate token', function (array $argv): void {
    ($this->setEnv)('APP_ENV', null);
    $_SERVER['argv'] = $argv;

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello');
})->with([
    'before the command' => [['artisan', '--env', 'vaulttest', 'list']],
    'after the command' => [['artisan', 'list', '--env', 'vaulttest']],
    'next to unknown options' => [['artisan', '--no-ansi', '--env', 'vaulttest', 'about', '--foo=bar']],
]);

it('takes the command after a separate --env value', function (): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    ($this->setEnv)('APP_ENV', null);
    ($this->setEnv)('VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST', $this->countingCommand);
    $_SERVER['argv'] = ['artisan', '--env', 'vaulttest', 'list'];

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello')
        ->and(Env::get('VAULT_TEST_SECRET'))->toBeNull()
        ->and(($this->runs)())->toBe(0);
});

dataset('soft commands', [
    'package:discover' => [['artisan', 'package:discover', '--ansi']],
    'config:clear' => [['artisan', 'config:clear']],
    'optimize:clear' => [['artisan', 'optimize:clear']],
    'vendor:publish' => [['artisan', 'vendor:publish', '--tag=x']],
    'list' => [['artisan', 'list']],
    'help' => [['artisan', 'help', 'about']],
    'bare artisan' => [['artisan']],
    '--help' => [['artisan', 'migrate', '--help']],
    '-h' => [['artisan', 'about', '-h']],
]);

it('loads plain entries only, without a key from a source that never prompts, for commands that never fail on a key', function (array $argv): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    ($this->setEnv)('VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST', $this->countingCommand);
    $_SERVER['argv'] = $argv;

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello')
        ->and(Env::get('VAULT_TEST_SECRET'))->toBeNull()
        ->and(($this->runs)())->toBe(0);
})->with('soft commands');

it('decrypts for soft commands with VAULT_DECRYPTION_KEY', function (array $argv): void {
    $_SERVER['argv'] = $argv;

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello')->and(Env::get('VAULT_TEST_SECRET'))->toBe('s3cret');
})->with('soft commands');

it('decrypts for soft commands with VAULT_DECRYPTION_KEY_{ENV} or vault/{env}.decrypt.key', function (string $source): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    $_SERVER['argv'] = ['artisan', 'package:discover'];

    if ($source === 'env') {
        ($this->setEnv)('VAULT_DECRYPTION_KEY_VAULTTEST', $this->pair->secretKey());
    } else {
        file_put_contents($this->base.'/vault/vaulttest.decrypt.key', $this->pair->secretKey()."\n");
    }

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello')->and(Env::get('VAULT_TEST_SECRET'))->toBe('s3cret');
})->with(['env' => ['env'], 'file' => ['file']]);

it('never runs a key command for soft commands, even next to a generic key', function (): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST', $this->countingCommand);
    $_SERVER['argv'] = ['artisan', 'package:discover'];

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello')
        ->and(Env::get('VAULT_TEST_SECRET'))->toBeNull()
        ->and(($this->runs)())->toBe(0);
});

it('does not decrypt for soft commands with VAULT_SKIP_ENCRYPTED, key or not', function (): void {
    ($this->setEnv)('VAULT_SKIP_ENCRYPTED', '1');
    $_SERVER['argv'] = ['artisan', 'package:discover'];

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello')->and(Env::get('VAULT_TEST_SECRET'))->toBeNull();
});

it('still resolves the key for other commands, abbreviations and about included', function (array $argv): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    ($this->setEnv)('VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST', $this->countingCommand);
    $_SERVER['argv'] = $argv;

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_SECRET'))->toBe('s3cret')->and(($this->runs)())->toBe(1);
})->with([
    'migrate' => [['artisan', 'migrate']],
    'about' => [['artisan', 'about']],
    'abbreviation' => [['artisan', 'config:c']],
]);

it('resolves the key once per process and shares the resolver through the container', function (): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    ($this->setEnv)('VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST', $this->countingCommand);

    $app = ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_SECRET'))->toBe('s3cret')
        ->and(($this->runs)())->toBe(1);

    $app->make(KeyResolver::class)->resolve('vaulttest');
    $app->make(KeyResolver::class)->resolve('vaulttest');

    expect(($this->runs)())->toBe(1);
});

it('prefers the per-environment key over a generic key of another environment', function (): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', KeyPair::generate()->secretKey());
    ($this->setEnv)('VAULT_DECRYPTION_KEY_VAULTTEST', $this->pair->secretKey());

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_SECRET'))->toBe('s3cret');
});

it('loads only plain entries with VAULT_SKIP_ENCRYPTED', function (): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    ($this->setEnv)('VAULT_SKIP_ENCRYPTED', '1');

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBe('hello')
        ->and(Env::get('VAULT_TEST_SECRET'))->toBeNull();
});

/** Composer autoloader of the project running the tests (the subprocess apps need it, they live in a temp directory). */
function vaultTestAutoloader(): string
{
    return dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
}

/** Neutralises a host's auto_prepend_file/auto_append_file (Herd injects a dump loader) that breaks bare subprocesses. */
function vaultTestPhpOptions(): array
{
    return ['-d', 'auto_prepend_file=', '-d', 'auto_append_file='];
}

/** Runs the application bootstrap in a separate PHP process, as the vault dies with exit() on errors. */
function vaultBootstrapInSubprocess(string $base, array $env, array $args = ['about']): Process
{
    $script = $base.'/boot.php';
    file_put_contents($script, '<?php require '.var_export(vaultTestAutoloader(), true).';'
        .' $base = $argv[1]; $_SERVER["argv"] = ["artisan", ...array_slice($argv, 2)];'
        .' $app = new Illuminate\Foundation\Application($base); KDuma\LaravelConfigVault\ConfigVault::register($app);'
        .' $app->bootstrapWith([Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class]);'
        .' echo "booted";'
        .' foreach (array_filter(explode(",", (string) getenv("PROBE_NAMES"))) as $n) { echo ";$n=".(Illuminate\Support\Env::get($n) ?? "-"); }');

    $process = new Process([PHP_BINARY, ...vaultTestPhpOptions(), $script, $base, ...$args], null, $env + [
        'VAULT_DECRYPTION_KEY' => false,
        'VAULT_DECRYPTION_KEY_VAULTTEST' => false,
        'VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST' => false,
        'VAULT_SKIP_ENCRYPTED' => false,
        'VAULT_FORCE' => false,
        'VAULT_VARIANT' => false,
        'APP_ENV' => false,
        'PROBE_NAMES' => false,
    ]);
    $process->run();

    return $process;
}

it('prints the error and exits with 1 when the vault cannot be loaded', function (): void {
    $process = vaultBootstrapInSubprocess($this->base, ['APP_ENV' => 'vaulttest']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->not->toContain('booted')
        ->and($process->getErrorOutput())->toContain('The config vault cannot be loaded!')
        ->and($process->getErrorOutput())->toContain('VAULT_DECRYPTION_KEY_VAULTTEST')
        ->and($process->getErrorOutput())->not->toContain('s3cret');
});

it('boots in a subprocess when the key is available', function (): void {
    $process = vaultBootstrapInSubprocess($this->base, ['APP_ENV' => 'vaulttest', 'VAULT_DECRYPTION_KEY_VAULTTEST' => $this->pair->secretKey()]);

    expect($process->getExitCode())->toBe(0)->and($process->getOutput())->toBe('booted');
});

it('runs the key command once for config:cache and then boots from the cache without a key', function (): void {
    $base = $this->base;
    mkdir($base.'/config');
    file_put_contents($base.'/config/app.php', '<?php return ["providers" => Illuminate\\Support\\ServiceProvider::defaultProviders()->toArray()];');
    file_put_contents($base.'/config/vaulttest.php', '<?php return ["secret" => env("VAULT_TEST_SECRET"), "plain" => env("VAULT_TEST_PLAIN")];');
    file_put_contents($base.'/bootstrap/app.php', '<?php require '.var_export(vaultTestAutoloader(), true).';'
        .' $app = new Illuminate\\Foundation\\Application(dirname(__DIR__)); KDuma\\LaravelConfigVault\\ConfigVault::register($app);'
        .' $app->singleton(Illuminate\\Contracts\\Console\\Kernel::class, Illuminate\\Foundation\\Console\\Kernel::class);'
        .' $app->singleton(Illuminate\\Contracts\\Debug\\ExceptionHandler::class, Illuminate\\Foundation\\Exceptions\\Handler::class);'
        .' return $app;');
    file_put_contents($base.'/artisan', '<?php $app = require __DIR__."/bootstrap/app.php";'
        .' exit($app->handleCommand(new Symfony\\Component\\Console\\Input\\ArgvInput));');

    $run = function (array $command, array $env) use ($base): Process {
        $process = new Process([PHP_BINARY, ...vaultTestPhpOptions(), $base.'/artisan', ...$command], $base, $env + [
            'APP_ENV' => 'vaulttest',
            'VAULT_DECRYPTION_KEY' => false,
            'VAULT_DECRYPTION_KEY_VAULTTEST' => false,
            'VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST' => false,
            'VAULT_SKIP_ENCRYPTED' => false,
            'VAULT_FORCE' => false,
            'VAULT_VARIANT' => false,
        ]);
        $process->run();

        return $process;
    };

    $cache = $run(['config:cache'], ['VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST' => $this->countingCommand]);

    expect($cache->getExitCode())->toBe(0, $cache->getOutput().$cache->getErrorOutput())
        ->and(($this->runs)())->toBe(1)
        ->and(file_get_contents($base.'/bootstrap/cache/config.php'))->toContain('s3cret');

    $cached = $run(['config:show', 'vaulttest'], []);

    expect($cached->getExitCode())->toBe(0, $cached->getOutput().$cached->getErrorOutput())
        ->and($cached->getOutput())->toContain('s3cret')
        ->and(($this->runs)())->toBe(1);
});

it('works when registered in bootstrap/app.php after Application::configure()->create()', function (): void {
    $base = $this->base;
    mkdir($base.'/config');
    file_put_contents($base.'/config/app.php', '<?php return ["providers" => Illuminate\\Support\\ServiceProvider::defaultProviders()->toArray()];');
    file_put_contents($base.'/config/vaulttest.php', '<?php return ["secret" => env("VAULT_TEST_SECRET"), "plain" => env("VAULT_TEST_PLAIN")];');
    file_put_contents($base.'/bootstrap/app.php', '<?php require '.var_export(vaultTestAutoloader(), true).';'
        .' $app = Illuminate\\Foundation\\Application::configure(basePath: dirname(__DIR__))->create();'
        .' KDuma\\LaravelConfigVault\\ConfigVault::register($app);'
        .' return $app;');
    file_put_contents($base.'/artisan', '<?php $app = require __DIR__."/bootstrap/app.php";'
        .' exit($app->handleCommand(new Symfony\\Component\\Console\\Input\\ArgvInput));');

    $process = new Process([PHP_BINARY, ...vaultTestPhpOptions(), $base.'/artisan', 'config:show', 'vaulttest'], $base, [
        'APP_ENV' => 'vaulttest',
        'VAULT_DECRYPTION_KEY' => $this->pair->secretKey(),
        'VAULT_DECRYPTION_KEY_VAULTTEST' => false,
        'VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST' => false,
        'VAULT_SKIP_ENCRYPTED' => false,
        'VAULT_FORCE' => false,
        'VAULT_VARIANT' => false,
    ]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain('s3cret')->toContain('hello');
});

it('fails loudly without an environment, with an unknown one or with a missing variant', function (array $env, array $args, string $message): void {
    $process = vaultBootstrapInSubprocess($this->base, $env, $args);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->not->toContain('booted')
        ->and($process->getErrorOutput())->toContain($message);
})->with([
    'no APP_ENV' => [[], ['about'], 'APP_ENV is not set'],
    'unknown env' => [['APP_ENV' => 'nosuch'], ['about'], 'unknown environment "nosuch"'],
    'unknown --env' => [[], ['about', '--env=nosuch'], 'unknown environment "nosuch"'],
    'missing variant' => [['APP_ENV' => 'vaulttest', 'VAULT_VARIANT' => 'web', 'VAULT_DECRYPTION_KEY' => 'x'], ['about'], 'vaulttest.web.env does not exist'],
    'skip encrypted with config:cache' => [['APP_ENV' => 'vaulttest', 'VAULT_SKIP_ENCRYPTED' => '1'], ['config:cache'], 'refusing to cache config without secrets'],
    'skip encrypted with optimize' => [['APP_ENV' => 'vaulttest', 'VAULT_SKIP_ENCRYPTED' => '1'], ['optimize'], 'refusing to cache config without secrets'],
]);

it('keeps soft commands working without an environment, with an unknown one or with a missing variant', function (array $env, array $args): void {
    $process = vaultBootstrapInSubprocess($this->base, $env, $args);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())->and($process->getOutput())->toBe('booted');
})->with([
    'package:discover without APP_ENV' => [[], ['package:discover']],
    'list unknown env' => [['APP_ENV' => 'nosuch'], ['list']],
    'vault:check without APP_ENV' => [[], ['vault:check']],
    'config:clear missing variant' => [['APP_ENV' => 'vaulttest', 'VAULT_VARIANT' => 'web'], ['config:clear']],
    '--help' => [[], ['migrate', '--help']],
]);

it('warns and loads plain values on soft commands when the key does not match, while other commands fail', function (): void {
    file_put_contents($this->base.'/vault/vaulttest.public.key', $this->pair->publicKey()."\n");
    $env = ['APP_ENV' => 'vaulttest', 'VAULT_DECRYPTION_KEY_VAULTTEST' => KeyPair::generate()->secretKey(), 'PROBE_NAMES' => 'VAULT_TEST_PLAIN,VAULT_TEST_SECRET'];

    $soft = vaultBootstrapInSubprocess($this->base, $env, ['package:discover']);

    expect($soft->getExitCode())->toBe(0, $soft->getErrorOutput())
        ->and($soft->getOutput())->toBe('booted;VAULT_TEST_PLAIN=hello;VAULT_TEST_SECRET=-')
        ->and($soft->getErrorOutput())->toContain('[config-vault]')->toContain('Encrypted values are not loaded.')
        ->and($soft->getErrorOutput())->not->toContain('s3cret');

    $normal = vaultBootstrapInSubprocess($this->base, $env, ['about']);

    expect($normal->getExitCode())->toBe(1)->and($normal->getErrorOutput())->toContain('The config vault cannot be loaded!');
});

it('warns and loads plain values on soft commands when decryption fails during the load, while other commands fail', function (): void {
    // the key matches the public key, but the value was sealed for another pair: only the load notices
    $other = KeyPair::generate();
    file_put_contents($this->base.'/vault/vaulttest.public.key', $other->publicKey()."\n");
    $env = ['APP_ENV' => 'vaulttest', 'VAULT_DECRYPTION_KEY' => $other->secretKey(), 'PROBE_NAMES' => 'VAULT_TEST_PLAIN,VAULT_TEST_SECRET'];

    $soft = vaultBootstrapInSubprocess($this->base, $env, ['package:discover']);

    expect($soft->getExitCode())->toBe(0, $soft->getErrorOutput())
        ->and($soft->getOutput())->toBe('booted;VAULT_TEST_PLAIN=hello;VAULT_TEST_SECRET=-')
        ->and($soft->getErrorOutput())->toContain('[config-vault]')->toContain('Encrypted values are not loaded.')
        ->and($soft->getErrorOutput())->not->toContain('s3cret');

    $normal = vaultBootstrapInSubprocess($this->base, $env, ['about']);

    expect($normal->getExitCode())->toBe(1)->and($normal->getErrorOutput())->toContain('The config vault cannot be loaded!');
});

it('never loads the vault for artisan test and dusk', function (array $argv): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    ($this->setEnv)('VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST', $this->countingCommand);
    $_SERVER['argv'] = $argv;

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_PLAIN'))->toBeNull()
        ->and(Env::get('VAULT_TEST_SECRET'))->toBeNull()
        ->and(($this->runs)())->toBe(0);
})->with([
    'test' => [['artisan', 'test']],
    'test with options' => [['artisan', 'test', '--env=vaulttest', '--parallel']],
    'dusk' => [['artisan', 'dusk']],
    'dusk:chrome-driver' => [['artisan', 'dusk:chrome-driver']],
]);

it('matches -h and --help only as whole tokens before a -- separator', function (array $argv): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    ($this->setEnv)('VAULT_DECRYPTION_KEY_COMMAND_VAULTTEST', $this->countingCommand);
    $_SERVER['argv'] = $argv;

    ($this->bootstrap)();

    expect(Env::get('VAULT_TEST_SECRET'))->toBe('s3cret')->and(($this->runs)())->toBe(1);
})->with([
    '-hx' => [['artisan', 'about', '-hx']],
    '--helpful' => [['artisan', 'about', '--helpful']],
    'after --' => [['artisan', 'about', '--', '-h']],
]);

it('loads .env.{env} for vault:* commands with cached config when it exists, else .env', function (): void {
    ($this->setEnv)('VAULT_DECRYPTION_KEY', null);
    file_put_contents($this->base.'/bootstrap/cache/config.php', '<?php return [];');
    file_put_contents($this->base.'/.env', "VAULT_DECRYPTION_KEY=from-dotenv\n");
    file_put_contents($this->base.'/.env.vaulttest', "VAULT_DECRYPTION_KEY=from-specific\n");
    $_SERVER['argv'] = ['artisan', 'vault:list', 'vaulttest'];

    ($this->bootstrap)();
    expect(Env::get('VAULT_DECRYPTION_KEY'))->toBe('from-specific');

    // --env wins over APP_ENV; a file that does not exist falls back to .env
    Env::getRepository()->clear('VAULT_DECRYPTION_KEY');
    ($this->setEnv)('APP_ENV', 'other');
    $_SERVER['argv'] = ['artisan', 'vault:list', 'vaulttest', '--env=vaulttest'];
    ($this->bootstrap)();
    expect(Env::get('VAULT_DECRYPTION_KEY'))->toBe('from-specific');

    Env::getRepository()->clear('VAULT_DECRYPTION_KEY');
    $_SERVER['argv'] = ['artisan', 'vault:list', 'vaulttest'];
    ($this->bootstrap)();
    expect(Env::get('VAULT_DECRYPTION_KEY'))->toBe('from-dotenv');
});
