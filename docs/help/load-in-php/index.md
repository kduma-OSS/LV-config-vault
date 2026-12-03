# Load a vault in plain PHP

Use the core package to load a vault into your own PHP application's configuration. You need PHP 8.5 or newer, the Sodium extension, Composer, and a vault with a `dev` environment.

## Install the library

```bash
composer config repositories.kduma-oss composer https://oss-registry.duma.dev/composer
composer require kduma/config-vault
```

## Load values into your configuration

Put this example in a PHP file in the application directory, beside `vault/` and `vendor/`. It loads an environment into a phpdotenv repository backed by an array.

```php
<?php

require __DIR__.'/vendor/autoload.php';

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultLoader;

$vault = new Vault(__DIR__.'/vault');
$values = RepositoryBuilder::createWithNoAdapters()
    ->addAdapter(ArrayAdapter::class)
    ->make();

(new VaultLoader($vault, $values, new KeyResolver($vault->directory())))
    ->load('dev', null);

$appName = $values->get('APP_NAME');
```

Set the second argument of `load()` to the variant name to apply that layer. Read the loaded entries through `$values`; this array adapter keeps them separate from PHP's global environment. For settings from outside the vault to take precedence, arrange for those settings to be in your repository before calling `load()`.

## Supply a private key where needed

The resolver reads supported key sources in order, beginning with `VAULT_DECRYPTION_KEY_DEV`, then `VAULT_DECRYPTION_KEY_COMMAND_DEV`, a matching generic `VAULT_DECRYPTION_KEY`, and `vault/dev.decrypt.key`. Store key material outside source control. Pass no resolver to `VaultLoader` if the process should load plain values only.

Read a known plain value from the repository to check the integration. If the application cannot resolve the key, see [Diagnose common problems](../troubleshoot/index.md). The [core PHP API reference](../../../packages/config-vault/README.md#php-api) covers inspection, validation, and programmatic exports.

## Verify a signed vault before loading it

For a [signed vault](../sign-a-vault/index.md), set `VAULT_SIGNATURE_MODE=enforce` and `VAULT_SIGNING_PUBLIC_KEYS` in the process environment. Import `KDuma\ConfigVault\Signing\SignaturePolicy` and use the same frozen vault for the policy and the loader. Replace the load call above with:

```php
$snapshot = $vault->frozen('dev');
$policy = new SignaturePolicy($snapshot, static function (string $name): ?string {
    $value = getenv($name);

    return $value === false ? null : $value;
});

$policy->check('dev', warn: static fn (string $message) => error_log($message));
(new VaultLoader($snapshot, $values, new KeyResolver($vault->directory())))
    ->load('dev', null);
```

In enforce mode, the policy throws if the signature cannot be verified. Using the same snapshot ensures the loader reads the layer contents that the policy checked.
