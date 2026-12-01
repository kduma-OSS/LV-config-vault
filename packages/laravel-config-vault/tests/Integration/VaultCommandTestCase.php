<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Env;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Signing\ManifestSigner;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Vault;
use KDuma\LaravelConfigVault\Tests\Integration\VaultTestSetCommand;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

require_once __DIR__.'/VaultTestSetCommand.php';

function vaultTestDir(): string
{
    return app(Vault::class)->directory();
}

/** @param  string  $content  what the fake stdin of vault:set yields; null means a terminal */
function vaultTestStdin(?string $content): void
{
    $stream = null;

    if ($content !== null) {
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $content);
        rewind($stream);
    }

    VaultTestSetCommand::$stream = $stream;
}

/**
 * Sets one key/signature variable everywhere an environment value can live; no argument clears them all.
 * Raw: nothing is coerced, "true" stays "true".
 */
function vaultTestSetEnv(?string $name, ?string $value = null): void
{
    $names = $name === null ? ['VAULT_DECRYPTION_KEY', 'VAULT_DECRYPTION_KEY_COMMAND', 'VAULT_DECRYPTION_KEY_STAGING', 'VAULT_DECRYPTION_KEY_COMMAND_STAGING', 'VAULT_SIGNATURE_MODE', 'VAULT_SIGNING_PUBLIC_KEYS', 'VAULT_SIGNING_KEY', 'VAULT_SIGNING_KEY_COMMAND'] : [$name];

    foreach ($names as $name) {
        Env::getRepository()->clear($name);
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);

        if ($value !== null) {
            Env::getRepository()->set($name, $value);
        }
    }
}

/** Signs vault/{env}.sig with a fresh key (or the given one); returns the key. */
function vaultTestSign(string $env, ?SigningKey $key = null): SigningKey
{
    $key ??= SigningKey::generate();
    (new ManifestSigner(app(Vault::class)))->sign($env, $key);

    return $key;
}

function vaultTestSetup(): void
{
    $dir = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/vault-cmd-'.bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    app()->instance(Vault::class, new Vault($dir));
    app(Vault::class)->ensureGitignore();
    app()->forgetInstance(KeyResolver::class);
    app(Kernel::class)->registerCommand(new VaultTestSetCommand);
    vaultTestStdin(null);

    // never read the developer's real ~/.config/config-vault
    $config = $dir.'-config';
    mkdir($config, 0777, true);
    $GLOBALS['vault_test_isolation'] = ['config' => $config, 'path' => getenv('PATH'), 'xdg' => [$_ENV['XDG_CONFIG_HOME'] ?? null, $_SERVER['XDG_CONFIG_HOME'] ?? null, getenv('XDG_CONFIG_HOME')]];
    $_ENV['XDG_CONFIG_HOME'] = $_SERVER['XDG_CONFIG_HOME'] = $config;
    putenv('XDG_CONFIG_HOME='.$config);

    vaultTestSetEnv(null);
}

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

function vaultTestRemoveTree(string $path): void
{
    if (! is_dir($path)) {
        return;
    }

    foreach (glob($path.'/{,.}*', GLOB_BRACE) ?: [] as $entry) {
        if (basename($entry) === '.' || basename($entry) === '..') {
            continue;
        }

        is_dir($entry) && ! is_link($entry) ? vaultTestRemoveTree($entry) : unlink($entry);
    }

    rmdir($path);
}

function vaultTestTeardown(): void
{
    vaultTestSetEnv(null);
    $dir = vaultTestDir();
    $isolation = $GLOBALS['vault_test_isolation'] ?? null;

    if (is_array($isolation)) {
        vaultTestRemoveTree($isolation['config']);
        putenv('PATH='.$isolation['path']);
        [$env, $server, $process] = $isolation['xdg'];
        unset($_ENV['XDG_CONFIG_HOME'], $_SERVER['XDG_CONFIG_HOME']);
        $env !== null && ($_ENV['XDG_CONFIG_HOME'] = $env);
        $server !== null && ($_SERVER['XDG_CONFIG_HOME'] = $server);
        $process === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME='.$process);
        unset($GLOBALS['vault_test_isolation']);
        vaultTestRemoveTree($dir.'-bin');
    }

    if (is_string($dir) && str_contains($dir, 'vault-cmd-')) {
        foreach (glob($dir.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($dir);
    }
}

/** Creates a key pair for the env in the temp vault, returns it. */
function vaultTestKeys(string $env, bool $withSecretFile = true): KeyPair
{
    $pair = KeyPair::generate();
    file_put_contents(vaultTestDir().'/'.$env.'.public.key', $pair->publicKey()."\n");

    if ($withSecretFile) {
        file_put_contents(vaultTestDir().'/'.$env.'.decrypt.key', $pair->secretKey()."\n");
    }

    return $pair;
}
