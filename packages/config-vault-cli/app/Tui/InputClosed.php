<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * The terminal input is gone (end of file, a failed write, SIGTERM / SIGHUP). Thrown by the Screen pump wherever it is waiting, so
 * every open modal unwinds through its finally blocks; the command catches it once and exits with code 1.
 *
 * @internal
 */
final class InputClosed extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Input closed.');
    }
}
