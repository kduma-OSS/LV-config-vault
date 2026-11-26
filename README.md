# Config Vault

Per-environment configuration kept in the repository: plain values stay readable, secrets are sealed with the environment's **public**
key (libsodium sealed box), so anyone on the team can add a secret while only the holder of the private key can read it.

This monorepo holds the packages:

| Package | Ecosystem | Description |
| --- | --- | --- |
| [`kduma/config-vault`](packages/config-vault/README.md) | Composer | Framework-agnostic core: vault format, crypto, key handling, loader, export. No Illuminate dependency. |
| [`kduma/laravel-config-vault`](packages/laravel-config-vault/README.md) | Composer | Laravel integration: boot hook, service provider, `vault:*` Artisan commands. Depends on `illuminate/*` only. |
| [`@kduma/vite-plugin-config-vault`](packages/vite-plugin-config-vault/README.md) | npm | Vite plugin inlining the plain `VITE_*` / `MIX_*` entries of the vault. |

Planned: `config-vault-cli`, a standalone (Laravel Zero) CLI built on the core and `laravel-config-vault`.

The packages are published to a private [Serverless Registry](https://opensource.duma.sh/systems/serverless-registry), not to Packagist or npmjs.com.

## Development

Requirements: PHP 8.5 with `ext-sodium`, Composer 2, Node 22.

```bash
composer install     # path repositories: the packages are symlinked from packages/*
npm ci               # npm workspace with the Vite plugin

vendor/bin/pest --fail-on-warning --fail-on-risky --fail-on-deprecation   # core + Laravel integration
vendor/bin/phpstan analyse
vendor/bin/pint --test       # without --test it fixes the style
npm test                     # node --test of the Vite plugin
```

The root `composer.json` (`kduma/config-vault-monorepo`) is for development only and is never published. It lists the packages as path
repositories with fixed versions (`0.1.0`) so that `kduma/laravel-config-vault` resolves `kduma/config-vault: ^0.1` locally;
raise the `versions` map there when a package leaves the `0.1` line. Each package has its own `autoload-dev`; the root `composer.json` maps the test namespaces.
The Laravel integration tests run on Orchestra Testbench (`packages/laravel-config-vault/tests/TestCase.php`).
CI (`.github/workflows/tests.yml`) runs the same commands on every push and pull request.

## Releasing

Every package is versioned and released separately by pushing a tag with its prefix:

| Tag | Publishes |
| --- | --- |
| `config-vault-v0.1.0` | `kduma/config-vault` 0.1.0 (Composer) |
| `laravel-config-vault-v0.1.0` | `kduma/laravel-config-vault` 0.1.0 (Composer) |
| `vite-plugin-config-vault-v0.1.0` | `@kduma/vite-plugin-config-vault` 0.1.0 (npm) |

```bash
git tag laravel-config-vault-v0.1.0 && git push origin laravel-config-vault-v0.1.0
```

`.github/workflows/release.yml` publishes with [`kduma-OSS/serverless-registry-action/publish@v1`](https://opensource.duma.sh/systems/serverless-registry/github-actions)
(version from the tag, `path`/`workspace` of the package, `tag-prefix`). It uses GitHub Actions OIDC, so no secret is stored:

1. Deploy the registry and set the repository **variable** `REGISTRY_URL` to its `PUBLIC_URL` (e.g. `https://packages.example.com`).
2. In the registry create a credential with the `publish` role and grants on `kduma/*` and `@kduma/*`, and add a `gh` secret scoped to `publish`
   that trusts this repository (`kduma-OSS/LV-config-vault`; restrict it to `ref: refs/tags/*` or to the workflow `.github/workflows/release.yml`).
3. Push the tag. Re-running a workflow is safe (`skip-existing`).

Composer reads the version from the tag; do not put `version` into a package `composer.json`. For npm the action writes the version
into `package.json` before packing. Registry versions are immutable.
A `laravel-config-vault` release that needs a newer core raises its `kduma/config-vault` constraint; release the core first.

## Consuming the packages

Create in the registry a credential with the `read` role (grants on the packages above), then configure the package managers.
Composer package names are `kduma/*`, the npm package is scoped (`@kduma/*`), as the registry serves only scoped npm packages.
`<registry>` is the registry's public URL.

### Composer

```bash
composer config repositories.kduma '{"type": "composer", "url": "https://<registry>/composer"}'
composer config bearer.<registry-host> <read-token>      # stored in auth.json, do not commit it
composer require kduma/laravel-config-vault
```

or by hand:

```json
{
    "repositories": [
        { "type": "composer", "url": "https://<registry>/composer" }
    ]
}
```

```json
{ "bearer": { "<registry-host>": "<read-token>" } }
```

The token may also be put in the URL (`https://<token>@<registry-host>/composer`; Composer turns it into `http-basic`).
In CI use `kduma-OSS/serverless-registry-action/auth@v1` with `ecosystem: composer` (OIDC or a token) before `composer install`,
or `eval "$(sreg auth composer)"` with the [`sreg` CLI](https://opensource.duma.sh/systems/serverless-registry/sreg-cli);
`sreg auth composer --write auth.json` stores a token locally.

### npm

```ini
# .npmrc
@kduma:registry=https://<registry>/npm/
//<registry-host>/npm/:_authToken=<read-token>
```

```bash
npm install --save-dev @kduma/vite-plugin-config-vault
```

Do not commit the token line; `sreg auth npm --write .npmrc` (or `--login`) writes it, and the `auth@v1` action does the same in CI.
npm does not support credentials in the URL.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
