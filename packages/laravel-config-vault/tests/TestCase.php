<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Tests;

use KDuma\LaravelConfigVault\ConfigVaultServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /** @return list<class-string> */
    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [ConfigVaultServiceProvider::class];
    }
}
