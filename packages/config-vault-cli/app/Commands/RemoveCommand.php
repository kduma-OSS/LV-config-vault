<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\RemoveCommand as BaseRemoveCommand;

/** The `remove` command: the vault command without the `vault:` prefix. */
final class RemoveCommand extends BaseRemoveCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('remove');
    }
}
