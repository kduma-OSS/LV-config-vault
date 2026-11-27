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

        if ($this->option('reveal')) {
            $this->noteKeyResolution($env);
        }

        // The vault is not loaded for vault:* commands, so a name defined here comes from the real env or .env and wins over the vault.
        $entries = $this->lister()->list($env, $this->variantOption(), (bool) $this->option('reveal'), Env::getRepository());

        $altered = false;

        $this->table(
            ['Key', 'Value', 'Fingerprint', 'Type', 'Layer', 'Overridden by env', 'Comment'],
            array_map(
                function (ListedEntry $entry) use (&$altered): array {
                    $mark = OutputSafe::replaced($entry->value) > 0;
                    $altered = $altered || $mark;

                    return [
                        OutputSafe::message($entry->name),
                        OutputSafe::message($entry->value),
                        OutputSafe::message($entry->fingerprint),
                        ($entry->encrypted ? 'encrypted' : 'plain').($mark ? ' (?)' : ''),
                        OutputSafe::message($entry->layer),
                        $entry->overriddenByEnvironment ? 'yes' : '',
                        OutputSafe::message(TuiCommand::truncate(str_replace("\n", ' ⏎ ', $entry->comment ?? ''), 60)),
                    ];
                },
                $entries,
            ),
        );

        if ($altered) {
            $this->components->warn('Values of rows typed "(?)" contain control characters shown as ?; use export for the exact value.');
        }

        return self::SUCCESS;
    }
}
