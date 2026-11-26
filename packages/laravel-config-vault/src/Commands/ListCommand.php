<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use Illuminate\Support\Env;
use KDuma\ConfigVault\ListedEntry;

class ListCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:list {env : Environment name} {--variant= : Server variant layer} {--reveal : Decrypt encrypted values (needs the private key)}';

    #[\Override]
    protected $description = 'List the effective config vault entries and the layer each comes from';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();

        // The vault is not loaded for vault:* commands, so a name defined here comes from the real env or .env and wins over the vault.
        $entries = $this->lister()->list($env, $this->variantOption(), (bool) $this->option('reveal'), Env::getRepository());

        $this->table(
            ['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env'],
            array_map(
                static fn (ListedEntry $entry): array => [
                    OutputSafe::message($entry->name),
                    OutputSafe::message($entry->value),
                    OutputSafe::message($entry->fingerprint),
                    $entry->encrypted ? 'encrypted' : 'plain',
                    OutputSafe::message($entry->layer),
                    $entry->overriddenByEnvironment ? 'yes' : '',
                ],
                $entries,
            ),
        );

        return self::SUCCESS;
    }
}
