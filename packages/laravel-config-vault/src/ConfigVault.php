<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault;

use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Foundation\Application;
use Illuminate\Support\Env;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;

/**
 * Entry point that wires the vault into the application.
 *
 * The environment hook has to be added before service providers are registered, so it cannot live in the
 * service provider: call {@see self::register()} from the Application subclass constructor or from
 * bootstrap/app.php right after the application is created.
 */
final class ConfigVault
{
    /** Binds the shared Vault and KeyResolver and loads the vault right after the .env file. */
    public static function register(Application $app): void
    {
        self::bind($app);

        $app->afterLoadingEnvironment(static fn () => VaultBootstrapper::boot($app));
    }

    /** Boot and the vault commands share one Vault and one KeyResolver (memoized keys). Keeps existing bindings. */
    public static function bind(ApplicationContract $app): void
    {
        // The only place that decides where the vault lives.
        $app->singletonIf(Vault::class, static fn (ApplicationContract $app): Vault => new Vault($app->basePath('vault')));
        $app->singletonIf(KeyResolver::class, static fn (ApplicationContract $app): KeyResolver => new KeyResolver(
            $app->make(Vault::class)->directory(),
            static function (string $key): ?string {
                $value = Env::get($key);

                return is_string($value) ? $value : null;
            },
        ));
    }
}
