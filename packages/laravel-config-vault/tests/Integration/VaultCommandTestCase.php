<?php

declare(strict_types=1);

use Illuminate\Support\Env;
use Support\Vault\KeyPair;

function vaultTestDir(): string
{
    return config('vault.path');
}

function vaultTestSetup(): void
{
    $dir = sys_get_temp_dir().'/vault-cmd-'.bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    config(['vault.path' => $dir]);

    foreach (['VAULT_DECRYPTION_KEY', 'VAULT_DECRYPTION_KEY_COMMAND'] as $name) {
        Env::getRepository()->clear($name);
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    }
}

function vaultTestTeardown(): void
{
    $dir = config('vault.path');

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
