# @kduma/vite-plugin-config-vault

Vite plugin for [`kduma/laravel-config-vault`](../laravel-config-vault/README.md). Vite reads `VITE_*` (and Mix `MIX_*`) at build time from
`.env*` files and the process environment, never from the PHP vault. This plugin asks the vault for the matching entries and inlines them as `import.meta.env.*`.

## Installation

```bash
npm install --save-dev @kduma/vite-plugin-config-vault
```

The package is published to a [Serverless Registry](https://opensource.duma.sh/systems/serverless-registry), not to npmjs.com; the public mirror needs no token.
Point the `@kduma` scope at it first (`@kduma:registry=https://oss-registry.duma.dev/npm/` in `.npmrc`), see the [repository README](../../README.md#consuming-the-packages).
Requires Node 20+, Vite 5 or newer (peer dependency) and a Laravel application with `kduma/laravel-config-vault` (the plugin runs `php artisan`).

## Where the public names are declared

`vault/config.json` in the Laravel application is the source of truth for what may be public (the PHP side reads it for `vault:export --public` and `vault:check`, and so do the CLI's editor and TUI, `config-vault edit` / `config-vault tui`):

```json
{
    "public": {
        "prefixes": ["VITE_", "PUSHER_"],
        "references": ["APP_NAME", "CI_TOKEN"]
    }
}
```

- `public.prefixes` are the name prefixes that go into the bundle (default `VITE_` and `MIX_` when the file or the key is missing). When present, the list replaces the defaults.
- `public.references` are the names a public entry may reference via `${VAR}` without exporting them.
- The plugin's `prefixes` and `allowedReferences` options only narrow / extend this, see [Options](#options).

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
- The plugin runs `php artisan vault:export <env> [--variant=] --public --strict --format=json` (no `--only` by default: the vault's `public.prefixes` decide; an explicit `prefixes` option adds `--only=` per prefix) and inlines the result as `import.meta.env.*`.
  Names already defined in `.env*` files or the process environment take their value from there, so real env and `.env` win like at runtime.
  `${VAR}` references in the values are resolved like at runtime too: against the real environment and `.env` first, then the vault.
- The plugin never changes Vite's `envPrefix`, so it does not expose any other `.env`/process variable. Every name exported from the vault is inlined
  through `define`; if the same name exists in `.env*` or the process env, that value is inlined instead of the vault one (e.g. `MIX_FOO` from `.env` wins).
- "Wins" is judged against the env Vite itself loads: its `envDir` (default: the Vite root; none, only the process env, for `envDir: false`),
  even when `cwd` points elsewhere. `APP_ENV` and `VAULT_VARIANT` are still read from the Laravel root (`cwd`).
- `--public` means the export never decrypts anything: an encrypted entry matching the public prefixes, or a plain one that references an encrypted entry
  through `${VAR}`, fails the build with PHP's output.
- The export is **strict** about `${VAR}` references: a public entry may reference only names that are exported themselves or listed in
  `allowedReferences` (see below). A reference to anything else fails the build.
- **Override warning.** A name whose value comes from the environment (PHP's, or Vite's own env and `.env*`, which win over the vault) is public in the bundle.
  The plugin prints one `console.warn` per such name (sorted, names only, never values), e.g.
  `[config-vault] MIX_LABEL is set by the environment and overrides the vault; that value will be public`.
  Names covered by Vite's `envPrefix` (`VITE_` by default, or your `envPrefix`) are not warned about: Vite exposes those itself anyway, and a warning
  for every `VITE_*` in `.env` on every dev start would only train people to ignore it. Other stderr lines of PHP are forwarded to `console.warn`.
- **Vite's own `.env` expansion.** `.env` files are expanded by Vite itself (dotenv-expand), outside the vault export, so `VITE_X=${SECRET}` in `.env`
  is public through Vite; the plugin cannot block that. For `MIX_*` or custom-prefix names that the vault exports, a `${SECRET}` expanded in `.env`
  is published by the plugin's `define` (the `.env` value wins); the override warning is the only guard there. `allowedReferences` does not cover `.env` files.
- **Every vault name matching the public prefixes becomes public**, in the bundle. Choose prefixes narrowly in `vault/config.json`: `PUSHER_` would also cover `PUSHER_APP_SECRET`.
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
- **Signed vaults.** The export honours `VAULT_SIGNATURE_MODE` (see the Laravel package). When the build environment says `VAULT_SIGNATURE_MODE=enforce` (or with the `requireSignature: true` option) the plugin also passes `--require-signature`, so an installed `kduma/laravel-config-vault` that predates signatures (it knows `--strict` but not signatures) fails the build (`The "--require-signature" option does not exist`, with a hint to update it) instead of exporting unchecked. The build is protected against a tampered vault only when the build environment sets `VAULT_SIGNATURE_MODE=enforce` and `VAULT_SIGNING_PUBLIC_KEYS`; without them nothing is checked. A rejected signature fails the build and the error ends with a hint.
- Without a `vault/` directory (e.g. CI) it does nothing and does not run PHP. With a vault but no `APP_ENV` it warns and does nothing.

## Options

| Option | Default | |
| --- | --- | --- |
| `env` | `APP_ENV` | vault environment |
| `variant` | `VAULT_VARIANT` | vault variant |
| `prefixes` | not set (the vault's `public.prefixes`) | only narrows the vault's public prefixes: sent as `--only=` per prefix, and each must start with one of them, otherwise the export fails (`--only=X is not a public prefix of the vault; add it to public.prefixes in vault/config.json`). Must be an array of non-empty strings (otherwise the plugin throws). An empty array disables the plugin: it never runs PHP |
| `php` | `$PHP_BINARY` or `php` | PHP executable |
| `artisan` | `artisan` | path of the artisan script |
| `allowedReferences` | `[]` | adds to `public.references` in `vault/config.json`: names a public entry may reference via `${VAR}` without exporting them, passed as `--allow-ref=NAME` (see below) |
| `requireSignature` | `false` | pass `--require-signature` to the export (always done when `process.env.VAULT_SIGNATURE_MODE` is `enforce`, trimmed and case-insensitive): the export verifies the signature whatever the PHP side's mode is, and an older PHP package that does not know it fails the build |
| `cwd` | the Vite root | directory with `vault/` and `artisan` (the denied `vault/` directory is `<cwd>/vault`) |

## Allowed references

The export is strict by default: a `${VAR}` reference from a public entry to anything that is not exported and not listed fails the build.
List the names that are meant to be public:

```js
configVault({ allowedReferences: ['APP_NAME'] })
```

- Exact names only (`/^[A-Za-z_][A-Za-z0-9_.]*$/`), no wildcards. Anything else throws when the plugin is created.
- Keys (`APP_KEY`, `APP_PREVIOUS_KEYS`, `VAULT_DECRYPTION_KEY`, `VAULT_DECRYPTION_KEY_*`, `VAULT_SIGNING_KEY`, `VAULT_SIGNING_KEY_*`) can never be listed: a key can never be public.
- Listing a name does not cover what it references itself, and encrypted entries always fail, listed or not.
- The recommended single place for the list is `public.references` in the committed `vault/config.json`. The export, `vault:check` and the CLI's editor and TUI (`config-vault edit` / `config-vault tui`) all read it, so nothing needs to be kept in sync in CI. `allowedReferences` adds to it.
- When the build fails because of a missing allowance, the error ends with the hint `Add the name to public.references in vault/config.json (or to the allowedReferences option of configVault() in vite.config) if it is meant to be public.`

## Requirements

The plugin always runs `vault:export --public --strict`, so it requires a `kduma/laravel-config-vault` with strict public export (`--strict`, `--allow-ref`). With an older package the build fails closed (the option does not exist) instead of exporting non-strictly,
and the error ends with `The Laravel package is too old for this plugin: update kduma/laravel-config-vault (strict public export, --allow-ref).` Update both packages together.

## Breaking changes

- `vault/public-references` is gone, replaced by `public.references` in `vault/config.json` (it was never released).
- Without a `prefixes` option the plugin sends no `--only`, and `vault:export --public` without `--only` exports the vault's public prefixes (not everything).
- An explicit `prefixes` option outside the vault's `public.prefixes` now fails the build. Declare custom prefixes such as `PUSHER_` in `vault/config.json` instead of (only) in the plugin options.

## Testing

```bash
npm ci        # in the monorepo root
npm test
```

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
