<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault;

use Illuminate\Support\ServiceProvider;
use KDuma\LaravelConfigVault\Commands\AccessCommand;
use KDuma\LaravelConfigVault\Commands\CheckCommand;
use KDuma\LaravelConfigVault\Commands\CommentCommand;
use KDuma\LaravelConfigVault\Commands\EditCommand;
use KDuma\LaravelConfigVault\Commands\ExportCommand;
use KDuma\LaravelConfigVault\Commands\KeysCommand;
use KDuma\LaravelConfigVault\Commands\ListCommand;
use KDuma\LaravelConfigVault\Commands\RemoveCommand;
use KDuma\LaravelConfigVault\Commands\SetCommand;
use KDuma\LaravelConfigVault\Commands\TuiCommand;
use KDuma\LaravelConfigVault\Commands\YubikeyCommand;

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
                KeysCommand::class,
                AccessCommand::class,
                SetCommand::class,
                CommentCommand::class,
                RemoveCommand::class,
                ListCommand::class,
                ExportCommand::class,
                CheckCommand::class,
                EditCommand::class,
                TuiCommand::class,
                YubikeyCommand::class,
            ]);
        }
    }
}
