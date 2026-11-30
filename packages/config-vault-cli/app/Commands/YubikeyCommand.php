<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\YubikeyCommand as BaseYubikeyCommand;

/** The `yubikey` command: the vault command without the `vault:` prefix. */
final class YubikeyCommand extends BaseYubikeyCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('yubikey');
    }
}
