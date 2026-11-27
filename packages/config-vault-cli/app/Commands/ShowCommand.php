<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\ListCommand as BaseListCommand;

/** The `show` command: the vault command without the `vault:` prefix. */
final class ShowCommand extends BaseListCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('show');
    }
}
