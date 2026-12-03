<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\VerifyCommand as BaseVerifyCommand;

/** The `verify` command: the vault command without the `vault:` prefix. */
final class VerifyCommand extends BaseVerifyCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('verify');
    }
}
