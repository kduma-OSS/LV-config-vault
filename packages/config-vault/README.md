# Laravel Config Vault

Keep the configuration of every environment in the repository, with git history. Plain values stay readable, secrets are
encrypted with the environment's **public** key (libsodium sealed box), so anyone on the team can add a secret while only the holder of
the private key (servers, selected administrators) can read it. Decryption happens at runtime in plain PHP.
The vault fills the environment right after `.env` is loaded, so `env()` in `config/*.php` keeps working unchanged.

- Per-environment key pairs, optional per-server variants, a shared `default` layer.
- Ciphertexts are bound to the environment and the key name and carry a key id, so a wrong key or a copied value is detected.
- Private key from an env var, from a command (age, YubiKey, 1Password, ...) or from a file.
- Preflight command (`vault:check --decrypt`) for deploys, key rotation, export for debugging.

Requirements: PHP 8.5+, `ext-sodium`, Laravel 12.

## Installation

```bash
composer require kduma/laravel-config-vault
```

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

## Directory layout and layers

The vault lives in `base_path('vault')` (not configurable).

```
vault/
  default.env                 # plain values shared by all environments (optional)
  production.env              # environment layer
  production.web.env          # variant layer (VAULT_VARIANT=web)
  production.public.key       # public key, committed
  production.decrypt.key.age  # private key wrapped with age (optional, may be committed)
  local.decrypt.key           # private key, git-ignored, chmod 600
```

- `default.env` holds plain values only (an encrypted entry is rejected).
- `{env}.env` is the environment layer, `{env}.{variant}.env` overrides it for a server with that variant.
- `{env}.public.key` lets anyone add secrets without the private key.
- `vault/.gitignore` (`*.decrypt.key`, `*.bak`, `.vault-*`) is created by `vault:keys` (and by `vault:set` when it creates the directory); missing patterns are appended, your own lines are kept. Commit it: `vault:check` fails when it is missing or incomplete. A directory with only `.gitignore` counts as no vault. Never commit a plain private key.
  A `.decrypt.key.age` file may be committed: it is useless without the age identity.
- Environment and variant names may contain `A-Za-z0-9_-` only.

Files use dotenv syntax; comments are preserved by the commands.

## Value format

```dotenv
MAIL_HOST=smtp.example.com
MAIL_PASSWORD=vault:v1:3fa9c1d2:5e884898:Z2VuZXJhdGVkLWNpcGhlcnRleHQ...
```

- `vault:v1:<kid>:<fp>:<base64>` is an encrypted secret (sealed box). `kid` is the first 8 hex characters of the sha256 of the public key.
  A ciphertext made with another key fails with a readable error (`encrypted with a different key`), and `vault:check` detects it without the private key.
- The plaintext is bound to the environment and the entry name: a ciphertext copied under another name or into another
  environment does not decrypt. Moving a value between `{env}.env` and `{env}.{variant}.env` is fine.
- `${VAR}` interpolation works in plain values (e.g. `APP_URL=${APP_HOST}`) and across layers. Decrypted values are inserted literally.
- `vault:set --plain` writes a literal (`$` is escaped). Edit the layer file by hand to use `${VAR}` references.
- A value starting with `-` must follow `--`: `vault:set production NEG -- -1`.
- A plain value cannot start with `vault:`; malformed `vault:` values are rejected instead of being loaded as literals.
- `fp` is the value fingerprint: the first 8 hex characters of `sha256("config-vault:fp:v1\0" . plaintext)`. It is not bound to the environment, name or key, so the same value
  has the same `fp` everywhere (also for plain values, `vault:list` computes it on the fly). It lets you see without any key whether two values, possibly in different
  environments under different keys, are equal. Decrypting verifies it, so a tampered `fp` is detected (`vault:check --decrypt`, boot).
  **Caveat:** it is an unkeyed, truncated hash. Anyone with the repository can guess low-entropy secrets (short passwords) offline against it. With 8 hex characters (32 bits) a false "same" has a chance of about 1 in 4 billion.
