<?php

declare(strict_types=1);

use App\Application;
use App\Kernel;
use App\Keys\AgeEnvelope;
use App\Keys\AgeIdentities;
use App\Keys\UserConfig;
use App\Support\VaultLocation;
use Illuminate\Console\Application as Artisan;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\LaravelConfigVault\ConfigVault;
use Symfony\Component\Console\Input\InputOption;

$cwd = getcwd();

if ($cwd === false) {
    fwrite(STDERR, "config-vault: cannot determine the working directory (was it deleted?)\n");
    exit(1);
}

$location = VaultLocation::fromArgv($_SERVER['argv'] ?? [], $cwd);

$app = Application::configure(basePath: dirname(__DIR__))->create();

// Unknown commands must fail instead of being proxied to the default command (see App\Kernel).
$app->singleton(Illuminate\Contracts\Console\Kernel::class, Kernel::class);

// The vault and its project are where the user is, never where the (phar) application lives.
// All of this happens before the kernel bootstraps, so the .env of the project is the one that gets loaded.
$app->instance(Vault::class, new Vault($location->vaultDirectory));

// Laravel Zero would bind these under the phar base path, and ExportCommand would guard nothing.
$app->instance('path.public', $location->projectDirectory.'/public');
$app->instance('path.storage', $location->projectDirectory.'/storage');

// Same as artisan: {project}/.env (immutable, so real environment variables win).
$app->useEnvironmentPath($location->projectDirectory);

// Binds the KeyResolver (env reader: Illuminate\Support\Env). The Vault above is kept, the binding uses singletonIf.
ConfigVault::bind($app);

// The only place that turns the age envelope on (the plugin and the application boot never do): a command may wait for a
// PIN or a touch. Lazy on purpose: the Vault binding can be swapped (tests) and the environment file path is only right
// after the LoadEnvironmentVariables bootstrapper, so nothing is read before the resolver is first made.
$app->extend(KeyResolver::class, static function (KeyResolver $resolver, $app): KeyResolver {
    $resolver->useEnvelope(new AgeEnvelope($app->make(Vault::class)->directory(), new AgeIdentities(UserConfig::ignoringDotenv($app->environmentFilePath())), AgeEnvelope::TIMEOUT));

    return $resolver;
});

// --vault-dir is read from argv above; this only lets Symfony accept it.
Artisan::starting(static function ($artisan): void {
    $artisan->getDefinition()->addOption(new InputOption('vault-dir', null, InputOption::VALUE_REQUIRED, 'Vault directory (default: ./vault)'));
});

return $app;
