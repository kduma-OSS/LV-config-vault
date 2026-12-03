# Config Vault user manual

Config Vault keeps configuration beside your code. Teammates can use an environment's public key to add encrypted values. Operators with the private key can read those values and load them into an application.

## Getting started

- [Choose and install Config Vault](install-config-vault/index.md) for your terminal, PHP application, Laravel application, or Vite build.
- [Create your first vault](create-your-first-vault/index.md) and add your first plain and encrypted values.

## Vault fundamentals

- [Understand layers and inherited values](understand-layers/index.md), including overrides, references, blank values, and disabled definitions.

## Day-to-day workflows

- [Manage variables from the command line](manage-variables/index.md) to update values, document them, and disable or remove definitions.
- [Edit a vault in the browser](edit-in-the-browser/index.md) to work in the matrix, organize sections, review changes, and download CSV.
- [Edit a vault in the terminal UI](edit-in-the-terminal/index.md) to navigate, queue, undo, and save changes from a terminal.

## Keys and access

- [Give teammates access with age or YubiKey](manage-access/index.md) and keep a recovery identity.
- [Sign a vault](sign-a-vault/index.md) to verify environment manifests in CI and production.
- [Rotate keys and recover access](rotate-keys/index.md) when a device is lost, a key is compromised, or an envelope needs repair.

## PHP, Laravel and Vite

- [Load a vault in plain PHP](load-in-php/index.md) using the framework-agnostic library.
- [Load a vault in Laravel](load-in-laravel/index.md) and maintain it with Artisan.
- [Use public vault values in Vite](use-with-vite/index.md) and check exactly which values can reach the frontend.

## Deployment and troubleshooting

- [Validate, export, and deploy a vault](deploy-a-vault/index.md) using checks suited to CI and production.
- [Diagnose common problems](troubleshoot/index.md) with configuration, keys, editors, and frontend builds.
