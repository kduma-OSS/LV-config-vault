<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\VaultException;

class CommentCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:comment {env : Environment name} {key : Variable name} {comment? : The text (public, never put secrets in it); omitted or empty removes it} {--variant= : Server variant layer} {--layer= : Set the layer note of this layer only (default, an environment or env.variant) instead of the shared description}';

    #[\Override]
    protected $description = 'Set, change or remove the shared description of a variable in every layer that defines it, or with --layer the note of one layer (values are not touched, no private key needed)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $name = (string) $this->argument('key');
        $text = $this->argument('comment');
        $text = is_string($text) ? $text : null;
        $layer = $this->option('layer');

        if (is_string($layer) && $layer !== '') {
            if ($this->variantOption() !== null) {
                throw new VaultException('Vault: use either --layer or --variant, not both.');
            }

            $path = $this->writer()->note($layer, $name, $text);
            $this->components->info(sprintf('Note on %s %s in %s.', $name, CommentText::prepare($text) === null ? 'removed' : 'set', basename($path)));

            return self::SUCCESS;
        }

        $variant = $this->variantOption();

        if (! array_any($this->vault()->layerPaths($env, $variant), fn (string $path): bool => $this->defines($path, $name))) {
            throw VaultException::invalidFile($env, sprintf('%s is not defined', $name));
        }

        $this->writer()->describe($name, $text);
        $this->components->info(sprintf('Description of %s %s in every layer that defines it.', $name, CommentText::description($text) === null ? 'removed' : 'set'));

        return self::SUCCESS;
    }

    private function defines(string $path, string $name): bool
    {
        $document = LayerDocument::read($path);

        return array_any($document->groups(), static fn ($group): bool => array_any($group->blocks, static fn ($block): bool => $block->key === $name));
    }
}
