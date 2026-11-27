<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

/** Thrown by a prompt when the user presses Ctrl+C: the terminal UI steps back instead of ending the process. */
final class TuiCancelled extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Cancelled.');
    }
}
