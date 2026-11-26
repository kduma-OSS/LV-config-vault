<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

class CheckCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:check {env? : Check only this environment}';

    #[\Override]
    protected $description = 'Check the config vault files for consistency (needs no private key, safe for CI)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->argument('env');
        $problems = $this->vault()->check(is_string($env) && $env !== '' ? $env : null);

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }

        if ($problems !== []) {
            return self::FAILURE;
        }

        $this->components->info('The vault is consistent.');

        return self::SUCCESS;
    }
}
