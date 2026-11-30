# Laravel Config Vault

Laravel integration of [`kduma/config-vault`](../config-vault/README.md): boot hook, service provider and `vault:*` Artisan commands. The Vite plugin is a separate npm package, [`@kduma/vite-plugin-config-vault`](../vite-plugin-config-vault/README.md).
The crypto, file format and the PHP API (`Vault`, `VaultLoader`, `KeyManager`, `Exporter`, ...) live in the framework-agnostic core package.


Keep the configuration of every environment in the repository, with git history. Plain values stay readable, secrets are
encrypted with the environment's **public** key (libsodium sealed box), so anyone on the team can add a secret while only the holder of
the private key (servers, selected administrators) can read it. Decryption happens at runtime in plain PHP.
The vault fills the environment right after `.env` is loaded, so `env()` in `config/*.php` keeps working unchanged.

- Per-environment key pairs, optional per-server variants, a shared `default` layer.
- Ciphertexts are bound to the environment and the key name and carry a key id, so a wrong key or a copied value is detected.
- Private key from an env var, from a command (age, YubiKey, 1Password, ...) or from a file.
- Preflight command (`vault:check --decrypt`) for deploys, key rotation, export for debugging.

The same commands (`keys`, `set`, `comment`, `remove`, `show`, `export`, `check`) are also available standalone, without a Laravel application, from the [`kduma/config-vault-cli`](../config-vault-cli/README.md) PHAR.

Requirements: PHP 8.5+, `ext-sodium`, Laravel 12 or 13 components. The package depends on `illuminate/console`, `illuminate/contracts` and `illuminate/support`
(not on `laravel/framework`), so it can be used from other applications built on them. Only `ConfigVault::register()` and `VaultBootstrapper` need
`Illuminate\Foundation\Application`, provided by `laravel/framework` (listed in `suggest`) or by a compatible foundation package such as the one in Laravel Zero.

## Installation

```bash
composer require kduma/laravel-config-vault   # pulls kduma/config-vault
```

