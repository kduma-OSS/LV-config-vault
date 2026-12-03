# Choose and install Config Vault

Choose the tool for the work you want to do. All four packages use the same vault files.

| Task | Package |
| --- | --- |
| Create or edit a vault, manage keys, or open the terminal or web editor | `kduma/config-vault-cli` |
| Read vault values from a plain PHP application | `kduma/config-vault` |
| Load vault values at Laravel boot and use Artisan commands | `kduma/laravel-config-vault` |
| Include public vault values in a Vite bundle built alongside Laravel | `@kduma/vite-plugin-config-vault` |

## Install the command-line tool

Choose the native binary when the machine lacks PHP 8.5. Binaries are available for Linux x86_64 and aarch64, macOS x86_64 and arm64, and Windows x86_64. Follow the [public mirror download instructions](../../../packages/config-vault-cli/README.md#standalone-binary-no-php) or choose a `vX.Y.Z-config-vault-cli` release with attached binaries on [GitHub Releases](https://github.com/kduma-OSS/LV-config-vault/releases).

Download the binary for your platform and `SHA256SUMS` from the same release. Verify the checksum before renaming the file to `config-vault` (`config-vault.exe` on Windows). On Linux and macOS, run `chmod +x config-vault`. Put the executable on your `PATH` and run `config-vault --version`.

On a machine with PHP 8.5 or newer and the required PHP extensions, install the PHAR from the public Composer mirror. Run these commands in your application directory.

```bash
composer config repositories.kduma-oss composer https://oss-registry.duma.dev/composer
composer require --dev kduma/config-vault-cli
vendor/bin/config-vault --version
```

For a direct PHAR download, get `config-vault.phar` and `SHA256SUMS` for the same version from the [public mirror](../../../packages/config-vault-cli/README.md#direct-phar-download) when it carries the PHAR, or from GitHub Releases. Verify the checksum and run `php config-vault.phar --version`.

The examples in this manual use `config-vault`. Use `vendor/bin/config-vault` in its place for a project-local Composer installation. Windows users can use the web editor on native Windows or run the terminal UI under WSL.

## Add application support

Use the relevant integration guide to install and configure [plain PHP](../load-in-php/index.md), [Laravel](../load-in-laravel/index.md), or [Vite](../use-with-vite/index.md). Install `age` separately for wrapped environment keys and `age-plugin-yubikey` for hardware-backed identities. See [Give teammates access with age or YubiKey](../manage-access/index.md).

When the CLI reports its version, you can [create a vault](../create-your-first-vault/index.md) or open a project with an existing `vault/` directory.
