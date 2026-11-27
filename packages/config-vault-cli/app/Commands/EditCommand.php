<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\EditCommand as BaseEditCommand;

/** The `edit` command: the vault command without the `vault:` prefix. */
final class EditCommand extends BaseEditCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('edit');
    }
}
