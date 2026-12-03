<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use Illuminate\Support\Env;
use KDuma\ConfigVault\VaultException;

class CheckCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:check {env? : Check only this environment (with --decrypt defaults to APP_ENV)}
        {--decrypt : Also resolve the key and decrypt every effective and disabled entry (preflight before config:cache)}
        {--variant= : Variant for --decrypt (default: VAULT_VARIANT)}
        {--allow-ref=* : Name a public (VITE_*/MIX_*) entry may reference without being exported; keep in sync with the build (repeatable)}';

    #[\Override]
    protected $description = 'Check the config vault files for consistency (without --decrypt needs no private key, safe for CI)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->argument('env');
        $env = is_string($env) && $env !== '' ? $env : null;

        if ($this->option('decrypt') && $env === null) {
            // Deploy scripts (Forge) don't export .env, so default to the app's own APP_ENV.
            $appEnv = Env::get('APP_ENV');
            $env = is_string($appEnv) && $appEnv !== '' ? $appEnv : null;

            if ($env === null) {
                throw new VaultException('Vault: --decrypt needs the environment: set APP_ENV or pass the environment explicitly.');
            }
        }

        $problems = $this->vault()->check($env, array_values(array_filter((array) $this->option('allow-ref'), static fn (mixed $name): bool => is_string($name) && $name !== '')));

        foreach ($problems as $problem) {
            $this->components->error(OutputSafe::message($problem));
        }

        if ($problems !== []) {
            return self::FAILURE;
        }

        if ($env !== null && $this->option('decrypt')) {
            $vault = $this->vault()->frozen($env); // verified and decrypted from the same bytes
            $this->verifySignature($env, $vault);
            $variant = $this->variantOption() ?? $this->envVariant();
            $vault->assertLoadable($env, $variant);
            $this->noteKeyResolution($env);
            $count = count($vault->decrypt($env, $vault->entries($env, $variant), $this->resolver()));

            foreach ($vault->layerPaths($env, $variant) as $path) {
                $count += count($vault->decrypt($env, $vault->readDisabledLayer($path), $this->resolver()));
            }

            $this->components->info(sprintf('Decrypted %d entries of "%s"%s.', $count, $env, $variant !== null ? sprintf(' (variant "%s")', $variant) : ''));

            return self::SUCCESS;
        }

        $this->components->info('The vault is consistent.');

        return self::SUCCESS;
    }

    private function envVariant(): ?string
    {
        $variant = Env::get('VAULT_VARIANT');

        return is_string($variant) && $variant !== '' ? $variant : null;
    }
}
