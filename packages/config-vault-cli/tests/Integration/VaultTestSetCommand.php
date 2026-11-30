<?php

declare(strict_types=1);

namespace Tests\Integration;

use KDuma\LaravelConfigVault\Commands\SetCommand;

/** `set` with a controllable stdin: null behaves like a terminal (prompt), a stream like a pipe. (App\Commands\SetCommand is final; this is its twin.) */
class VaultTestSetCommand extends SetCommand
{
    /** @var resource|null */
    public static $stream = null;

    public function __construct()
    {
        parent::__construct();

        $this->setName('set');
    }

    #[\Override]
    protected function stdin()
    {
        return self::$stream;
    }
}
