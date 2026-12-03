# Load a vault in Laravel

Use the Laravel package to load `vault/` from your application root before providers register and to manage values with Artisan. You need Laravel 12 or 13, PHP 8.5 or newer with Sodium, Composer, and an existing vault. Use the Config Vault CLI to create and rotate its keys.

## Install and register the boot hook

```bash
composer config repositories.kduma-oss composer https://oss-registry.duma.dev/composer
composer require kduma/laravel-config-vault
```

In `bootstrap/app.php`, import `KDuma\LaravelConfigVault\ConfigVault`. Assign the application returned by your existing builder to `$app`, keep its routing and middleware configuration, and add the registration immediately before returning it.

```php
ConfigVault::register($app);

return $app;
```

Artisan commands are discovered automatically. The registration above makes Laravel's application boot load vault values. If your app uses a custom `Application` subclass, see the [constructor registration example](../../../packages/laravel-config-vault/README.md#registering-the-boot-hook).

## Select an environment and inspect it

Set `APP_ENV=dev` in your deployment environment or `.env`. Set `VAULT_VARIANT=worker` if this instance uses `vault/dev.worker.env`. Artisan also accepts `--env` for application boot and `--variant` on supported vault commands.

```bash
php artisan vault:set dev APP_NAME 'Example dev' --plain
php artisan vault:list dev
php artisan vault:check
```

Read vault-backed settings via `env()` in your application's configuration files and access them through `config()` in application code. The list shows vault values, which can still be overridden during application boot.

## Check which value wins

The process environment wins over `.env`. Both win over the vault. An empty `.env` assignment such as `APP_NAME=` still overrides the vault. Within the vault, the variant wins over the environment, which wins over the shared default layer.

With a configuration cache, Laravel reads the cached values. Rebuild the cache after deploying vault updates. The vault is skipped for `APP_ENV=testing` by default. Use `VAULT_FORCE=1` when a test bootstrap intentionally needs it. The `test` and `dusk*` commands themselves skip vault loading.

## Supply the runtime key

For `dev`, supply `VAULT_DECRYPTION_KEY_DEV` via the deployment secret store, or configure `VAULT_DECRYPTION_KEY_COMMAND_DEV` to fetch and print it. A matching generic `VAULT_DECRYPTION_KEY` or the gitignored `vault/dev.decrypt.key` can also supply the key. Laravel uses these runtime sources. The standalone CLI can also open an age envelope directly.

Verify runtime key access with `php artisan vault:check dev --decrypt` before caching configuration. See the [Artisan command reference](../../../packages/laravel-config-vault/README.md#commands) for flags and equivalents.

## Verify signed vaults

Set `VAULT_SIGNATURE_MODE=enforce` and `VAULT_SIGNING_PUBLIC_KEYS` in the server's real environment. Laravel verifies the environment manifest before loading the vault, including when `config:cache` builds the cache. Requests served from that cache use the values already verified when it was built. Run `php artisan vault:verify dev` for a signature check independent of the configured mode, and follow the [deployment preflight](../deploy-a-vault/index.md#preflight-the-deploy) before rebuilding the cache.
