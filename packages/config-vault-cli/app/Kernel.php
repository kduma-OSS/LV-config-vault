<?php

declare(strict_types=1);

namespace App;

use App\Bootstrap\LoadEnvironmentVariables;
use LaravelZero\Framework\Bootstrap\LoadEnvironmentVariables as ZeroLoadEnvironmentVariables;
use LaravelZero\Framework\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    /** Laravel Zero's environment bootstrapper is replaced, see App\Bootstrap\LoadEnvironmentVariables. */
    #[\Override]
    protected function bootstrappers()
    {
        return array_map(
            static fn (string $bootstrapper): string => $bootstrapper === ZeroLoadEnvironmentVariables::class ? LoadEnvironmentVariables::class : $bootstrapper,
            parent::bootstrappers(),
        );
    }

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
