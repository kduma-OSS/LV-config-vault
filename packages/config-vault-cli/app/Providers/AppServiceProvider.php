<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /** The vault commands are thin renamed subclasses (app/Commands), see config/commands.php. */
    public function register(): void {}
}
