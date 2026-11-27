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
- The plugin runs `php artisan vault:export <env> [--variant=] --public --only=VITE_ --only=MIX_ --format=json` and inlines the result as `import.meta.env.*`.
  Names already defined in `.env*` files or the process environment take their value from there, so real env and `.env` win like at runtime.
  `${VAR}` references in the values are resolved like at runtime too: against the real environment and `.env` first, then the vault.
- The plugin never changes Vite's `envPrefix`, so it does not expose any other `.env`/process variable. Every name exported from the vault is inlined
  through `define`; if the same name exists in `.env*` or the process env, that value is inlined instead of the vault one (e.g. `MIX_FOO` from `.env` wins).
- "Wins" is judged against the env Vite itself loads: its `envDir` (default: the Vite root; none, only the process env, for `envDir: false`),
  even when `cwd` points elsewhere. `APP_ENV` and `VAULT_VARIANT` are still read from the Laravel root (`cwd`).
- `--public` means the export never decrypts anything: an encrypted entry matching `prefixes`, or a plain one that references an encrypted entry
  through `${VAR}`, fails the build with PHP's output. References resolved from the real environment/`.env` produce warnings (names only, never values),
  e.g. `[config-vault] MIX_LABEL references CI_TOKEN from the environment; its value will be public`; the plugin forwards them to `console.warn`.
- **Every vault name matching `prefixes` becomes public**, in the bundle. Choose prefixes narrowly: `'PUSHER_'` would also cover `PUSHER_APP_SECRET`.
- Names listed in the `VAULT_LOADED` environment variable (comma-separated, set by a PHP process that booted the vault and spawned the build)
  hold values inherited from the vault, not real env. The plugin deletes them from `process.env` as soon as it is created (when `configVault()` is called,
  so code after it in `vite.config` and other plugins' factories already see a clean env) and again at the start of its `config()` hook (before Vite loads its env),
  so they are not exposed even if the export does not return them. This happens always: also with `prefixes: []` and without a `vault/` directory.
  An exported name is then only overridden by a real `.env*` file in Vite's `envDir`.
- The dev server never serves the vault directory. The `config()` hook always (also with `prefixes: []` and without a `vault/` directory) returns
  `server.fs.deny` containing `<Laravel root>/vault/**` (absolute path, so unrelated folders named `vault`, e.g. in dependencies, stay served), otherwise
  with the Vite root at the Laravel root `GET /vault/production.decrypt.key?raw` would return the private key. A deny list replaces Vite's default one,
  so the plugin repeats the defaults (`.env`, `.env.*`, `*.{crt,pem}`, `**/.git/**`); your own `server.fs.deny` entries are kept (Vite appends the plugin's list to yours).
- The build needs PHP and the environment name (`APP_ENV`, from the process env or `.env`; `VAULT_VARIANT` for a variant). A non-zero exit of PHP fails the build with its output.
- Without a `vault/` directory (e.g. CI) it does nothing and does not run PHP. With a vault but no `APP_ENV` it warns and does nothing.

## Options

| Option | Default | |
| --- | --- | --- |
| `env` | `APP_ENV` | vault environment |
| `variant` | `VAULT_VARIANT` | vault variant |
| `prefixes` | `['VITE_', 'MIX_']` | exported name prefixes; must be an array of non-empty strings (otherwise the plugin throws). An empty array disables the plugin: it never runs PHP |
| `php` | `$PHP_BINARY` or `php` | PHP executable |
| `artisan` | `artisan` | path of the artisan script |
| `cwd` | the Vite root | directory with `vault/` and `artisan` (the denied `vault/` directory is `<cwd>/vault`) |

## Testing

```bash
npm ci        # in the monorepo root
npm test
```

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
