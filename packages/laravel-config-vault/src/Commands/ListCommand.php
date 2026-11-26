<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

use Support\Vault\VaultEntry;

class ListCommand extends VaultCommand
{
    use ReadsVariant;

    #[\Override]
    protected $signature = 'vault:list {env : Environment name} {--variant= : Server variant layer} {--reveal : Decrypt encrypted values (needs the private key)}';

    #[\Override]
    protected $description = 'List the effective config vault entries and the layer each comes from';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $entries = $this->vault()->entries($env, $this->variantOption());
        $values = $this->option('reveal') ? $this->decryptAll($env, $entries) : [];

        $this->table(
            ['Key', 'Value', 'Type', 'Layer'],
            array_map(
                fn (VaultEntry $entry): array => [
                    $entry->name,
                    $this->option('reveal') ? $values[$entry->name] : ($entry->encrypted ? '******' : $entry->rawValue),
                    $entry->encrypted ? 'encrypted' : 'plain',
                    $entry->layer,
                ],
                array_values($entries),
            ),
        );

        return self::SUCCESS;
    }
}
