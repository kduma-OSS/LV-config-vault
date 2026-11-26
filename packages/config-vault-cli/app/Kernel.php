<?php

declare(strict_types=1);

namespace App;

use LaravelZero\Framework\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    /**
     * Laravel Zero proxies an unknown first argument to the default command ("Too many arguments" for a typo).
     * Here the arguments are never proxied: an unknown command gets Symfony's "Command ... is not defined" with suggestions.
     * The parent only bootstraps and proxies; running without arguments still shows the default command (list).
     */
    #[\Override]
    protected function ensureDefaultCommand($input): void
    {
        $this->bootstrap();
    }
}
