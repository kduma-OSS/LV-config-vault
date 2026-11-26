<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\ExportCommand as BaseExportCommand;

/** The `export` command: the vault command without the `vault:` prefix. */
final class ExportCommand extends BaseExportCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('export');
    }
}
