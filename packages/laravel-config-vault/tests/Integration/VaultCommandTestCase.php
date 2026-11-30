<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Env;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\LaravelConfigVault\Tests\Integration\VaultTestSetCommand;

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

    foreach (['VAULT_DECRYPTION_KEY', 'VAULT_DECRYPTION_KEY_COMMAND', 'VAULT_DECRYPTION_KEY_STAGING', 'VAULT_DECRYPTION_KEY_COMMAND_STAGING'] as $name) {
        Env::getRepository()->clear($name);
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    }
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

/**
 * Puts a fake `age` first on PATH (it logs every call to {dir}-bin/calls and prints the private key of $pair),
 * writes {env}.decrypt.key.age and an identities.txt into the isolated user config directory.
 */
function vaultTestEnvelope(string $env, KeyPair $pair, bool $identities = true): void
{
    $bin = vaultTestDir().'-bin';
    mkdir($bin, 0777, true);
    file_put_contents($bin.'/secret', $pair->secretKey()."\n");
    file_put_contents($bin.'/age', "#!/bin/sh\necho \"\$@\" >> {$bin}/calls\ncat {$bin}/secret\n");
    chmod($bin.'/age', 0755);
    putenv('PATH='.$bin.':'.getenv('PATH'));
    file_put_contents(vaultTestDir().'/'.$env.'.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");

    if ($identities) {
        $config = $GLOBALS['vault_test_isolation']['config'].'/config-vault';
        mkdir($config, 0700, true);
        file_put_contents($config.'/identities.txt', "# name: test\nAGE-SECRET-KEY-1TEST\n");
    }
}

/** How many times the fake age of vaultTestEnvelope() ran. */
function vaultTestAgeCalls(): int
{
    $log = vaultTestDir().'-bin/calls';

    return is_file($log) ? count(file($log)) : 0;
}
