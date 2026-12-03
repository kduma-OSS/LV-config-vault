# Laravel Config Vault

Laravel integration of [`kduma/config-vault`](../config-vault/README.md): boot hook, service provider and `vault:*` Artisan commands. The Vite plugin is a separate npm package, [`@kduma/vite-plugin-config-vault`](../vite-plugin-config-vault/README.md).
The crypto, file format and the PHP API (`Vault`, `VaultLoader`, `KeyResolver`, `Exporter`, ...) live in the framework-agnostic core package.


Keep the configuration of every environment in the repository, with git history. Plain values stay readable, secrets are
encrypted with the environment's **public** key (libsodium sealed box), so anyone on the team can add a secret while only the holder of
the private key (servers, selected administrators) can read it. Decryption happens at runtime in plain PHP.
The vault fills the environment right after `.env` is loaded, so `env()` in `config/*.php` keeps working unchanged.

- Per-environment key pairs, optional per-server variants, a shared `default` layer.
- Ciphertexts are bound to the environment and the key name and carry a key id, so a wrong key or a copied value is detected.
- Private key from an env var, from a command (1Password, gpg, ...) or from a file.
- Preflight command (`vault:check --decrypt`) for deploys, export for debugging.

Key generation, key rotation, the age/YubiKey envelope, the web editor and the terminal UI are not part of this package. They live in the standalone [`kduma/config-vault-cli`](../config-vault-cli/README.md) PHAR, see [Authoring with the CLI](#authoring-with-the-cli).

Requirements: PHP 8.5+, `ext-sodium`, Laravel 12 or 13 components. The package depends on `illuminate/console`, `illuminate/contracts` and `illuminate/support`
(not on `laravel/framework`), so it can be used from other applications built on them. Only `ConfigVault::register()` and `VaultBootstrapper` need
`Illuminate\Foundation\Application`, provided by `laravel/framework` (listed in `suggest`) or by a compatible foundation package such as the one in Laravel Zero.

## Installation

```bash
composer require kduma/laravel-config-vault   # pulls kduma/config-vault
```

The packages are published to a [Serverless Registry](https://opensource.duma.sh/systems/serverless-registry), not to Packagist; the public mirror needs no token.
Add it as a Composer repository first (`composer config repositories.kduma-oss composer https://oss-registry.duma.dev/composer`), see the [repository README](../../README.md#consuming-the-packages).
A plain Laravel application already has `laravel/framework`; elsewhere require a package that provides `Illuminate\Foundation\Application`.

The service provider (commands and container bindings) is discovered automatically. The boot hook is not,
see the next section.

### First environment

Keys are generated with the CLI, not with an Artisan command (see [Authoring with the CLI](#authoring-with-the-cli)):

```bash
composer require --dev kduma/config-vault-cli
vendor/bin/config-vault keys production     # writes vault/production.public.key and the private key (0600)
```

Then add values with `php artisan vault:set production NAME` as usual.

## Registering the boot hook

The vault has to be loaded after `.env` and **before service providers are registered**, so it cannot be done by a
service provider. Register the hook once, right after the application object is created. Pick one of the two ways.

**1. In the `Application` subclass constructor** (when the app has its own `Application` class):

```php
namespace App;

use Illuminate\Foundation\Application as IlluminateApplication;
use KDuma\LaravelConfigVault\ConfigVault;

class Application extends IlluminateApplication
{
    public function __construct($basePath = null)
    {
        parent::__construct($basePath);

        ConfigVault::register($this);
    }
}
```

**2. In `bootstrap/app.php`**, before the application is returned. `Application::configure()->create()` returns the
application before the kernels bootstrap, so the hook is still registered in time:

```php
$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(/* ... */)
    ->create();

ConfigVault::register($app);

return $app;
```

`ConfigVault::register()` binds the shared `Vault` and `KeyResolver` singletons and adds an `afterLoadingEnvironment`
callback. The service provider binds the same singletons if they are not bound yet, and registers the `vault:*`
commands when running in the console.

Without calling `register()` the commands still work (they operate on files), but nothing is loaded into the environment at boot.

## Directory layout, layers and value format

The vault lives in `base_path('vault')` (not configurable). The layer files, the `vault:v1:<kid>:<fp>:<base64>` value format,
fingerprints, `${VAR}` interpolation and the key sources are framework-agnostic and described in the
[core README](../config-vault/README.md) (`kduma/config-vault`). Short version: `default.env` < `{env}.env` < `{env}.{variant}.env`,
`{env}.public.key` is committed, the private key comes from an env var, a command or `vault/{env}.decrypt.key`.

Laravel-specific: names starting with a public prefix (`VITE_` or `MIX_` by default, see [Public prefixes and allowed references](#public-prefixes-and-allowed-references)) are inlined into the JavaScript bundle, so they cannot be encrypted:
`vault:set` refuses and `vault:check` reports them. See [Vite plugin](#vite-plugin). A value starting with `-` must follow `--`:
`vault:set production NEG -- -1`.

## Loading and precedence

Highest wins:

1. real environment variables (server environment, platform secrets),
2. `.env`,
3. the vault: `default.env` < `{env}.env` < `{env}.{variant}.env`.

The vault only fills keys that are missing. **An empty entry in `.env` (`MAIL_PASSWORD=`) counts as defined and hides the vault value.**

Rules:

- The environment is `--env=<env>` (or `--env <env>`) or `APP_ENV`. It must be explicit, there is no implicit `production`.
  Without it, with an unknown environment (neither `{env}.env` nor `{env}.public.key`), or with a `VAULT_VARIANT` that has no file, boot fails with an error.
  Soft commands (below) and `vault:*` are exempt.
- The variant is `VAULT_VARIANT` (`vault:*` commands accept `--variant`).
- With cached config (`bootstrap/cache/config.php`) the vault does not run, values come from the cache.
- With `APP_ENV=testing` the vault is skipped (`VAULT_FORCE=1` loads it).
- `php artisan test` and `dusk*` commands never load the vault.
- Without a `vault/` directory the package does nothing.
- Encrypted entries without an available key stop the application with an error naming the entries and the accepted variables. This is intentional (not on soft commands, see below).
- `VAULT_SIGNATURE_MODE` (`off` (default when unset), `warn`, `enforce`) checks the signed manifest `vault/{env}.sig` of the environment **before anything of the vault is loaded** (see [Signed vaults](#signed-vaults)).
  It runs on every path that loads the vault, also with `VAULT_SKIP_ENCRYPTED=1`, and also for `config:cache` and `optimize` (they boot without cached config). It does not run with cached config (nothing is loaded) and not for `vault:*`, `test`, `dusk` and `APP_ENV=testing` (without `VAULT_FORCE`).
  `enforce` stops the application with the error; `warn` writes `[config-vault] ...` to stderr (to the PHP error log outside a console) and continues. On **soft commands** (below) a failure never kills the command: the vault is **not loaded** and one warning is printed, so `composer install` (`package:discover`) and `artisan list` keep working.
  An invalid value (`true`, `1`, `enforced`, ...) is an error on a normal command and a warning plus a skipped load on a soft one: it never silently means `off`.
- `VAULT_SKIP_ENCRYPTED=1` loads plain values only and needs no key (e.g. for `npm run build`). Combined with `config:cache` or `optimize` it is refused
  (`refusing to cache config without secrets`), since the cache would lack the secrets.

| Variable | Effect |
| --- | --- |
| `APP_ENV` | selects the `{env}.env` layer |
| `VAULT_VARIANT` | adds the `{env}.{variant}.env` layer |
| `VAULT_DECRYPTION_KEY_{ENV}` | private key (base64) of that environment, must match `{env}.public.key` |
| `VAULT_DECRYPTION_KEY_COMMAND_{ENV}` | command printing the private key (base64), must match |
| `VAULT_DECRYPTION_KEY` | generic key, used only if it matches `{env}.public.key` |
| `VAULT_SIGNATURE_MODE` | `off` (default), `warn` or `enforce`: what to do with `vault/{env}.sig` before the vault is loaded; read as given (not coerced, `true` is invalid) |
| `VAULT_SIGNING_PUBLIC_KEYS` | the trust anchor: comma-separated base64 Ed25519 public keys (`config-vault keys signing.key --public` prints one). Set it only in the real environment, never in `vault/` or a committed file |
| `VAULT_SKIP_ENCRYPTED=1` | plain values only |
| `VAULT_FORCE=1` | load the vault with `APP_ENV=testing` |
| `VAULT_LOADED` | set by the boot itself (comma-separated names loaded from a vault); lets child processes tell vault values from real overrides, do not set it |

`{ENV}` is the environment name upper-cased with `-` replaced by `_` (`web-1` becomes `WEB_1`).

### Soft commands

These never fail because of the key and work without an explicit environment:
`config:clear`, `optimize:clear`, `vendor:publish`, `package:discover` (so `composer install` works), `list`, `help`, bare `artisan`,
and any call with `--help` or `-h` as a separate token (before `--`). Only exact command names count, abbreviations (`config:c`) are not soft.
On soft commands the vault decrypts when a key is available from a source that never prompts: `VAULT_DECRYPTION_KEY_{ENV}`, `VAULT_DECRYPTION_KEY`, or `vault/{env}.decrypt.key`.
`VAULT_DECRYPTION_KEY_COMMAND_{ENV}` is never run there (it could prompt or hang `composer install`); with only a key command configured, only plain values are loaded.
A key that does not match or cannot decrypt prints one `[config-vault]` warning and only plain values are loaded.
Without a key, encrypted values are left unset: `env()` returns `null` (or its default). `VAULT_SKIP_ENCRYPTED=1` still loads plain values only.

**Boot code must tolerate a missing secret.** Laravel boots every service provider (and route files such as `routes/channels.php`) for every artisan command, including `package:discover` run by `composer install`. On a machine without the key, any code that reads an encrypted value during boot gets `null`: e.g. the Pusher broadcaster built by `Broadcast::channel()` fails with `Argument #2 ($secret) must be of type string, null given`. Keep the key on servers that run `composer install` (there it is decrypted), and make boot-time code tolerate `null` elsewhere (CI, builds), e.g. `'secret' => env('PUSHER_APP_SECRET', '')` in `config/broadcasting.php`, or fall back to the `null` broadcaster when the secret is missing:

```php
'default' => env('PUSHER_APP_SECRET') === null && env('BROADCAST_CONNECTION') === 'pusher' ? 'null' : env('BROADCAST_CONNECTION', 'null'),
```

`vault:*` commands do not load the vault at all; with cached config they load `.env` so a key stored there is visible.

## Private key sources

`VAULT_DECRYPTION_KEY_{ENV}`, then `VAULT_DECRYPTION_KEY_COMMAND_{ENV}`, then `VAULT_DECRYPTION_KEY` (only if it matches `{env}.public.key`),
then `vault/{env}.decrypt.key` (details in the [core README](../config-vault/README.md#private-key-sources)). In Laravel the variables are read
through `Illuminate\Support\Env`, so real env and `.env` both work.

### The age envelope is read only by the CLI

`vault/{env}.decrypt.key.age` (the private key wrapped for [age](https://github.com/FiloSottile/age) recipients, e.g. a YubiKey) is read only by the
standalone CLI, with the identities of your user. Neither the application boot nor this package's commands discover or read it on their own, so the envelope never makes `artisan serve`, php-fpm, queue workers
or `migrate` wait for a PIN or a touch, and `vault:list --reveal`, `vault:export` and `vault:check --decrypt` need one of the other sources above.

A key command is the way to get a wrapped key into those commands without the CLI, for example (in a local `.env`, never committed):

```dotenv
VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION="age -d -i ~/.config/age/yubikey-identity.txt vault/production.decrypt.key.age"
```

A key command runs wherever the key is needed: at boot (whenever an encrypted value is loaded) and in the commands above, but never on [soft commands](#soft-commands). One that talks to a YubiKey, like this
example, blocks until the PIN or touch is given (up to its timeout), so use it only on a developer machine, never for unattended servers, queue workers or CI.

The envelope format, the recipients and the YubiKey setup are described in the [CLI README](../config-vault-cli/README.md).

## Commands

The commands only parse arguments, prompt and print; the work is done by the core services (`VaultWriter`, `VaultLister`, `Exporter`, `Vault`).

Commands print key names, never values (except `vault:export` and `vault:list --reveal`). `list`, `export`, `remove` and `comment` refuse an unknown environment.

### `vault:set {env} {KEY} [{value}] [--variant=] [--plain] [--create] [--allow-empty] [--comment=]`

Adds or changes a value, encrypted by default.

```bash
php artisan vault:set production MAIL_PASSWORD                              # hidden prompt
cat secret.txt | php artisan vault:set production PAYPAL_SECRET             # stdin
php artisan vault:set production APP_NAME "My App" --plain
```

- Encrypting needs only `{env}.public.key` (a missing one is reported before asking for the value).
- `--plain` creates `{env}.env` only for a known environment; a new one needs `--create`.
- Empty values are rejected without `--allow-empty`. A value passed as an argument ends up in shell history, prefer the prompt or stdin.
- `--comment=TEXT` sets the variable's comment in the same write (public text, never put secrets in it). An empty `--comment=` removes the comment; omitted, the existing comment is kept.
- After writing, tells whether the value overrides or is overridden by another layer.

### `vault:remove {env} {KEY} [--variant=]`

Removes an entry from a layer keeping the rest of the file, together with the comment lines directly above it (the inline comment goes with its line). Refuses (and changes nothing) when the file was edited in a way the parser cannot preserve (e.g. multi-line values).

### `vault:list {env} [--variant=] [--reveal]`

With `--reveal`, when the key comes from a key command (`VAULT_DECRYPTION_KEY_COMMAND_{ENV}`) and is not resolved yet, one line "Resolving the private key for {env}… the terminal or YubiKey may ask for a PIN or touch." is printed first.

Shows the effective keys, their value fingerprint (see Value format), their source layer, an "Overridden by env" column (already defined in the environment or `.env`, so the vault will not override it) and a "Comment" column (the comment of that layer, lines joined by ⏎, truncated). `--reveal` decrypts (needs the key). It does **not** verify signatures (use `vault:verify`, or `vault:check --decrypt` which applies `VAULT_SIGNATURE_MODE`).

### `vault:comment {env} {KEY} [{comment}] [--variant=] [--layer=]`

Sets, changes or removes the **shared description** of a variable: the comment lines directly above it, written identically in every layer file that defines the key (`default.env`, environments and variants), so the layers stay in sync. The values (a ciphertext included), the layer notes and all other lines are not touched, and no private key is needed. `{env}` (and `--variant`) only has to name a layer that defines the key.
An omitted or empty `{comment}` removes the description; it may have several lines. Every layer file that defines the key must be editable (no multi-line values).

With `--layer=<id>` (`default`, an environment such as `production`, or a variant such as `production.web`) the command sets the **layer note** of that one file instead: the single-line trailing comment of the entry (`KEY=value # note`), leaving the description alone.

Comment text is public, never put secrets in it; it is validated like the core `CommentText` (valid UTF-8, no control characters, at most 20 lines of 500 characters and 2000 in total, no line that looks like a section header or a commented-out `KEY=value`).

```bash
php artisan vault:comment production MAIL_HOST "SMTP relay of the mailer"        # description in every layer with MAIL_HOST
php artisan vault:comment production MAIL_HOST                                    # no text: removes the description
php artisan vault:comment production MAIL_HOST "staging relay" --layer=production # layer note, one file only
```

### `vault:export {env} [--variant=] [--only=*] [--format=dotenv|json] [--public] [--strict] [--allow-ref=*] [--require-signature] [--output=]`

Prints the merged `.env` with **resolved** values (interpolated and decrypted) as literals. A `${VAR}` reference to a variable outside the vault is resolved against the real environment and `.env` (the command boots with them), exactly like the application does at boot;
values defined there win over the vault, also for names the vault has too (the exported value is the one the application sees). Only names of vault entries are exported, never the rest of the environment. Values the running application loaded from the vault at boot (e.g. `Artisan::call('vault:export')` from a worker) are not treated as environment overrides, also in a child process (`php artisan vault:export` run by the worker), thanks to the `VAULT_LOADED` marker the boot sets. For debugging and comparisons.

- `--only=<prefix>` (repeatable) exports only matching names, e.g. `--only=VITE_ --only=MIX_`. With `--public` the vault decides: without `--only` it exports the `public.prefixes` of `vault/config.json` (never every entry), and each `--only` prefix must start with one of them (`--only=X is not a public prefix of the vault; add it to public.prefixes in vault/config.json`), so it can only narrow. The private key is needed only if a matching entry is encrypted. `--format=json` prints one JSON object (used by the Vite plugin).
- `--public` is the mode for output that ends up in a JS bundle. It never decrypts (no key is needed or read) and is **strict**: it exits with 1 (nothing on stdout) unless every selected entry passes. Names only, never values. A selected entry fails when:
  - it is encrypted: `VITE_KEY (encrypted) would be public in the bundle`;
  - it references (`${VAR}`, transitively) an encrypted vault entry, even when listed or overridden by the environment: `VITE_DSN -> DB_PASSWORD (encrypted) would be public in the bundle`;
  - it is a key itself (`APP_KEY` selected through an `APP_` prefix): `APP_KEY is a key and can never be public`;
  - it references a key (`APP_KEY`, `APP_PREVIOUS_KEYS`, `VAULT_DECRYPTION_KEY`, `VAULT_DECRYPTION_KEY_*`), never allowed: `VITE_A -> APP_KEY is a key and can never be public`;
  - it references a name that is neither exported (selected by `--only`) nor allowed: `VITE_LABEL -> CI_TOKEN is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=CI_TOKEN (or add CI_TOKEN to public.references in vault/config.json) if it is meant to be public`. This is decided on names, whether the vault, the environment or nothing defines them, so a build and `vault:check` agree.
- `--strict` asserts strict public mode. It is only valid with `--public` (otherwise exit 1 with `--strict is only valid with --public`); `--public` is always strict in this version, so it changes nothing. Callers pass it so that an older version, which does not know the option and fails with `The "--strict" option does not exist.`, fails closed instead of exporting non-strictly (the Vite plugin always passes it). Each violation is printed as its own `ERROR` line.
- `public.references` of `vault/config.json` is the recommended place for the allowed names (see [Public prefixes and allowed references](#public-prefixes-and-allowed-references)); `--allow-ref=NAME` adds to it (repeatable, exact names, only valid with `--public`, otherwise exit 1 with `--allow-ref is only valid with --public`) allows a public entry to reference `NAME` without exporting it. It covers only that name: what `NAME` itself references (when it is a plain vault entry) must be exported or allowed too. Keys and wildcards are rejected (`--allow-ref=APP_KEY: a key can never be public`).
- When a selected name's value comes from the environment instead of the vault, `--public` writes one line per name to **stderr** on success: `[config-vault] NAME is set by the environment and overrides the vault; that value will be public`. Stdout stays the pure export.
- The signature of the environment is verified first, per `VAULT_SIGNATURE_MODE`, for every format and for `--public` as well as decrypting exports, before anything is decrypted or exported. `enforce` fails with exit 1 and prints nothing on stdout; `warn` writes its warning to **stderr** only, so a JSON stdout stays parseable.
- `--require-signature` verifies the signature **whatever `VAULT_SIGNATURE_MODE` says** (as `enforce` does, also when the mode is `off` or `warn`): the export fails with exit 1 unless the signature is valid and `VAULT_SIGNING_PUBLIC_KEYS` holds a trusted key. Callers that must not depend on the mode pass it: the Vite plugin does when its build environment says `VAULT_SIGNATURE_MODE=enforce` (or with its `requireSignature` option), so an older package that does not know the option (`The "--require-signature" option does not exist.`) fails the build instead of exporting unchecked.
- The files are read once: the signature is verified over, and the export (or `vault:check --decrypt`, or the boot) is made from, the same in-memory snapshot of the vault directory, so a layer replaced in between cannot be exported or loaded unverified.
- Every error (a rejected signature, a bad option, a failed export) goes to **stderr**; stdout stays empty, so `vault:export ... > file` never writes error text into the file.
- Without `--output` it prints plain text to stdout.
- `--output` writes a 0600 file in an existing directory; the container paths `path.public` and `path.storage`/app/public are refused (`Exporter::resolveOutputPath()` takes the forbidden directories as a parameter). Delete the file after use.
- The result is parsed back and compared with the values; a value that does not round-trip is an error instead of a wrong file.

### Public prefixes and allowed references

`vault/config.json` is a committed JSON file (not a layer, no `.gitignore` entry) and the single source of truth for what is public in a JS bundle:

```json
{
    "public": {
        "prefixes": ["VITE_", "PUSHER_"],
        "references": ["APP_NAME", "CI_TOKEN"]
    }
}
```

- `public.prefixes`: the name prefixes that end up in the bundle. Omitted (or no file) means `VITE_` and `MIX_`; when present it **replaces** them. A non-empty array of unique strings matching `/^[A-Za-z_][A-Za-z0-9_.]*$/`. A name that is itself a key (`APP_KEY`, `VAULT_DECRYPTION_KEY*`) is never public, whatever prefix selects it.
- `public.references`: exact names a public entry may reference through `${VAR}` without being exported itself. Keys and wildcards are invalid.
- An unknown key inside `public`, invalid JSON or a wrong type is a problem and fails the public export (fail closed). An unknown top-level key is only reported by `vault:check`. Problems name keys and positions, never values.
- The file is read on every operation. `vault:check`, `vault:set` and `vault:export --public` (so the Vite build) use it, and so do the CLI's editor and TUI. `--allow-ref` and the Vite plugin's `allowedReferences` add to the references.

Breaking changes in this release (use a minor bump):

- `vault/public-references` is replaced by `vault/config.json` (it was never released): move its names to `public.references`.
- `vault:export --public` without `--only` exports the vault's public prefixes, no longer every entry.
- An explicit `--only` (or Vite `prefixes`) outside the vault's `public.prefixes` fails; custom prefixes have to be declared in `vault/config.json`.
- `Vault::isPublicName()` and `Vault::publicNameMessage()` are instance methods.

### `vault:verify [{env}] [--public-key=*]`

Verifies `vault/{env}.sig` (all environments without `{env}`) against the trusted public keys and prints one line per environment (`OK dev: signed by ab12cd34`, or the reason).
It **ignores `VAULT_SIGNATURE_MODE`** and needs no private key, so it is safe in CI. Exits with 1 when any environment is not validly signed, when there are no environments, or when there is no trusted key:
the keys come from `VAULT_SIGNING_PUBLIC_KEYS`, or from `--public-key=<base64>` (repeatable), which replaces it. A signature is Valid when any signature in the file verifies under any trusted key;
otherwise the result is Stale (the vault changed after signing), Untrusted (signed only by unknown keys), Invalid (malformed or corrupted) or Missing.

### `vault:check [{env}] [--decrypt] [--variant=] [--allow-ref=*]`

Validates the vault files **without the private key**: every layer parses, `default.env` has no encrypted values, every `vault:` value matches
`vault:v1:<kid>:<fp>:<base64>`, the `kid` of each ciphertext matches the current `{env}.public.key`, the public key is valid, file names are valid (`default.{x}.env` is not a layer),
no duplicate keys in a file, no encrypted value with a public prefix (the vault's `public.prefixes`, `VITE_*`/`MIX_*` by default), and the same strict reference rule as `vault:export --public` for every public entry (per environment and variant): it may reference through `${VAR}` only other public entries or names given with `--allow-ref=NAME`, never an encrypted entry or a key.
Names listed in `public.references` of `vault/config.json` (and `--allow-ref=NAME`, which adds to it) are allowed; the build and the CLI's editor and TUI read the same file, so no flags are needed in CI. Problems of `vault/config.json` are reported (those in `public` also fail the public export). An unknown environment is an error. Exits with 1 and lists problems; succeeds without a `vault/` directory. Safe in CI.

With `--decrypt` (and no `{env}` it uses the application's `APP_ENV`) it also finds the private key (`--variant` or `VAULT_VARIANT` selects the layers) and decrypts every effective entry and each parked ciphertext in the selected layers.
It writes nothing and does not touch the config cache; a missing/wrong key or missing variant file exits with 1. This is the deploy preflight.
`--decrypt` also applies `VAULT_SIGNATURE_MODE` to the environment (after the structural checks, before the key is resolved): `enforce` fails, `warn` prints the warning to stderr. Plain `vault:check` never verifies (it needs no key and no trust anchor, so it stays safe for CI), but it reports a malformed `vault/{env}.sig`, reserved names inside layers (`VAULT_SIGNATURE_MODE`, `VAULT_SIGNING_*`, `VAULT_DECRYPTION_KEY*` and `VAULT_LOADED` must be set in the real environment, not in the vault) and a missing `signing.key` git-ignore pattern.

## Signed vaults

A sealed box gives confidentiality but not authenticity: anyone who can push can write a valid ciphertext, swap a value, `config.json` or the public key. A signed vault closes that gap.
An admin signs a canonical manifest of each environment with an Ed25519 key (`config-vault sign {env}`, in the CLI; the key can live on a YubiKey through age) and commits `vault/{env}.sig`.
The manifest covers every parsed entry of `default.env`, `{env}.env` and the variant layers (sorted by name within a layer; comments excluded), `config.json`, `{env}.public.key` and `{env}.recipients.json`, and is bound to the environment name.
Servers and CI only hold the **public** keys (`VAULT_SIGNING_PUBLIC_KEYS`) and check the signature before the vault is loaded. This package verifies only; signing is done by the CLI.

- Off by default: with `VAULT_SIGNATURE_MODE` unset nothing is read or checked, and a vault without signing files keeps working.
- Verification costs a parse of every layer of the environment and one Ed25519 verification per boot. With cached config nothing is verified at request time, so run `config:cache` in production (the check then runs once, when the cache is built).
- `enforce` with an empty or invalid `VAULT_SIGNING_PUBLIC_KEYS` fails closed (`no trusted signing keys`).
- The `kid` in the file is only a label for people: every signature is tried under every trusted key, so rotating signers means adding the new key to the anchor (keeping the old one), re-signing and deploying everywhere, and only then removing the old key; removing it earlier makes enforcing servers reject the release that is still live.

Consequences worth knowing:

- Any change to a signed environment makes its signature stale, including `config-vault access` and re-wraps (age output is random). The CLI and `vault:set` / `vault:remove` / `vault:disable` / `vault:enable` print a note when an environment that was in step becomes stale; run `config-vault sign {env}` (or Sign in `config-vault edit` / `tui`) after reviewing the diff. Comments and the vault layout are not signed: `vault:comment`, sections, groups, headings, descriptions, notes and the position of a variable never make a signature stale. A parked definition (`#~ KEY=value`) is a comment, so it is not loaded and not signed; parking or restoring one changes what is loaded and does make the signature stale.
- A broken variant layer blocks the other variants of the same environment, because they share one `.sig`.
- `default.env` and `config.json` are part of every environment. Two pull requests that each touch `default.env` can both be valid alone and leave the merged vault stale: run `vault:verify` on the main branch.
- `signed_at` in the file is informational and unauthenticated.
- Out of scope: rollback (an old, validly signed vault is accepted again) and replay across projects that share a signer and an environment name.
- `vault/signing.key.recipients.json` itself is unsigned: the confirmation list the CLI prints on `access` is its only safeguard.

### Disable or enable a layer definition

```bash
php artisan vault:disable production FILESYSTEM_FTP_HOST --variant=import
php artisan vault:enable production FILESYSTEM_FTP_HOST --variant=import
php artisan vault:disable production FILESYSTEM_FTP_HOST --everywhere
```

The first command parks the original assignment with the `#~ ` marker. The variant then inherits its effective value from production or the default layer. Enabling restores the assignment. Use `default` by itself as the environment to edit the shared layer. Use `--everywhere` with a named environment to edit its base layer and variants. Use `--variant` to address a single variant. An active definition in the same file must be removed before enabling a parked value.

## Authoring with the CLI

Creating keys, rotating them, managing age recipients and the YubiKey, and the interactive editors are not part of this package.
Production applications only need the boot loader and the day-to-day `vault:*` commands, so the package no longer ships an HTTP editor,
code that spawns `age` and YubiKey processes, or key generation code in `vendor/`: a smaller attack surface in production. These features are in the
standalone CLI, a PHAR installed next to the project for development and CI:

```bash
composer require --dev kduma/config-vault-cli     # per project: vendor/bin/config-vault
```

Run it in the project directory (the one that contains `vault/`). `vendor/bin/config-vault help <command>` shows every argument and option.

| Removed artisan command | CLI command |
| --- | --- |
| `php artisan vault:keys` | `vendor/bin/config-vault keys` |
| `php artisan vault:yubikey` | `vendor/bin/config-vault yubikey` |
| `php artisan vault:access` | `vendor/bin/config-vault access` |
| `php artisan vault:edit` | `vendor/bin/config-vault edit` |
| `php artisan vault:tui` | `vendor/bin/config-vault tui` |

The day-to-day commands exist in the CLI too, without the `vault:` prefix: `set`, `comment`, `remove`, `export` and `check` (e.g. `vendor/bin/config-vault set production NAME`), and `show` is the equivalent of `vault:list`.

The CLI works on the same vault files and accepts the same key sources, plus the age envelope. Its full reference is the [CLI README](../config-vault-cli/README.md).

## Vite plugin

Vite reads `VITE_*` (and Mix `MIX_*`) at build time from `.env*` files and the process environment, not from the PHP vault.
The npm package [`@kduma/vite-plugin-config-vault`](../vite-plugin-config-vault/README.md) fills them from the vault (it runs `vault:export` of this package):

```bash
npm install --save-dev @kduma/vite-plugin-config-vault
```

```js
// vite.config.js
import configVault from '@kduma/vite-plugin-config-vault';

export default defineConfig({
    plugins: [configVault(), /* ... */],
});
```

Such values end up in the public bundle, so they must be **plain** entries (`vault:set production VITE_APP_TITLE "..." --plain`).
Options and behaviour are described in the plugin's README.

## Testing behaviour

The vault is skipped when `APP_ENV=testing` (unless `VAULT_FORCE=1`), and `artisan test` / `dusk` never load it, so test suites do not need keys.

The pure logic is tested in the core package (`packages/config-vault/tests`, plain Pest, no application). This package's tests
(`packages/laravel-config-vault/tests`) run on [Orchestra Testbench](https://packages.tools/testbench) through `KDuma\LaravelConfigVault\Tests\TestCase`,
which registers the service provider. Some tests boot a throw-away application in a subprocess
(the boot hook terminates the process with `exit(1)` on errors).
Run everything from the monorepo root (`composer install` first):

```bash
vendor/bin/pest
```

## Deployment notes

Every server needs `APP_ENV` (explicit), `VAULT_VARIANT` (if it has a variant) and the private key (`VAULT_DECRYPTION_KEY_{ENV}`, the command variant, or `VAULT_DECRYPTION_KEY`).

- Run `php artisan vault:check --decrypt` as a preflight (it also verifies the signature in `warn`/`enforce`), then `php artisan config:cache`, then migrations.
  A failing `config:cache` clears the existing cache first; without a cache every request tries to load the vault and fails with a 500 when the key is wrong.
  The preflight stops the deploy before that happens.
- After `config:cache`, `bootstrap/cache/config.php` contains **decrypted** secrets (keep it git-ignored; run `config:clear` after caching locally for another environment).
- Real environment variables win over the vault, so do not duplicate platform-injected values (database credentials, ...) in `vault/`. Remove empty placeholder entries from the server's default `.env`.
- CI: run `php artisan vault:check` (no key needed). Builds without the key can use `VAULT_SKIP_ENCRYPTED=1`, and their boot code must tolerate `null` secrets ([Soft commands](#soft-commands)).
- Signed vaults: set `VAULT_SIGNATURE_MODE=enforce` and `VAULT_SIGNING_PUBLIC_KEYS` in the environment of every server (Forge, Laravel Cloud, ...), in the real environment and not in `vault/` or `.env` that the pushed repository controls, and of the build that runs the Vite plugin.
  Run `vault:verify` in CI on the main branch, for example in GitHub Actions:

  ```yaml
  - run: php artisan vault:verify
    env: { VAULT_SIGNING_PUBLIC_KEYS: ${{ vars.VAULT_SIGNING_PUBLIC_KEYS }} }
  ```

  On the server run `php artisan vault:check --decrypt` before `config:cache`: it fails the deploy on a bad signature before the cache is touched.

### Key rotation

Rotation is done with the CLI, on a machine that has the old key available:

```bash
vendor/bin/config-vault keys production --rotate --wrap-age=age1... --wrap-age=age1...
```

For an environment managed by `config-vault access` leave out `--wrap-age`: the recipients come from `vault/{env}.recipients.json`, you see the list and confirm it, and the hash in the manifest is updated.

Order matters:

1. Rotate, verify with `vault:list production --reveal` (it needs a key source other than the age envelope, see [Private key sources](#private-key-sources)), commit the changed `vault/` files.
2. Merge or rebase branches that add secrets onto the rotated branch and run `vault:check` (it detects ciphertexts of the old key).
3. Pause auto-deploy, **first** set the new private key on the servers (old cached config keeps working), **then** deploy the rotated commit.
   The reverse order leaves a server with the new vault and the old key.

## Security notes

- Never put the private key literally in `.env` or in a key command; the command should fetch it, not contain it.
- Do not pass secrets as command arguments (shell history, process list).
- `vault:export` without `--output` prints secrets, and so does `config-vault keys --wrap-age` (the private key, printed once); do not run them in recorded terminals or CI logs.
- Error messages contain key names and file names, never values or keys.
- The CLI's `~/.config/config-vault/identities.txt` holds secret identities (a YubiKey line is only a reference to the token): keep it at mode 0600, never commit it.
  Only the CLI reads it.
- `vault/{env}.recipients.json` is a plain, unauthenticated repository file: whoever can push can add themselves, and the next `config-vault access` or `keys --rotate` by an admin would wrap the key for them too. Review its diff like a permission change; the confirmation list the CLI prints before every re-wrap is the safeguard (read it, do not pass `--force` blindly in scripts).
- After `config-vault access remove` the old envelope stays in git history and the removed identity can still decrypt it: rotate (`config-vault keys --rotate`) after a lost or compromised key.
- The application boot and this package's commands never read the age envelope or run `age` on their own; only a key command you configure (`VAULT_DECRYPTION_KEY_COMMAND_{ENV}`) runs a process, and one that uses a YubiKey can block until the PIN or touch is given.
- The sealed box gives confidentiality for anyone with the public key, not authenticity: whoever can push to the repository can replace a value. Review changes of `vault/` like code.
  With signed manifests and `VAULT_SIGNATURE_MODE=enforce` authenticity is covered too, **but only where the mode and `VAULT_SIGNING_PUBLIC_KEYS` are set in the real environment**: servers, `config:cache`, CI preflights and the Vite build. Anywhere else (a laptop, a build without them, cached config built elsewhere) nothing is checked. The trust anchor must never be readable from, or writable through, the repository. See [Signed vaults](#signed-vaults) for what is not covered.

## Upgrading to 0.7.0

- `vault:check` now flags `VAULT_DECRYPTION_KEY*`, `VAULT_SIGNING_*`, `VAULT_SIGNATURE_MODE` and `VAULT_LOADED` defined inside a layer, and the boot never loads these names from the vault into the environment (they belong to the real environment). Move them out of `vault/*.env`.

## Upgrading to 0.4.0

- The artisan commands `vault:keys`, `vault:yubikey`, `vault:access`, `vault:edit` and `vault:tui` are removed. Use `vendor/bin/config-vault` with
  `keys`, `yubikey`, `access`, `edit` and `tui` instead, see [Authoring with the CLI](#authoring-with-the-cli). Scripts that call the removed commands fail with an unknown command error.
- The age envelope (`vault/{env}.decrypt.key.age`) is read only by the CLI. `vault:list --reveal`, `vault:export` and `vault:check --decrypt` no longer read it:
  they need `VAULT_DECRYPTION_KEY_{ENV}`, a key command, `VAULT_DECRYPTION_KEY` or `vault/{env}.decrypt.key` (see [Private key sources](#private-key-sources)).
  The application boot never read it.
- Key generation, rotation and recipient management move to the CLI. `vault:check` still validates `vault/{env}.recipients.json` (read-only).
- `vault:set`, `vault:comment`, `vault:remove`, `vault:list`, `vault:export --public` (the Vite build) and `vault:check` keep working as before, apart from the key sources above.

## Credits

- [Krystian Duma](https://github.com/kduma)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
