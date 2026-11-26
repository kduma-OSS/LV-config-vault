<?php

declare(strict_types=1);

use App\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Support\Env;
use Support\Vault\KeyPair;

const VAULT_TEST_VARS = ['APP_ENV', 'VAULT_FORCE', 'VAULT_TEST_PLAIN', 'VAULT_TEST_SECRET', 'VAULT_DECRYPTION_KEY', 'VAULT_VARIANT'];

beforeEach(function (): void {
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

    $pair = KeyPair::generate();
    file_put_contents($this->base.'/vault/vaulttest.env', 'VAULT_TEST_PLAIN=hello'."\n".'VAULT_TEST_SECRET='.KeyPair::seal('s3cret', $pair->publicKey())."\n");

    foreach (VAULT_TEST_VARS as $name) {
        ($this->setEnv)($name, null);
    }
    ($this->setEnv)('APP_ENV', 'vaulttest');
    ($this->setEnv)('VAULT_DECRYPTION_KEY', $pair->secretKey());

    $this->bootstrap = function (): void {
        (new Application($this->base))->bootstrapWith([LoadEnvironmentVariables::class]);
    };
});

afterEach(function (): void {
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
    copy($this->base.'/vault/vaulttest.env', $this->base.'/vault/testing.env');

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