The packages are published to a private [Serverless Registry](https://opensource.duma.sh/systems/serverless-registry), not to Packagist.
Add the registry as a Composer repository first, see the [repository README](../../README.md#consuming-the-packages).
A plain Laravel application already has `laravel/framework`; elsewhere require a package that provides `Illuminate\Foundation\Application`.

The service provider (commands and container bindings) is discovered automatically. The boot hook is not,
see the next section.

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
- Encrypted entries without an available key stop the application with an error naming the entries and the accepted variables. This is intentional.
- `VAULT_SKIP_ENCRYPTED=1` loads plain values only and needs no key (e.g. for `npm run build`). Combined with `config:cache` or `optimize` it is refused
  (`refusing to cache config without secrets`), since the cache would lack the secrets.

| Variable | Effect |
| --- | --- |
| `APP_ENV` | selects the `{env}.env` layer |
| `VAULT_VARIANT` | adds the `{env}.{variant}.env` layer |
| `VAULT_DECRYPTION_KEY_{ENV}` | private key (base64) of that environment, must match `{env}.public.key` |
| `VAULT_DECRYPTION_KEY_COMMAND_{ENV}` | command printing the private key (base64), must match |
| `VAULT_DECRYPTION_KEY` | generic key, used only if it matches `{env}.public.key` |
| `VAULT_SKIP_ENCRYPTED=1` | plain values only |
| `VAULT_FORCE=1` | load the vault with `APP_ENV=testing` |
| `VAULT_LOADED` | set by the boot itself (comma-separated names loaded from a vault); lets child processes tell vault values from real overrides, do not set it |

`{ENV}` is the environment name upper-cased with `-` replaced by `_` (`web-1` becomes `WEB_1`).

### Soft commands

These never need decrypted values and work without a key and without an explicit environment (only plain values are loaded when an environment is known):
`config:clear`, `optimize:clear`, `vendor:publish`, `package:discover` (so `composer install` works), `list`, `help`, bare `artisan`,
and any call with `--help` or `-h` as a separate token (before `--`). Only exact command names count, abbreviations (`config:c`) are not soft.
`vault:*` commands do not load the vault at all; with cached config they load `.env` so a key stored there is visible.

## Private key sources

`VAULT_DECRYPTION_KEY_{ENV}`, then `VAULT_DECRYPTION_KEY_COMMAND_{ENV}`, then `VAULT_DECRYPTION_KEY` (only if it matches `{env}.public.key`),
then `vault/{env}.decrypt.key`, and in vault commands (never at boot) `vault/{env}.decrypt.key.age` with your age identities (details in the [core README](../config-vault/README.md#private-key-sources)). In Laravel the variables are read
through `Illuminate\Support\Env`, so real env and `.env` both work.

### age envelope and a YubiKey

`vault:keys production --wrap-age=<recipient> ...` stores the private key only encrypted for the given [age](https://github.com/FiloSottile/age)
recipients in `vault/production.decrypt.key.age` (needs the `age` binary). The `vault:*` commands read it **automatically** with your own age identities
from `~/.config/config-vault/identities.txt` (`$XDG_CONFIG_HOME/config-vault/`, on Windows `%APPDATA%\config-vault\`), a plain age identity file; when a source
earlier in the list (variable, key command, generic key, `.decrypt.key`) provides the key, the envelope is not touched.

```bash
php artisan vault:yubikey setup      # once per machine: saves the identity of your YubiKey into the identities file and prints your recipient
php artisan vault:keys production --wrap-age=age1yubikey1... --wrap-age=age1backup...   # once, by whoever creates the key
php artisan vault:list production --reveal                                              # asks for the PIN and a touch
```

The manual way to fill the identities file (same result as `vault:yubikey setup`):

```bash
mkdir -p ~/.config/config-vault
age-plugin-yubikey --identity >> ~/.config/config-vault/identities.txt
chmod 600 ~/.config/config-vault/identities.txt
```

`age` tries the identities in file order; an `AGE-PLUGIN-YUBIKEY-1...` line needs `age-plugin-yubikey` installed even when another identity would match.
On macOS without a usable `LANG`, age-plugin-yubikey 0.5 crashes on a system locale with a region override; the vault commands set `LANG=en_US.UTF-8` for age and the plugin in that case.
Plain `age-keygen` identities work too (no hardware needed). Keep at least two recipients (second YubiKey or an offline age key).

Alternatively (any other tool, or no identities file) a key command prints the base64 private key:

```dotenv
# local .env, never committed
VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION="age -d -i ~/.config/age/yubikey-identity.txt vault/production.decrypt.key.age"
```

`gpg -d vault/production.decrypt.key.gpg`, `op read 'op://Vault/production/private-key'` and `security find-generic-password -s my-vault-production -w` work the same way.
Working in `local` does not touch the YubiKey as `local` has its own key file.
The web editor (`vault:edit --reveal`) runs such a command in the background and asks for the PIN and the touch in the browser; other commands keep asking in the terminal.

**The application never uses the token.** The envelope is read only by the vault commands (`vault:list --reveal`, `vault:export`, `vault:check --decrypt`,
`vault:keys --rotate`/`--rewrap`, `vault:tui --reveal`, `vault:edit --reveal`), never at boot, so `artisan serve`, php-fpm, queue workers and `migrate` do not
wait for a PIN. A local app that needs encrypted values still needs `VAULT_DECRYPTION_KEY_*`, a key command or `vault/{env}.decrypt.key`.
Every separate command is a new process and asks for the PIN and a touch again; the key is not cached on disk. For many reads use `vault:tui --reveal` or `vault:edit --reveal`
(one resolution, kept in memory).

## Commands

The commands only parse arguments, prompt and print; the work is done by the core services (`KeyManager`, `AccessManager`, `VaultWriter`, `VaultLister`, `Exporter`, `Vault`).

Commands print key names, never values (except `vault:export` and `vault:list --reveal`). `list`, `export`, `remove` and `comment` refuse an unknown environment.

### `vault:keys {env} [--rotate] [--force] [--wrap-age=*] [--show] [--rewrap]`

Generates the key pair of an environment.

- Writes `{env}.public.key` and the private key to `{env}.decrypt.key` (0600), or with `--wrap-age` only encrypted to `{env}.decrypt.key.age`.
- Prints the private key only with `--wrap-age` (servers need the value) or `--show`.
- An empty `--wrap-age=` value (typically an unset shell variable) is an error and writes nothing; it never falls back to a plain `{env}.decrypt.key`.
- Refuses when a key exists. `--rotate` re-encrypts all layers with a new key, `--force` overwrites the pair without rotation (existing secrets become unreadable).
- `--rewrap --wrap-age=A [--wrap-age=B ...]` re-encrypts the **current** private key for the given complete recipient set into `{env}.decrypt.key.age`, without rotating: the key pair, the secrets and the
  servers' `VAULT_DECRYPTION_KEY` stay as they are, and the key is not printed. It resolves the key through the usual sources (a `VAULT_DECRYPTION_KEY_COMMAND_*` / the age envelope with a YubiKey may ask for a PIN or touch).
  Requires at least one non-empty `--wrap-age` and cannot be combined with `--rotate`, `--force` or `--show`. A plain `{env}.decrypt.key` is kept (the command warns about it).
  - Add a second YubiKey (backup): rewrap with all recipients (`--wrap-age` repeated; the recipient of each key comes from `age-plugin-yubikey --list`).
  - Remove one: rewrap without it. This does not revoke it, the old `.age` file stays in git history: after a loss or compromise, rotate (`--rotate`).
  - Several identity files can be concatenated for `age -d -i` (one per YubiKey).
- Rotation needs the old key (via the usual sources). Everything is computed in memory first, so an error before writing changes nothing.
  Writes are sequential, not atomic: private key, layers, public key. The old private key is copied to `{env}.decrypt.key.bak` and removed on success. If a write fails midway the command tells
  how to recover (`git checkout -- vault/` and restore the key from `.bak`).

### `vault:yubikey {action=setup} [--serial=] [--slot=]`

Sets up the identities file of the age envelope and shows what is set up. It is a per-user command: it needs no vault, no key and no environment (it works
outside a project too; the CLI's `config-vault yubikey` does the same).

- `setup` (default) needs the `age` and `age-plugin-yubikey` binaries (it prints install links when one is missing) and asks the plugin (`age-plugin-yubikey --identity`)
  for the identities on the connected YubiKeys. A multiselect lets you choose which to save (those already in the file are marked and adding them again changes nothing);
  they are appended to `identities.txt` as `# name: yubikey-<serial>-slot<slot>`, `# recipient: age1yubikey1...` and the `AGE-PLUGIN-YUBIKEY-1...` line, existing entries untouched (the file is created with mode 0600).
  Then it prints the path of the file and your recipient(s) `age1yubikey1...` (public): send them to the vault admin, who grants access per environment with
  `vault:access <env> add yubikey-<serial>-slot<slot> age1yubikey1...` (one line per saved recipient). Environments without `vault/{env}.recipients.json` are re-wrapped
  with `vault:keys <env> --rewrap --wrap-age=<every recipient>` (the complete set).
  When the token holds no age identity, it offers to run the plugin's own setup wizard (needs a terminal), then detects again.
  Ctrl+C or an empty selection saves nothing.
- With `--no-interaction` nothing is asked: the command saves the only identity found, or the one `--serial` / `--slot` narrow it down to; zero or several matches are an error (the message lists them).
- `status` never touches the token and never runs `age-plugin-yubikey`: it prints the identities file (path, existence, a warning when its mode is looser than 0600 on POSIX), the stored identities
  (name, recipient when known, kind: YubiKey / age X25519 / other plugin; identity lines are never printed), whether `age` and `age-plugin-yubikey` are on `PATH` (with a warning when a
  plugin identity is stored but the plugin is missing: age then fails instead of trying your other identities) and the environments of the vault that have a `{env}.decrypt.key.age`.
  For each of those it says whether the environment is managed (has a `vault/{env}.recipients.json`) and whether one of your stored identities is listed in it
  (`production: managed, you are listed as "krystian"`, `managed, none of your identities is listed (only those with a known recipient are compared)`, `no recipients manifest`, or `invalid recipients manifest (run vault:check)`).
  The manifest is read only; the envelope is never opened.

### `vault:access {action} {env} {args?*} [--force]`

Named age recipients of an environment: who can read `{env}.decrypt.key.age`. They are listed in the committed `vault/{env}.recipients.json` (`{"version": 1, "envelope_sha256": "...", "recipients": {"name": "age1..."}}`,
names `[a-z][a-z0-9._-]*`, sorted; the hash is the sha256 of the `.age` file) so "add a backup token" no longer means recalling the list from memory. The key pair, the secrets and the servers' `VAULT_DECRYPTION_KEY` never change.

| Action | Does |
| --- | --- |
| `list {env}` | Names and recipients; warns when the hash does not match the envelope. Needs no key. |
| `add {env} {name} {recipient}` | Adds a recipient. |
| `remove {env} {name}` | Removes one (refuses the last; warns when one is left: no backup). Does not revoke it, see below. |
| `init {env} {name=recipient}...` | Starts managing an environment. With an existing envelope (or a plain `.decrypt.key`, which is kept) it wraps the current key for the list; without a key pair it generates one and prints the private key once like `vault:keys --wrap-age`. Refuses when a manifest exists. |
| `sync {env}` | Re-wraps for exactly the manifest's list (repair after an interrupted write or a merge conflict). |

```bash
php artisan vault:access production init krystian=age1yubikey1... krystian-backup=age1...   # migrate an existing envelope
php artisan vault:access production add ci-bot age1...
php artisan vault:access production remove krystian-backup
```

Every operation that re-wraps (`add`, `remove`, `init`, `sync`, and `vault:keys --rotate`/`--rewrap` of a managed environment) prints the **complete resulting list** (name and recipient) and asks for confirmation;
`--force` skips the question. With `--no-interaction` and no `--force` it refuses, and declining writes nothing. `add`, `remove`, `sync` and `vault:keys` also say that the list comes from the manifest as it is in the working tree, and inside a git repository every entry that differs from the manifest in `HEAD` is marked (`NEW`, `CHANGED ... (was ...)` for another recipient under an existing name, `REMOVED`).
Before any re-wrap the tool checks manifest against envelope (the `vault:check` problems: hash mismatch, a different number of recipient stanzas than listed). While such a problem exists `add`, `remove` and `vault:keys --rotate`/`--force` refuse outright (the list may contain someone you did not add: review `git diff` / `git log -p` of the manifest), and only an interactive `sync` (or `vault:keys --rewrap`) can re-wrap: it prints the problem and asks a question that names it; `--force` and `--no-interaction` do not apply to it. If the manifest changes while you are confirming, the command aborts without writing. The current key is resolved as usual (the age envelope may ask for a PIN or touch), age runs first and a failure changes nothing;
then the envelope is written, then the manifest, under the vault lock. If that is interrupted (or a merge mixes two branches) `vault:check` reports a hash mismatch; `vault:access sync` repairs it.

`vault:keys` and managed environments: `--rotate` and `--force` take the recipients from the manifest (no `--wrap-age` needed) and update the hash; an explicit `--wrap-age` is accepted only when it equals the manifest set,
otherwise the command points here. `vault:keys` of a managed environment has no `--force`-style skip for the list: under `--no-interaction` it refuses ("run it interactively") and writes nothing. Environments without a manifest behave exactly as before. `vault:check` also reports a manifest without an envelope, an invalid manifest (including duplicate or unknown keys), an envelope changed outside `vault:access`, and a manifest edited without re-wrapping (the envelope header holds a different number of recipient stanzas than the manifest lists).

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

With `--reveal`, when the key comes from a key command (`VAULT_DECRYPTION_KEY_COMMAND_{ENV}`) or the age envelope and is not resolved yet, one line "Resolving the private key for {env}… the terminal or YubiKey may ask for a PIN or touch." is printed first. `vault:tui --reveal` prints the same line before its first reveal.

Shows the effective keys, their value fingerprint (see Value format), their source layer, an "Overridden by env" column (already defined in the environment or `.env`, so the vault will not override it) and a "Comment" column (the comment of that layer, lines joined by ⏎, truncated). `--reveal` decrypts (needs the key).

### `vault:comment {env} {KEY} [{comment}] [--variant=]`

Sets, changes or removes the comment of a defined variable in one layer. The value is not touched (a ciphertext included) and no private key is needed.
An omitted or empty `{comment}` removes the comment. Style is kept: a comment that is only above the variable stays above it, otherwise one line goes inline (`KEY=value # text`) and several lines go above it.
Comment text is public, never put secrets in it; it is validated like the core `CommentText` (valid UTF-8, no control characters, at most 20 lines of 500 characters and 2000 in total).

```bash
php artisan vault:comment production MAIL_HOST "SMTP relay of the mailer"
php artisan vault:comment production MAIL_HOST                  # no text: removes the comment
```

### `vault:export {env} [--variant=] [--only=*] [--format=dotenv|json] [--public] [--strict] [--allow-ref=*] [--output=]`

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
- The file is read on every operation. `vault:check`, `vault:set`, `vault:export --public` (so the Vite build), the editor and the TUI all use it. `--allow-ref` and the Vite plugin's `allowedReferences` add to the references.

Breaking changes in this release (use a minor bump):

- `vault/public-references` is replaced by `vault/config.json` (it was never released): move its names to `public.references`.
- `vault:export --public` without `--only` exports the vault's public prefixes, no longer every entry.
- An explicit `--only` (or Vite `prefixes`) outside the vault's `public.prefixes` fails; custom prefixes have to be declared in `vault/config.json`.
- `Vault::isPublicName()` and `Vault::publicNameMessage()` are instance methods.

### `vault:check [{env}] [--decrypt] [--variant=] [--allow-ref=*]`

Validates the vault files **without the private key**: every layer parses, `default.env` has no encrypted values, every `vault:` value matches
`vault:v1:<kid>:<fp>:<base64>`, the `kid` of each ciphertext matches the current `{env}.public.key`, the public key is valid, file names are valid (`default.{x}.env` is not a layer),
no duplicate keys in a file, no encrypted value with a public prefix (the vault's `public.prefixes`, `VITE_*`/`MIX_*` by default), and the same strict reference rule as `vault:export --public` for every public entry (per environment and variant): it may reference through `${VAR}` only other public entries or names given with `--allow-ref=NAME`, never an encrypted entry or a key.
Names listed in `public.references` of `vault/config.json` (and `--allow-ref=NAME`, which adds to it) are allowed; the build, the editor and the TUI read the same file, so no flags are needed in CI. Problems of `vault/config.json` are reported (those in `public` also fail the public export). An unknown environment is an error. Exits with 1 and lists problems; succeeds without a `vault/` directory. Safe in CI.

With `--decrypt` (and no `{env}` it uses the application's `APP_ENV`) it also finds the private key (`--variant` or `VAULT_VARIANT` selects the layers) and decrypts every entry that would be loaded.
It writes nothing and does not touch the config cache; a missing/wrong key or missing variant file exits with 1. This is the deploy preflight.

### `vault:edit [--open] [--idle=15] [--port=0] [--reveal] [--key-ttl=5]`

Starts a local web editor for the vault (a spreadsheet of variables x layers with preview, diff and save) and prints a one-time URL (`http://127.0.0.1:<port>/?token=...`).
It listens on `127.0.0.1` only. By default it never shows the plaintext of a secret (secrets are write-only, encrypted in the process) and needs no private key.
`--open` also opens the URL in the browser (`open`, `xdg-open` or `start`; if that fails you get a hint). It opens a temporary local launcher file (private directory, mode 0600, removed when the editor stops) that redirects to the URL, so the one-time token never appears in process arguments, `--idle` is the number of minutes (1 to 1440) without a successful authenticated API request after which it stops (the open page pings the server while changes are queued),
`--port` a fixed port (0 = random). `--reveal` allows revealing single secrets one at a time in the browser (it needs the private key, found like everywhere else, including key commands, which run in the background: a YubiKey PIN or "insert the YubiKey" question is asked in the browser, see [the core package](../config-vault/README.md#key-commands-pin-and-yubikey-in-the-browser)); it prints a warning when on. `--key-ttl` is the number of minutes the key stays in memory after the last reveal (1 to 1440, default 5). Stop it with the Quit button, Ctrl+C or by waiting. It refuses to start without a vault. Details and the security model: [the core package](../config-vault/README.md#editor).

The editor sends an in-memory page key in the `X-Vault-Page` header alongside its session cookie on every API request, including CSV downloads. After refreshing the tab, restart `vault:edit` and open the new URL.

### `vault:tui [--reveal]`

A terminal UI on the same model as the web editor (needs an interactive terminal; it refuses to start without one). It shows the matrix of variables x layers as a table (by default `default` plus one environment and its variants; "Columns..." switches the environment), grouped by section: plain values (truncated), `🔒 <kid> <fingerprint>` for encrypted ones, `↑ <layer>` for inherited ones, empty for missing ones. Changes (`*`) are queued in memory: edit a variable (plain value as literal or `${...}` expression, secret through a hidden prompt, remove), comment it (add, change or remove the comment; a pending comment change is marked `*` on its cell), add a variable (name, section, layer, optional comment), add or remove sections, filter "missing in...", then "Review & save" prints the diffs and the problems of the result, asks for confirmation and writes atomically (same rules as the web editor: a file that changed on disk meanwhile is a conflict, nothing is written and the queue is kept; problems the vault did not have before block the save). Ctrl+C steps back to the menu. New secrets are encrypted with the public key only and live in memory until saved or discarded; plaintext secrets are never printed.

`--reveal` adds a "Reveal" action for single encrypted cells (inherited ones are revealed in the layer that defines them): the value is printed once, never queued or kept, and the private key (found like everywhere else, including key commands) is dropped from memory when the command ends. Without `--reveal` no private key is ever looked up. Values are shown for display only: control characters are replaced and `<`/`>` are shown as typographic quotes in the table.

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

- Run `php artisan vault:check --decrypt` as a preflight, then `php artisan config:cache`, then migrations.
  A failing `config:cache` clears the existing cache first; without a cache every request tries to load the vault and fails with a 500 when the key is wrong.
  The preflight stops the deploy before that happens.
- After `config:cache`, `bootstrap/cache/config.php` contains **decrypted** secrets (keep it git-ignored; run `config:clear` after caching locally for another environment).
- Real environment variables win over the vault, so do not duplicate platform-injected values (database credentials, ...) in `vault/`. Remove empty placeholder entries from the server's default `.env`.
- CI: run `php artisan vault:check` (no key needed). Builds without the key can use `VAULT_SKIP_ENCRYPTED=1`.

### Key rotation

```bash
php artisan vault:keys production --rotate --wrap-age=age1... --wrap-age=age1...
```

For an environment managed by `vault:access` leave out `--wrap-age`: the recipients come from `vault/{env}.recipients.json`, you see the list and confirm it, and the hash in the manifest is updated.

Rotation runs locally with the old key available. Order matters:

1. Rotate, verify with `vault:list production --reveal`, commit the changed `vault/` files.
2. Merge or rebase branches that add secrets onto the rotated branch and run `vault:check` (it detects ciphertexts of the old key).
3. Pause auto-deploy, **first** set the new private key on the servers (old cached config keeps working), **then** deploy the rotated commit.
   The reverse order leaves a server with the new vault and the old key.

## Security notes

- Never put the private key literally in `.env` or in a key command; the command should fetch it, not contain it.
- Do not pass secrets as command arguments (shell history, process list).
- `vault:export` without `--output` and `vault:keys --show`/`--wrap-age` print secrets; do not run them in recorded terminals or CI logs.
- Error messages contain key names and file names, never values or keys.
- `~/.config/config-vault/identities.txt` holds secret identities (a YubiKey line is only a reference to the token): keep it at mode 0600, never commit it. The key read through the age envelope exists in memory of the command only, it is never written to disk or cached between commands; each command asks for the PIN and a touch again.
- `vault/{env}.recipients.json` is a plain, unauthenticated repository file: whoever can push can add themselves, and the next `vault:access`/`--rotate` by an admin would wrap the key for them too. Review its diff like a permission change; the confirmation list printed before every re-wrap is the safeguard (read it, do not pass `--force` blindly in scripts).
- Every command that re-wraps or reads the envelope asks for the PIN and a touch of the token again (nothing is cached between processes); use the TUI or the editor for a series of reads.
- After `vault:access remove` the old envelope stays in git history and the removed identity can still decrypt it: rotate (`vault:keys --rotate`) after a lost or compromised key.
- The application boot and the runtime never run `age` or touch the token.
- The sealed box gives confidentiality for anyone with the public key, not authenticity: whoever can push to the repository can replace a value. Review changes of `vault/` like code.

## Credits

- [Krystian Duma](https://github.com/kduma)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
