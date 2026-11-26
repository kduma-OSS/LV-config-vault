<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

class RemoveCommand extends VaultCommand
{
    use ReadsVariant;

    #[\Override]
    protected $signature = 'vault:remove {env : Environment name} {key : Variable name} {--variant= : Server variant layer}';

    #[\Override]
    protected $description = 'Remove a value from a config vault layer';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $name = (string) $this->argument('key');
        $path = $this->vault()->layerPath($env, $this->variantOption());

        if (! is_file($path) || ! $this->editor()->remove($path, $name)) {
            $this->components->error(sprintf('%s not found in %s.', $name, basename($path)));

            return self::FAILURE;
        }

        $this->components->info(sprintf('%s removed from %s.', $name, basename($path)));

        return self::SUCCESS;
    }
}
