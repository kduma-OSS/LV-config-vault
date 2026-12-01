<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\EnableCommand as BaseEnableCommand;

final class EnableCommand extends BaseEnableCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('enable');
    }
}
