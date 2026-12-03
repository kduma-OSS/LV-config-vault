<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault;

use Illuminate\Support\ServiceProvider;
use KDuma\LaravelConfigVault\Commands\CheckCommand;
use KDuma\LaravelConfigVault\Commands\CommentCommand;
use KDuma\LaravelConfigVault\Commands\DisableCommand;
use KDuma\LaravelConfigVault\Commands\EnableCommand;
use KDuma\LaravelConfigVault\Commands\ExportCommand;
use KDuma\LaravelConfigVault\Commands\ListCommand;
use KDuma\LaravelConfigVault\Commands\RemoveCommand;
use KDuma\LaravelConfigVault\Commands\SetCommand;
use KDuma\LaravelConfigVault\Commands\VerifyCommand;

class ConfigVaultServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        ConfigVault::bind($this->app);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                SetCommand::class,
                CommentCommand::class,
                EnableCommand::class,
                DisableCommand::class,
                RemoveCommand::class,
                ListCommand::class,
                ExportCommand::class,
                CheckCommand::class,
                VerifyCommand::class,
            ]);
        }
    }
}
