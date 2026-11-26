# @kduma/vite-plugin-config-vault

Vite plugin for [`kduma/laravel-config-vault`](../laravel-config-vault/README.md). Vite reads `VITE_*` (and Mix `MIX_*`) at build time from
`.env*` files and the process environment, never from the PHP vault. This plugin asks the vault for the matching entries and inlines them as `import.meta.env.*`.

## Installation

```bash
npm install --save-dev @kduma/vite-plugin-config-vault
```

The package is published to a private [Serverless Registry](https://opensource.duma.sh/systems/serverless-registry), not to npmjs.com.
Point the `@kduma` scope at it first, see the [repository README](../../README.md#consuming-the-packages).
Requires Node 20+, Vite 5 or newer (peer dependency) and a Laravel application with `kduma/laravel-config-vault` (the plugin runs `php artisan`).

## Usage

```js
// vite.config.js
import { defineConfig } from 'vite';
import configVault from '@kduma/vite-plugin-config-vault';

export default defineConfig({
    plugins: [configVault(), /* ... */],
});
```

- Such values end up in the public bundle, so they must be **plain** entries (`php artisan vault:set production VITE_APP_TITLE "..." --plain`).
- The plugin runs `php artisan vault:export <env> [--variant=] --only=VITE_ --only=MIX_ --format=json` and inlines the result as `import.meta.env.*`.
  Names already defined in `.env*` files or the process environment are skipped, so real env and `.env` win like at runtime.
  `${VAR}` references in the values are resolved like at runtime too: against the real environment and `.env` first, then the vault.
- Vite exposes only `envPrefix`-prefixed variables (default `VITE_`) of `.env*` and the process env. So that e.g. `MIX_FOO` from `.env`, which wins over the vault,
  is not lost, the plugin sets `envPrefix` to your existing `envPrefix` (string or array, default `VITE_`) plus the `prefixes` option.
- The build needs PHP and the environment name (`APP_ENV`, from the process env or `.env`; `VAULT_VARIANT` for a variant). A non-zero exit of PHP fails the build with its output.
- Without a `vault/` directory (e.g. CI) it does nothing and does not run PHP. With a vault but no `APP_ENV` it warns and does nothing.

## Options

| Option | Default | |
| --- | --- | --- |
| `env` | `APP_ENV` | vault environment |
| `variant` | `VAULT_VARIANT` | vault variant |
| `prefixes` | `['VITE_', 'MIX_']` | exported name prefixes |
| `php` | `$PHP_BINARY` or `php` | PHP executable |
| `artisan` | `artisan` | path of the artisan script |
| `cwd` | the Vite root | directory with `vault/` and `artisan` |

## Testing

```bash
npm ci        # in the monorepo root
npm test
```

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
