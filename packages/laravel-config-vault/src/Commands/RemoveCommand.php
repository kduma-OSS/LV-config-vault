<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\RemoveKey;

class RemoveCommand extends VaultCommand
{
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

        $before = $this->signatureHints([$env]);

        if (! is_file($path) || ! $this->removed($path, $name)) {
            $this->components->error(sprintf('%s not found in %s.', $name, basename($path)));

            return self::FAILURE;
        }

        $this->components->info(sprintf('%s removed from %s.', $name, basename($path)));
        $this->noteStaleSignatures([$env], $before);

        return self::SUCCESS;
    }

    /** Removes the entry with the comment lines above it; a file that is not editable structurally keeps the legacy line removal. */
    private function removed(string $path, string $name): bool
    {
        $document = LayerDocument::read($path);

        if (! $document->editable()) {
            return $this->editor()->remove($path, $name);
        }

        if ($document->entry($name) === null) {
            return false;
        }

        $this->editor()->apply($path, [new RemoveKey($name, true)]);

        return true;
    }
}
