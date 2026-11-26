<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use Illuminate\Support\Env;
use KDuma\LaravelConfigVault\KeyPair;
use KDuma\LaravelConfigVault\VaultEntry;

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
        $entries = $this->vault()->entries($env, $this->variantOption());
        $values = $this->option('reveal') ? $this->vault()->decrypt($env, $entries, $this->resolver()) : [];

        // The vault is not loaded for vault:* commands, so a name defined here comes from the real env or .env and wins over the vault.
        $this->table(
            ['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env'],
            array_map(
                fn (VaultEntry $entry): array => [
                    $entry->name,
                    $this->option('reveal') ? $values[$entry->name] : ($entry->encrypted ? '******' : $entry->rawValue),
                    $entry->encrypted ? (string) KeyPair::ciphertextFingerprint($entry->rawValue) : KeyPair::fingerprint($entry->rawValue),
                    $entry->encrypted ? 'encrypted' : 'plain',
                    $entry->layer,
                    Env::getRepository()->has($entry->name) ? 'yes' : '',
                ],
                array_values($entries),
            ),
        );

        return self::SUCCESS;
    }
}
