<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\TuiCommand as BaseTuiCommand;

/** The `tui` command: the vault command without the `vault:` prefix. */
final class TuiCommand extends BaseTuiCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('tui');
    }
}
