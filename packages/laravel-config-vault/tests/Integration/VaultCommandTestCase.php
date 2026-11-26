<?php

declare(strict_types=1);

use App\Console\Commands\Vault\SetCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Env;
use Support\Vault\KeyPair;
use Support\Vault\KeyResolver;
use Support\Vault\Vault;

/** vault:set with a controllable stdin: null behaves like a terminal (prompt), a stream like a pipe. */
class VaultTestSetCommand extends SetCommand
{
    /** @var resource|null */
    public static $stream = null;

    #[Override]
    protected function stdin()
    {
        return self::$stream;
    }
}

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
    $dir = sys_get_temp_dir().'/vault-cmd-'.bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    app()->instance(Vault::class, new Vault($dir));
    app()->forgetInstance(KeyResolver::class);
    app(Kernel::class)->registerCommand(new VaultTestSetCommand);
    vaultTestStdin(null);

    foreach (['VAULT_DECRYPTION_KEY', 'VAULT_DECRYPTION_KEY_COMMAND', 'VAULT_DECRYPTION_KEY_STAGING', 'VAULT_DECRYPTION_KEY_COMMAND_STAGING'] as $name) {
        Env::getRepository()->clear($name);
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    }
}

function vaultTestTeardown(): void
{
    $dir = vaultTestDir();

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
