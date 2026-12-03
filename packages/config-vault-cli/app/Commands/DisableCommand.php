<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\DisableCommand as BaseDisableCommand;

final class DisableCommand extends BaseDisableCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('disable');
    }
}
