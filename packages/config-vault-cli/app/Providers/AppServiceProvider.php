<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /** Most commands are thin renamed subclasses of the plugin commands; keys, access and yubikey (and edit, tui) are CLI-only implementations (app/Commands), see config/commands.php. */
    public function register(): void {}
}
