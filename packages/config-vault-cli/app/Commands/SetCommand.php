<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\SetCommand as BaseSetCommand;

/** The `set` command: the vault command without the `vault:` prefix. */
final class SetCommand extends BaseSetCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('set');
    }
}