- Names starting with `VITE_` or `MIX_` are inlined into the JavaScript bundle, so they cannot be encrypted: `vault:set` refuses and `vault:check` reports them. See [Vite plugin](#vite-plugin).
- Ciphertexts are not padded, so their length reveals the approximate length of the secret.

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

`{ENV}` is the environment name upper-cased with `-` replaced by `_` (`web-1` becomes `WEB_1`).

### Soft commands

These never need decrypted values and work without a key and without an explicit environment (only plain values are loaded when an environment is known):
`config:clear`, `optimize:clear`, `vendor:publish`, `package:discover` (so `composer install` works), `list`, `help`, bare `artisan`,
and any call with `--help` or `-h` as a separate token (before `--`). Only exact command names count, abbreviations (`config:c`) are not soft.
`vault:*` commands do not load the vault at all; with cached config they load `.env` so a key stored there is visible.

## Private key sources

Looked up in this order, the first found wins:

1. `VAULT_DECRYPTION_KEY_{ENV}`,
2. `VAULT_DECRYPTION_KEY_COMMAND_{ENV}`: run from the project directory, only when something has to be decrypted, once per process, 120 s timeout.
   stderr goes to the terminal (PIN, YubiKey touch). The output is not written to disk,
3. `VAULT_DECRYPTION_KEY`: skipped when it does not match `{env}.public.key` (the error then says so),
4. `vault/{env}.decrypt.key`.

Keys from 1, 2 and 4 are verified against `{env}.public.key` (mismatch is an error). A malformed key gives an error naming the source.

### Key command with age and a YubiKey

`vault:keys production --wrap-age=<recipient> ...` stores the private key only encrypted for the given [age](https://github.com/FiloSottile/age)
recipients in `vault/production.decrypt.key.age` (needs the `age` binary). Decrypting needs the identity, e.g. `age-plugin-yubikey` (PIN and touch, the ECDH runs on the device):

```bash
age-plugin-yubikey --identity > ~/.config/age/yubikey-identity.txt
php artisan vault:keys production --wrap-age=age1yubikey1... --wrap-age=age1backup...
```

```dotenv
# local .env, never committed
VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION="age -d -i ~/.config/age/yubikey-identity.txt vault/production.decrypt.key.age"
```

Keep at least two recipients (second YubiKey or an offline age key). Any command that prints the base64 private key works as well:
`gpg -d vault/production.decrypt.key.gpg`, `op read 'op://Vault/production/private-key'`, `security find-generic-password -s my-vault-production -w`.
Working in `local` does not touch the YubiKey as `local` has its own key file.

## Commands

Commands print key names, never values (except `vault:export` and `vault:list --reveal`). `list`, `export` and `remove` refuse an unknown environment.

### `vault:keys {env} [--rotate] [--force] [--wrap-age=*] [--show]`

Generates the key pair of an environment.

- Writes `{env}.public.key` and the private key to `{env}.decrypt.key` (0600), or with `--wrap-age` only encrypted to `{env}.decrypt.key.age`.
- Prints the private key only with `--wrap-age` (servers need the value) or `--show`.
- Refuses when a key exists. `--rotate` re-encrypts all layers with a new key, `--force` overwrites the pair without rotation (existing secrets become unreadable).
- Rotation needs the old key (via the usual sources). Everything is computed in memory first, so an error before writing changes nothing.
  Writes are sequential, not atomic: private key, layers, public key. The old private key is copied to `{env}.decrypt.key.bak` and removed on success. If a write fails midway the command tells
  how to recover (`git checkout -- vault/` and restore the key from `.bak`).

### `vault:set {env} {KEY} [{value}] [--variant=] [--plain] [--create] [--allow-empty]`

Adds or changes a value, encrypted by default.

```bash
php artisan vault:set production MAIL_PASSWORD                              # hidden prompt
cat secret.txt | php artisan vault:set production PAYPAL_SECRET             # stdin
php artisan vault:set production APP_NAME "My App" --plain
```

- Encrypting needs only `{env}.public.key` (a missing one is reported before asking for the value).
- `--plain` creates `{env}.env` only for a known environment; a new one needs `--create`.
- Empty values are rejected without `--allow-empty`. A value passed as an argument ends up in shell history, prefer the prompt or stdin.
- After writing, tells whether the value overrides or is overridden by another layer.

### `vault:remove {env} {KEY} [--variant=]`

Removes an entry from a layer keeping the rest of the file. Refuses (and changes nothing) when the file was edited in a way the parser cannot preserve (e.g. multi-line values).

### `vault:list {env} [--variant=] [--reveal]`

Shows the effective keys, their value fingerprint (see Value format), their source layer and an "Overridden by env" column (already defined in the environment or `.env`, so the vault will not override it). `--reveal` decrypts (needs the key).

### `vault:export {env} [--variant=] [--only=*] [--format=dotenv|json] [--output=]`

Prints the merged `.env` with **resolved** values (interpolated and decrypted) as literals. References to variables outside the vault are not resolved. For debugging and comparisons.

- `--only=<prefix>` (repeatable) exports only matching names, e.g. `--only=VITE_ --only=MIX_`; the private key is needed only if a matching entry is encrypted. `--format=json` prints one JSON object (used by the Vite plugin).
- Without `--output` it prints plain text to stdout.
- `--output` writes a 0600 file in an existing directory; `public/` and `storage/app/public` are refused. Delete the file after use.
- The result is parsed back and compared with the values; a value that does not round-trip is an error instead of a wrong file.

### `vault:check [{env}] [--decrypt] [--variant=]`

Validates the vault files **without the private key**: every layer parses, `default.env` has no encrypted values, every `vault:` value matches
`vault:v1:<kid>:<fp>:<base64>`, the `kid` of each ciphertext matches the current `{env}.public.key`, the public key is valid, file names are valid (`default.{x}.env` is not a layer),
no duplicate keys in a file, no encrypted `VITE_*`/`MIX_*` value. An unknown environment is an error. Exits with 1 and lists problems; succeeds without a `vault/` directory. Safe in CI.

With `--decrypt` (and no `{env}` it uses the application's `APP_ENV`) it also finds the private key (`--variant` or `VAULT_VARIANT` selects the layers) and decrypts every entry that would be loaded.
It writes nothing and does not touch the config cache; a missing/wrong key or missing variant file exits with 1. This is the deploy preflight.

## Vite plugin

Vite reads `VITE_*` (and Mix `MIX_*`) at build time from `.env*` files and the process environment, not from the PHP vault. The package ships a Vite plugin that fills them from the vault:

```js
// vite.config.js
import configVault from './packages/config-vault/resources/vite/config-vault.js';

export default defineConfig({
    plugins: [configVault(), /* ... */],
});
```

- Such values end up in the public bundle, so they must be **plain** entries (`vault:set production VITE_APP_TITLE "..." --plain`).
- The plugin runs `php artisan vault:export <env> [--variant=] --only=VITE_ --only=MIX_ --format=json` and inlines the result as `import.meta.env.*`.
  Names already defined in `.env*` files or the process environment are skipped, so real env and `.env` win like at runtime.
- The build needs PHP and the environment name (`APP_ENV`, from the process env or `.env`; `VAULT_VARIANT` for a variant). A non-zero exit of PHP fails the build with its output.
- Without a `vault/` directory (e.g. CI) it does nothing and does not run PHP. With a vault but no `APP_ENV` it warns and does nothing.
- Options: `env`, `variant`, `prefixes` (default `['VITE_', 'MIX_']`), `php` (default `$PHP_BINARY` or `php`), `artisan` (default `artisan`), `cwd` (default the Vite root).
- Test: `node --test packages/config-vault/resources/vite/config-vault.test.mjs`.

## Testing behaviour

The vault is skipped when `APP_ENV=testing` (unless `VAULT_FORCE=1`), and `artisan test` / `dusk` never load it, so test suites do not need keys.

The package tests live in `tests/`. Unit tests need no application. Integration tests need a Laravel application (they use the host
application's `Tests\TestCase`; standalone you would use `orchestra/testbench`, which is not wired up yet). Some tests boot a
throw-away application in a subprocess (the boot hook terminates the process with `exit(1)` on errors).
In a host project, add the directories to `phpunit.xml` and `uses(TestCase::class)->in('../packages/config-vault/tests/Integration')` to `tests/Pest.php`, and map
`KDuma\LaravelConfigVault\Tests\` to `packages/config-vault/tests/` in `autoload-dev`.

```bash
vendor/bin/pest packages/config-vault/tests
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
- The sealed box gives confidentiality for anyone with the public key, not authenticity: whoever can push to the repository can replace a value. Review changes of `vault/` like code.

## Credits

- [Krystian Duma](https://github.com/kduma)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
