# Contributing to Config Vault

## Development

Use PHP 8.5 with Sodium, Composer 2, and Node.js 22. Run these commands from the repository root to install and check the PHP core, Laravel integration, and Vite plugin.

```bash
composer install
npm ci
composer test
composer analyse
composer lint
npm test
```

Install and test the Laravel Zero CLI from its package directory.

```bash
cd packages/config-vault-cli
composer install
vendor/bin/pest
vendor/bin/phpstan analyse
```

For CLI dependency refreshes, browser tests, and PHAR builds, see the [CLI development guide](packages/config-vault-cli/README.md#development). The [CI workflow](.github/workflows/tests.yml) lists the full test matrix.

Maintainers can find publishing and backport instructions in the [release guide](docs/maintainers/releases.md).
