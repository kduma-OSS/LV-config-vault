<?php

declare(strict_types=1);

namespace App\Bootstrap;

use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables as IlluminateLoadEnvironmentVariables;
use LaravelZero\Framework\Application;
use LaravelZero\Framework\Contracts\BootstrapperContract;

/**
 * Replaces Laravel Zero's bootstrapper of the same name, which
 *  - only runs Illuminate's loader when a plain {project}/.env exists (so .env.staging / --env=staging would be ignored without it), and
 *  - loads {directory of the phar}/.env on top, mutably (overriding the real environment and the .env of the project).
 * The CLI behaves like artisan: {project}/.env or {project}/.env.{APP_ENV|--env}, immutable (real environment variables win), nothing else.
 */
final class LoadEnvironmentVariables implements BootstrapperContract
{
    public function bootstrap(Application $app): void
    {
        $app->make(IlluminateLoadEnvironmentVariables::class)->bootstrap($app);
    }
}
