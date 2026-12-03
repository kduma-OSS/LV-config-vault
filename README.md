# Config Vault

Store application configuration in Git with separate values for each environment. Plain settings stay readable. Anyone with an environment's public key can add encrypted secrets, and only holders of the matching private key can decrypt them.

Start with the [user manual](docs/help/README.md) or [create your first vault](docs/help/create-your-first-vault/index.md).

## Packages

| Package | Use it to |
| --- | --- |
| [`kduma/config-vault`](packages/config-vault/README.md) | Load and validate a vault in plain PHP. |
| [`kduma/laravel-config-vault`](packages/laravel-config-vault/README.md) | Load vault values at Laravel boot, manage them with Artisan, and verify signatures with `vault:verify`. |
| [`kduma/config-vault-cli`](packages/config-vault-cli/README.md) | Manage values, keys, and access from the command line, browser, or terminal UI. |
| [`@kduma/vite-plugin-config-vault`](packages/vite-plugin-config-vault/README.md) | Include public vault values in a Vite build. |

## Consuming the packages

The public package mirror at `oss-registry.duma.dev` requires no credentials. See the [installation guide](docs/help/install-config-vault/index.md) for platform and runtime requirements.

### Composer

Run these commands from your application directory to configure the mirror and install the Laravel integration.

```bash
composer config repositories.kduma-oss composer https://oss-registry.duma.dev/composer
composer require kduma/laravel-config-vault
```

For the standalone CLI PHAR, use `composer require --dev kduma/config-vault-cli` and run `vendor/bin/config-vault`. To install a Composer beta, use an explicit pre-release constraint.

### npm

Add `@kduma:registry=https://oss-registry.duma.dev/npm/` to your project's `.npmrc` before installing the plugin.

```bash
npm install --save-dev @kduma/vite-plugin-config-vault
```

Use `@kduma/vite-plugin-config-vault@next` to install a beta.

### CLI binaries

Prebuilt binaries run without a PHP installation. See the [CLI download and checksum instructions](packages/config-vault-cli/README.md#standalone-binary-no-php) to choose a build for your platform.

## License

[MIT](LICENSE.md)
