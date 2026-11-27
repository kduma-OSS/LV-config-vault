<?php

declare(strict_types=1);

namespace App;

use LaravelZero\Framework\Application as BaseApplication;

/**
 * The CLI runs in the project of the user, whose environment may carry APP_CONFIG_CACHE, APP_SERVICES_CACHE, ... of a
 * Laravel application. Those files describe another application (its providers do not exist in the phar), so they are never read.
 */
final class Application extends BaseApplication
{
    #[\Override]
    protected function normalizeCachePath($key, $default)
    {
        return $this->bootstrapPath($default);
    }
}
