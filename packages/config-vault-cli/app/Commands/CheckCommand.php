<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\CheckCommand as BaseCheckCommand;

/** The `check` command: the vault command without the `vault:` prefix. */
final class CheckCommand extends BaseCheckCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('check');
    }
}
