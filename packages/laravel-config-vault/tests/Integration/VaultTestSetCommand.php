<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Tests\Integration;

use KDuma\LaravelConfigVault\Commands\SetCommand;

/** vault:set with a controllable stdin: null behaves like a terminal (prompt), a stream like a pipe. */
class VaultTestSetCommand extends SetCommand
{
    /** @var resource|null */
    public static $stream = null;

    #[\Override]
    protected function stdin()
    {
        return self::$stream;
    }
}
