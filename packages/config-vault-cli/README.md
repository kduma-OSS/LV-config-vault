# Config Vault CLI

Standalone command line tool for the [config vault](../../README.md): the same commands as the `vault:*` Artisan commands of
[`kduma/laravel-config-vault`](../laravel-config-vault/README.md), for any project that has a `vault/` directory, with or without Laravel.
It is a [Laravel Zero](https://laravel-zero.com) 13 application shipped as one PHAR (`config-vault`).

Requirements: PHP 8.5+ with `ext-sodium`, `ext-dom`, `ext-fileinfo`, `ext-filter`, `ext-iconv`, `ext-json`, `ext-pcre`, `ext-phar` and `ext-tokenizer`
(all of them are in a default PHP build; the Composer package declares exactly the ones the PHAR checks at startup, so `composer require` fails up front on a PHP without them).
The environment is read like artisan does: `{project}/.env` or `.env.{APP_ENV}` / `--env=NAME`, real environment variables win; a `.env` next to the PHAR is ignored,
and the cache files of a Laravel application (`APP_CONFIG_CACHE`, `APP_SERVICES_CACHE`, ...) are never read.

## Installation

The package `kduma/config-vault-cli` contains only the PHAR (`bin/config-vault`), nothing else, so it adds no dependencies to your project
(it installs next to Laravel, whatever its version). Packages are published to a private
[Serverless Registry](https://opensource.duma.sh/systems/serverless-registry): configure the Composer repository and the read token first,
see [Consuming the packages](../../README.md#composer).

```bash
composer require --dev kduma/config-vault-cli      # per project: vendor/bin/config-vault
composer global require kduma/config-vault-cli     # for all projects: ~/.composer/vendor/bin (or ~/.config/composer/vendor/bin) on PATH
```

## Usage

Run it in the project directory (the one that contains `vault/`):

```bash
config-vault keys dev                         # generate the key pair of the "dev" environment (creates vault/ and vault/.gitignore)
config-vault keys production --wrap-age=age1...   # private key only as age-encrypted file, printed once
# (an empty --wrap-age= value, e.g. an unset variable, is an error and writes nothing)
config-vault keys production --rewrap --wrap-age=age1yubikey1... --wrap-age=age1backup...   # add/remove a YubiKey: same key pair, new recipient set
config-vault access list production           # names and recipients of vault/production.recipients.json (warns on a hash mismatch, needs no key)
config-vault access init production krystian=age1yubikey1... backup=age1...   # name an existing envelope's recipients (or generate the key pair)
config-vault access add production ci-bot age1...      # prints the complete resulting list and asks; --force skips the question
config-vault access remove production backup           # does not revoke: rotate after a loss
config-vault access sync production           # repair after an interrupted write or a merge conflict
config-vault keys dev --rotate                # new key pair, re-encrypts every layer of the environment
# --rewrap re-encrypts the current private key (resolved as usual, may ask for a YubiKey PIN/touch) for ALL the recipients given,
# so a backup YubiKey = list every key's recipient (`age-plugin-yubikey --list`). Removing a recipient does not revoke it (git history):
# after a loss or compromise use --rotate. Several identity files can be concatenated for `age -d -i`.

config-vault set dev APP_NAME MyApp --plain   # plain value, readable in the repository
printf '%s' "$SECRET" | config-vault set dev STRIPE_SECRET   # encrypted; read from stdin (or prompted), not from the shell history
config-vault set dev STRIPE_SECRET --variant=server1         # a server variant layer
config-vault set dev APP_NAME MyApp --plain --comment="Shown in the title"   # with a comment (public text; --comment= removes it)
config-vault comment dev APP_NAME "Application name"       # only the comment; the value is not touched, no private key needed
config-vault remove dev STRIPE_SECRET

config-vault show dev                         # effective entries and the layer of each, secrets masked
config-vault show dev --reveal                # decrypts (needs the private key)

config-vault export dev --format=json         # decrypted, merged; dotenv (default) or json
config-vault export dev --only=VITE_ --output=.env.local   # to a 0600 file instead of stdout

config-vault check                            # consistency of all vault files, needs no private key (CI)
config-vault check production --decrypt       # also decrypts every entry (preflight before a deploy)

config-vault edit --open                      # local web editor on 127.0.0.1 (stops after 15 idle minutes; --idle=MIN, --port=N);
                                              # --open uses a temporary local file, so the token never appears in process arguments
config-vault edit --reveal --key-ttl=5        # also allow revealing single secrets in the browser (needs the private key; a YubiKey PIN is asked in the browser)
config-vault yubikey setup                    # once per machine: save your YubiKey identity for reading age-wrapped keys and print your recipient (works outside a project)
config-vault yubikey status                   # identities file, stored identities, age/age-plugin-yubikey availability, environments with an age-wrapped key
config-vault tui                              # terminal UI on the same model as the editor (needs a TTY; --reveal allows revealing single secrets)
```

The editor sends an in-memory page key in the `X-Vault-Page` header alongside its session cookie on every API request, including CSV downloads. The idle timer resets on successful authenticated API requests. After refreshing the tab, restart `config-vault edit` and open the new URL.

| Command | Same as | Description |
| --- | --- | --- |
| `keys` | `vault:keys` | Generate (or rotate) the key pair of an environment |
| `access` | `vault:access` | Named age recipients of an environment (`list`, `add`, `remove`, `init`, `sync`); every re-wrap shows the full list and asks (`--force` skips; refuses with `--no-interaction` otherwise) |
| `set` | `vault:set` | Set a value (encrypted unless `--plain`); `--comment=` sets, changes (empty: removes) or keeps the comment |
| `comment` | `vault:comment` | Set, change or remove the comment of a variable in one layer (the value is not touched, no private key needed) |
| `remove` | `vault:remove` | Remove a value from a layer, with the comment lines directly above it |
| `show` | `vault:list` | List the effective entries, their layers and comments (`list` is the built-in command listing commands) |
| `export` | `vault:export` | Export the merged, decrypted vault |
| `check` | `vault:check` | Check consistency (and decryptability with `--decrypt`) |
| `tui` | `vault:tui` | Terminal UI of the vault (table, edit, comment, add, sections, review and save); `--reveal` allows revealing single secrets; needs a terminal (TTY) |
| `yubikey` | `vault:yubikey` | `setup` saves the identities of your YubiKey (age-plugin-yubikey) into the identities file and prints your recipient, `status` shows what is set up; needs no vault or key |
| `edit` | `vault:edit` | Local web editor of the vault (`--open`, `--idle=`, `--port=`, `--reveal`, `--key-ttl=`); needs no private key and never shows secrets unless `--reveal` |

`config-vault help <command>` shows every argument and option, `config-vault --version` the version of the tool.

### Where the vault is

By default `./vault` of the working directory. `--vault-dir=PATH` (or `--vault-dir PATH`, relative to the working directory) selects another
vault, it works with every command. The **project directory** is the parent of the vault directory: its `.env` is read and
`export --output` refuses to write into its `public/` and `storage/app/public/`.

### Where the private key comes from

Same order as in Laravel (first match wins): `VAULT_DECRYPTION_KEY_{ENV}`, `VAULT_DECRYPTION_KEY_COMMAND_{ENV}`, `VAULT_DECRYPTION_KEY`,
`vault/{env}.decrypt.key`, then `vault/{env}.decrypt.key.age` read with your age identities from `~/.config/config-vault/identities.txt`
(`$XDG_CONFIG_HOME/config-vault/`, Windows `%APPDATA%\config-vault\`; a plain age identity file, for a YubiKey
`config-vault yubikey setup` fills it for a YubiKey, or by hand `age-plugin-yubikey --identity >> ~/.config/config-vault/identities.txt` and `chmod 600`). The envelope may ask for a PIN or touch
once per command (nothing is cached on disk), `tui --reveal` and `edit --reveal` keep the key in memory. The variables come from the real environment or from the `.env` of the project, read exactly like
`artisan` does (real environment variables win over `.env`, `.env.{APP_ENV}` is read too). `APP_ENV` and `VAULT_VARIANT` are the defaults
of `check --decrypt`.

> **Warning:** `VAULT_DECRYPTION_KEY_COMMAND_{ENV}` in a project's `.env` (or environment) is a shell command that is executed to get the key,
> exactly as `artisan vault:*` would do. Only run `config-vault` in repositories you trust.

A malformed `.env` stops the command with `The environment file is invalid!` and the parser message.

## Development

The CLI has its own `composer.json` (`kduma/config-vault-cli-src`, **not published**), `composer.lock` and `vendor/`: Laravel Zero ships its own
`Illuminate\Foundation` (`laravel-zero/foundation`), which collides with `laravel/framework` of the monorepo root, so the root
`composer.json` does not know this package. The core and the Laravel integration are installed from `../config-vault` and
`../laravel-config-vault` (path repositories with the same `versions` map as the root; `bin/release` keeps it in sync).

The path repositories use `"symlink": false`, so `vendor/kduma/*` is a **copy made at install time**, not a link to `packages/`. Reason: the PHAR
must contain real files (Box would otherwise follow symlinks out of the project, and the build copies the packages into a temporary tree anyway), and
the tests then run against the same layout as the built PHAR. Consequence: after changing `packages/config-vault` or `packages/laravel-config-vault`
run `composer reinstall 'kduma/*'` in `packages/config-vault-cli` (Composer 2.1 or newer; `composer update` does not refresh an unchanged path copy; fallback: `rm -rf vendor/kduma && composer install`) before running the CLI tests, otherwise they still use the old copy.

```bash
cd packages/config-vault-cli
composer install
vendor/bin/pest                        # runs ./config-vault in temporary projects
vendor/bin/phpstan analyse
php config-vault list
```

`config-vault --vault-dir` is read from `$_SERVER['argv']` in `bootstrap/app.php`, before the kernel bootstraps, because the Vault binding and the
location of the `.env` depend on it.

### The PHAR and the Composer package

```bash
PHP=php bin/build-cli-package 0.0.0-dev      # from the repository root; needs composer and curl, downloads Box 4.7.1 (sha256 pinned)
CONFIG_VAULT_PHAR=$PWD/build/composer-package/bin/config-vault vendor/bin/pest tests/Feature/PharTest.php   # in packages/config-vault-cli
```

`bin/build-cli-package [--box PATH] [--out DIR] [--worktree] VERSION` takes the sources from git: the committed state (`HEAD`) of `packages/config-vault`,
`packages/laravel-config-vault` and this package, so uncommitted changes are not built (a warning says so; `--worktree` also takes your uncommitted and untracked,
non-ignored files, for trying a build). It refuses to replace an `--out` directory that is not a package it staged earlier. The staged `composer.json` requires what the PHAR
itself enforces (read from the `.box/.requirements.php` that Box embeds). It installs the production dependencies in a temporary copy (your `vendor/` is untouched),
compiles `box.json` twice in two directories and fails unless both PHARs are byte-identical (no compression, no compactors, fixed timestamp
and alias, fixed umask), then writes the Composer package `kduma/config-vault-cli` (`composer.json`, `bin/config-vault`, `README.md`,
`LICENSE.md`) to `DIR` (default `build/composer-package`, gitignored) and its zip next to it (`DIR.zip`: the files at the archive root, fixed order
and timestamps, so it is reproducible too). The zip is what the release publishes (`sreg composer publish --archive`).
