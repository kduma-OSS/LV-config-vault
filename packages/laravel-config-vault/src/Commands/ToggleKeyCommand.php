<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

abstract class ToggleKeyCommand extends VaultCommand
{
    abstract protected function enabling(): bool;

    #[\Override]
    protected function perform(): int
    {
        $env = (string) $this->argument('env');
        $key = (string) $this->argument('key');
        $variant = $this->variantOption();
        $everywhere = (bool) $this->option('everywhere');
        $writer = $this->writer();
        $enabling = $this->enabling();
        // parking or restoring a definition changes what is loaded: default.env reaches every environment
        $affected = $env === 'default' ? $this->vault()->environments() : [$env];
        $before = $this->signatureHints($affected);
        $paths = $enabling
            ? $writer->enable($env, $key, $variant, $everywhere)
            : $writer->disable($env, $key, $variant, $everywhere);

        foreach ($paths as $path) {
            $this->components->info(sprintf('%s %s in %s.', $key, $enabling ? 'enabled' : 'disabled', basename($path)));
        }

        if ($paths !== []) {
            $this->noteStaleSignatures($affected, $before);
        }

        return self::SUCCESS;
    }
}
