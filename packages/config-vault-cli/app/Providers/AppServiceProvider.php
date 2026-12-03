<?php

declare(strict_types=1);

namespace App\Providers;

use App\Keys\AgeEnvelope;
use App\Keys\AgeIdentities;
use App\Keys\SigningKeyResolver;
use App\Keys\UserConfig;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use KDuma\ConfigVault\Vault;

class AppServiceProvider extends ServiceProvider
{
    /** Most commands are thin renamed subclasses of the plugin commands; keys, access, sign and yubikey (and edit, tui) are CLI-only implementations (app/Commands), see config/commands.php. */
    public function register(): void
    {
        // Like the KeyResolver of bootstrap/app.php: the environment (and the project's .env) is read through Illuminate\Support\Env, the
        // age envelope is the CLI's only. Lazy, so a swapped Vault binding (tests) and the environment file path are the right ones.
        $this->app->singleton(SigningKeyResolver::class, static fn ($app): SigningKeyResolver => new SigningKeyResolver(
            $app->make(Vault::class)->directory(),
            new AgeEnvelope($app->make(Vault::class)->directory(), new AgeIdentities(UserConfig::ignoringDotenv($app->environmentFilePath())), AgeEnvelope::TIMEOUT),
            static function (string $key): ?string {
                $value = Env::get($key);

                return is_string($value) ? $value : null;
            },
        ));
    }
}
