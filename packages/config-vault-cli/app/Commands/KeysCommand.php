<?php

declare(strict_types=1);

namespace App\Commands;

use KDuma\LaravelConfigVault\Commands\KeysCommand as BaseKeysCommand;

/** The `keys` command: the vault command without the `vault:` prefix. */
final class KeysCommand extends BaseKeysCommand
{
    public function __construct()
    {
        parent::__construct();

        $this->setName('keys');
    }
}
