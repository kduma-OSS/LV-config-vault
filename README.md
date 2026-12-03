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

## Releasing

Run [**Prepare release**](.github/workflows/prepare-release.yml) on `main` in GitHub Actions (or on a maintenance branch, see below). Choose a package or `all`, select the version bump, and enter the release notes in `reason`. Use `dry_run` to review the versions and dependency changes before publishing.

Use Git and jq to preview a release locally.

```bash
bin/release --package all --bump minor --reason "Release notes" --dry-run
```

A live run tests the project, commits version changes when needed, pushes package tags, and dispatches the [publish workflow](.github/workflows/release.yml). Tags use `vX.Y.Z-<package>` for stable releases and `vX.Y.Z-beta.N-<package>` for betas. See [`bin/release`](bin/release) for version and dependency rules.

### Maintenance releases

To patch an older line (for example 0.7 while `main` is on 0.8), cut a branch named `X.Y.x` from that line's latest release tag, then backport fixes to it through pull requests. Pull requests into the branch run the tests. Direct pushes to it do not.

```bash
git branch 0.7.x v0.7.1-laravel-config-vault && git push origin 0.7.x
```

Run **Prepare release** on the `X.Y.x` branch with bump `patch`. It runs only on `main` and on branches ending in `.x`. `bin/release` counts only tags reachable from the branch, so the release becomes `X.Y.(Z+1)` and the commit goes to the branch (`RELEASE_BRANCH`). The `config-vault-cli` bundle follows any released dependency. A branch cut before this support existed needs the release-tooling commit cherry-picked first.

```bash
RELEASE_BRANCH=0.7.x bin/release --package laravel-config-vault --bump patch --reason "..." --dry-run
```

A stable release below a higher stable release of the same package does not become the GitHub "Latest" release. When you release several lines, release the oldest first.

Publishing uses GitHub Actions OIDC. Set `REGISTRY_URL` to the registry's public URL and configure a credential with the `publish` role to trust `release.yml` on `refs/tags/*`. If binary publishing stops partway through, use **Re-run failed jobs** within the registry's append window to reuse the original binaries and checksums.

## License

[MIT](LICENSE.md)
