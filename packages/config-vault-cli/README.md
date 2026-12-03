# Config Vault CLI

Standalone command line tool for the [config vault](../../README.md), for any project that has a `vault/` directory, with or without Laravel.
It is the superset of the Artisan commands of [`kduma/laravel-config-vault`](../laravel-config-vault/README.md): the day-to-day commands the plugin also has
(`set`, `comment`, `disable`, `enable`, `remove`, `show`, `export`, `check`), plus the authoring commands that do not belong in a production application
(`keys`, `access`, `yubikey`, `edit`, `tui`). It reads and writes the same vault files and accepts the same key sources, plus the age envelope.
It is a [Laravel Zero](https://laravel-zero.com) 13 application shipped as one PHAR (`config-vault`), and as self-contained native binaries that need no PHP ([Standalone binary](#standalone-binary-no-php)).

Requirements: PHP 8.5+ with `ext-sodium`, `ext-dom`, `ext-fileinfo`, `ext-filter`, `ext-iconv`, `ext-json`, `ext-pcre`, `ext-phar` and `ext-tokenizer`
(all of them are in a default PHP build; the Composer package declares exactly the ones the PHAR checks at startup, so `composer require` fails up front on a PHP without them).
These apply to the PHAR; the [standalone binary](#standalone-binary-no-php) needs no PHP at all.
The environment is read like artisan does: `{project}/.env` or `.env.{APP_ENV}` / `--env=NAME`, real environment variables win; a `.env` next to the PHAR is ignored,
and the cache files of a Laravel application (`APP_CONFIG_CACHE`, `APP_SERVICES_CACHE`, ...) are never read.

## Installation

The package `kduma/config-vault-cli` contains only the PHAR (`bin/config-vault`), nothing else, so it adds no dependencies to your project
(it installs next to Laravel, whatever its version). Packages are published to a
[Serverless Registry](https://opensource.duma.sh/systems/serverless-registry) and mirrored publicly: configure the Composer repository first
(no token is needed for the mirror), see [Consuming the packages](../../README.md#composer).

```bash
composer require --dev kduma/config-vault-cli      # per project: vendor/bin/config-vault
composer global require kduma/config-vault-cli     # for all projects: ~/.composer/vendor/bin (or ~/.config/composer/vendor/bin) on PATH
```

### Direct PHAR download

Download `config-vault.phar` and `SHA256SUMS` from the same CLI release. The public generic mirror serves both at
`https://oss-registry.duma.dev/generic/kduma%2Fconfig-vault-cli/<version>/<file>` for releases with the PHAR. You can also
download them from [GitHub Releases](https://github.com/kduma-OSS/LV-config-vault/releases). Verify the checksum before running
`php config-vault.phar --version`.

### Standalone binary (no PHP)

Native binaries for Linux (x86_64, aarch64), macOS (x86_64, arm64) and Windows (x86_64) need no PHP. Each one is PHP 8.5 (static-php-cli, `micro.sfx`) with the same
PHAR appended, so it behaves like the PHAR and `config-vault --version` reports the same version. They are the generic package `kduma/config-vault-cli`
(same version as the Composer package, tag `vX.Y.Z-config-vault-cli`). Each native file is labelled `os` and `arch` (the `uname -m` names; Windows is `x86_64`).
The package also includes `SHA256SUMS` and the platform-independent PHAR in releases that publish it.

| File | `os` | `arch` |
| --- | --- | --- |
| `config-vault-linux-x86_64` | `linux` | `x86_64` |
| `config-vault-linux-aarch64` | `linux` | `aarch64` |
| `config-vault-macos-x86_64` | `macos` | `x86_64` |
| `config-vault-macos-arm64` | `macos` | `arm64` |
| `config-vault-windows-x64.exe` | `windows` | `x86_64` |

The public mirror `https://oss-registry.duma.dev` serves them without a token. The latest version for a platform, chosen by its labels:

```bash
curl -fL "https://oss-registry.duma.dev/generic/kduma%2Fconfig-vault-cli/latest/-/download?label=os:linux&label=arch:x86_64" -o config-vault && chmod +x config-vault
```

`latest` serves stable versions only; to include pre-releases (`-beta.N`) add `&channel=prerelease` to the URL (a pre-release is also available by its exact version, below).
The answer redirects to a short-lived presigned URL (hence `-L`). A given version is `https://oss-registry.duma.dev/generic/kduma%2Fconfig-vault-cli/<version>/<file>`;
verify the download against `SHA256SUMS` of the same version:

```bash
curl -fL "https://oss-registry.duma.dev/generic/kduma%2Fconfig-vault-cli/<version>/SHA256SUMS" -o SHA256SUMS
sha256sum -c --ignore-missing SHA256SUMS
```

On Windows (PowerShell):

```powershell
Invoke-WebRequest -Uri "https://oss-registry.duma.dev/generic/kduma%2Fconfig-vault-cli/latest/-/download?label=os:windows&label=arch:x86_64" -OutFile config-vault.exe
```

From the registry itself (not the mirror) the same paths need a token with the `read` role (`-H "Authorization: Bearer <read-token>"`; `curl -L` does not send it on to the
presigned URL), or the [`sreg` CLI](https://github.com/kduma-OSS/serverless-registry-cli): `sreg generic get kduma/config-vault-cli latest --label os=linux --label arch=x86_64 --sole --out ./`
(`--login` signs in through the browser).

- The binary does not contain `age`. `age` (and `age-plugin-yubikey` for YubiKeys) are separate programs, found on `PATH`; see [The age envelope and identities.txt](#the-age-envelope-and-identitiestxt).
- macOS: a file downloaded by a browser is quarantined, and Gatekeeper refuses to run it: `xattr -d com.apple.quarantine config-vault`. Downloads with `curl` are not affected.
  The binaries are ad-hoc signed only, not notarized.

#### Windows

- No `tui`: the command refuses to start; use `edit`.
- The editor cannot show the browser PIN or touch prompt of an age plugin; the plugin's own prompt in the terminal is used.
- Ctrl+C does not clean up the temporary files of `edit`.
- Key commands (`VAULT_DECRYPTION_KEY_COMMAND` and the others) run through `cmd.exe`.
- There are no POSIX file modes: `identities.txt` relies on the ACL of the user's profile, not on `0600`.
- The user configuration is in `%APPDATA%\config-vault\`, used when neither `XDG_CONFIG_HOME` nor `HOME` is set.
- Started through a short (8.3) path, the binary runs as two processes: the outer one starts the inner one by the long path and waits. Killing only the outer PID leaves the inner one running.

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
config-vault comment dev APP_NAME "Application name"       # the shared description in every layer with the key; the values are not touched, no private key needed
config-vault comment dev APP_NAME "dev only" --layer=dev    # the layer note of one file (KEY=value # note) instead
config-vault remove dev STRIPE_SECRET

config-vault show dev                         # effective entries and the layer of each, secrets masked
config-vault show dev --reveal                # decrypts (needs the private key)

config-vault export dev --format=json         # decrypted, merged; dotenv (default) or json
config-vault export dev --only=VITE_ --output=.env.local   # to a 0600 file instead of stdout

config-vault check                            # consistency of all vault files, needs no private key (CI)
config-vault check production --decrypt       # also decrypts every entry (preflight before a deploy)

config-vault keys signing.key                 # generate the signing key (vault/signing.key, gitignored); prints the public key, never the private one
config-vault keys signing.key --wrap-age=age1yubikey1...   # keep it only as age-encrypted vault/signing.key.age (commit it)
config-vault keys signing.key --public        # print only the base64 public key (for VAULT_SIGNING_PUBLIC_KEYS)
config-vault sign dev                         # sign vault/dev.sig (a YubiKey may ask for a touch); --all signs every environment
config-vault verify dev                       # check vault/dev.sig against VAULT_SIGNING_PUBLIC_KEYS (CI; needs no private key)

config-vault edit --open                      # local web editor on 127.0.0.1 (stops after 15 idle minutes; --idle=MIN, --port=N);
                                              # --open uses a temporary local file, so the token never appears in process arguments
config-vault edit --reveal --key-ttl=5        # also allow revealing single secrets in the browser (needs the private key; a YubiKey PIN is asked in the browser)
config-vault yubikey setup                    # once per machine: save your YubiKey identity for reading age-wrapped keys and print your recipient (works outside a project)
config-vault yubikey status                   # identities file, stored identities, age/age-plugin-yubikey availability, environments (and the signing key) with an age-wrapped key
config-vault tui                              # full-screen terminal editor on the same model as the web editor (needs an interactive POSIX terminal)
config-vault tui --reveal --key-ttl=5         # also allow revealing single secrets (the key stays in memory 5 minutes after its last use; the YubiKey PIN of the age envelope is asked in the editor)
```

The editor sends an in-memory page key in the `X-Vault-Page` header alongside its session cookie on every API request, including CSV downloads. The idle timer resets on successful authenticated API requests. After refreshing the tab, restart `config-vault edit` and open the new URL.

| Command | Same as | Description |
| --- | --- | --- |
| `keys` | CLI only | Generate (or rotate) the key pair of an environment |
| `access` | CLI only | Named age recipients of an environment (`list`, `add`, `remove`, `init`, `sync`); every re-wrap shows the full list and asks (`--force` skips; refuses with `--no-interaction` otherwise) |
| `set` | `vault:set` | Set a value (encrypted unless `--plain`); `--comment=` sets, changes (empty: removes) or keeps the comment |
| `comment` | `vault:comment` | Set, change or remove the shared description of a variable in every layer that has it, or with `--layer=` the layer note of one file (the value is not touched, no private key needed) |
| `disable` / `enable` | `vault:disable` / `vault:enable` | Park or restore a layer assignment, including secrets. Accepts `env key`, with `--variant` for one variant or `--everywhere` for the named environment and its variants. Use `default` as the environment for the shared layer. |
| `remove` | `vault:remove` | Remove a value from a layer, with the comment lines directly above it |
| `show` | `vault:list` | List the effective entries, their layers and comments (`list` is the built-in command listing commands) |
| `export` | `vault:export` | Export the merged, decrypted vault |
| `check` | `vault:check` | Check consistency (and decryptability with `--decrypt`) |
| `tui` | CLI only | Full-screen terminal editor of the vault (matrix, edit, comment, add, sections, review and save); `--reveal` allows revealing single secrets, `--key-ttl=` sets how long the key stays in memory; needs an interactive POSIX terminal |
| `yubikey` | CLI only | `setup` saves the identities of your YubiKey (age-plugin-yubikey) into the identities file and prints your recipient, `status` shows what is set up; needs no vault or key |
| `sign` | CLI only | Sign the manifest of an environment (`vault/{env}.sig`) with the signing key; `--all` for every environment, `--force` to sign despite `check` problems |
| `verify` | `vault:verify` | Verify `vault/{env}.sig` against `VAULT_SIGNING_PUBLIC_KEYS` (or `--public-key=`), whatever `VAULT_SIGNATURE_MODE` says; needs no private key |
| `edit` | CLI only | Local web editor of the vault (`--open`, `--idle=`, `--port=`, `--reveal`, `--key-ttl=`); needs no private key and never shows secrets unless `--reveal` |

`keys`, `access`, `sign`, `yubikey`, `edit` and `tui` are CLI only: the Laravel package has no equivalent artisan command (the `vault:*` commands it removed are listed in the
[plugin README](../laravel-config-vault/README.md#authoring-with-the-cli)).

`config-vault help <command>` shows every argument and option, `config-vault --version` the version of the tool.

### Where the vault is

By default `./vault` of the working directory. `--vault-dir=PATH` (or `--vault-dir PATH`, relative to the working directory) selects another
vault, it works with every command. The **project directory** is the parent of the vault directory: its `.env` is read and
`export --output` refuses to write into its `public/` and `storage/app/public/`.

### Where the private key comes from

Same order as in Laravel (first match wins): `VAULT_DECRYPTION_KEY_{ENV}`, `VAULT_DECRYPTION_KEY_COMMAND_{ENV}`, `VAULT_DECRYPTION_KEY`,
`vault/{env}.decrypt.key`, then `vault/{env}.decrypt.key.age` read with your age identities from `~/.config/config-vault/identities.txt`
(`$XDG_CONFIG_HOME/config-vault/`, Windows `%APPDATA%\config-vault\`; a plain age identity file, for a YubiKey
`config-vault yubikey setup` fills it, or by hand `age-plugin-yubikey --identity >> ~/.config/config-vault/identities.txt` and `chmod 600`). The envelope may ask for a PIN or touch
once per command (nothing is cached on disk); `tui --reveal` and `edit --reveal` keep the key in memory until `--key-ttl` minutes (default 5) after its last use. The variables come from the real environment or from the `.env` of the project, read exactly like
`artisan` does (real environment variables win over `.env`, `.env.{APP_ENV}` is read too). `APP_ENV` and `VAULT_VARIANT` are the defaults
of `check --decrypt`.

> **Warning:** `VAULT_DECRYPTION_KEY_COMMAND_{ENV}` in a project's `.env` (or environment) is a shell command that is executed to get the key,
> exactly as `artisan vault:*` would do. Only run `config-vault` in repositories you trust.

The **signing key** (see [Signing](#signing)) has its own sources, first match wins: `VAULT_SIGNING_KEY` (the base64 seed), `VAULT_SIGNING_KEY_COMMAND`
(a command that prints it, run in the project directory; it may ask for a PIN or touch), `vault/signing.key` (gitignored), then `vault/signing.key.age` read with the same age identities.
Only `config-vault` ever holds it: servers and CI have only public keys. The seed is never printed or logged, and the stderr of a key command is redacted.

A malformed `.env` stops the command with `The environment file is invalid!` and the parser message.

## Key management

`config-vault keys ENV` generates the key pair of an environment. It creates `vault/` and `vault/.gitignore` when they are missing and writes
`{env}.public.key` (committed) and the private key:

- to `{env}.decrypt.key` (0600, git-ignored) by default, or
- with `--wrap-age` only encrypted to `{env}.decrypt.key.age` (needs the `age` binary; the file may be committed, it is useless without an age identity).
- The private key is printed only with `--wrap-age` (servers need the value) or `--show`.
- An empty `--wrap-age=` value (typically an unset shell variable) is an error and writes nothing; it never falls back to a plain `{env}.decrypt.key`.
- It refuses when `{env}.public.key` already exists (use `--rotate` or `--force`). `--rotate` re-encrypts every layer of the
  environment with a new key pair; `--force` overwrites the pair without rotating, so existing secrets become unreadable (the command asks first).
- `--rotate` needs the old key (resolved as usual, so the age envelope may ask for a PIN or touch). A parked ciphertext sealed to a different key ID also blocks rotation. Use `check` to locate its layer and restore or re-encrypt the value with the current key before retrying. Everything is computed in memory first, so an error before
  writing changes nothing. The writes then go in order: private key, layers, public key. The old private key is kept as `{env}.decrypt.key.bak` until the
  rotation succeeds. If a write fails midway, the command says how to recover (`git checkout -- vault/`, then restore the key from the `.bak` file).
- Rotation, `--rewrap`, `access` and the editor's save take the same exclusive lock on `vault/.vault-lock` (git-ignored, never deleted), so two writers never interleave.

### Rotation order

Rotation runs locally, on a machine that still has the old key available:

```bash
config-vault keys production --rotate --wrap-age=age1... --wrap-age=age1...
```

For an environment managed by `config-vault access` leave out `--wrap-age`: the recipients come from `vault/{env}.recipients.json`, you see the list and confirm it, and the hash in the manifest is updated.

Order matters:

1. Rotate, verify with `config-vault show production --reveal` (the CLI reads a new `{env}.decrypt.key.age` with your identities, so no other key source is needed), commit the changed `vault/` files.
2. Merge or rebase branches that add secrets onto the rotated branch and run `config-vault check` (it detects ciphertexts of the old key).
3. Pause auto-deploy, **first** set the new private key on the servers (old cached config keeps working), **then** deploy the rotated commit.
   The reverse order leaves a server with the new vault and the old key.

### Re-wrapping without rotating (`--rewrap`)

`config-vault keys production --rewrap --wrap-age=age1yubikey1... --wrap-age=age1backup...` re-encrypts the **current** private key for a complete recipient set into
`{env}.decrypt.key.age`, without rotating: the key pair, the secrets and the servers' `VAULT_DECRYPTION_KEY` stay as they are, and the key is not printed.
It resolves the key through the usual sources (a YubiKey may ask for a PIN or touch). It needs at least one non-empty `--wrap-age` and cannot be combined with
`--rotate`, `--force` or `--show`. A plain `{env}.decrypt.key` is kept (the command warns about it).

- Add a second YubiKey (backup): rewrap with all recipients (`--wrap-age` repeated; the recipient of each key comes from `age-plugin-yubikey --list`).
- Remove one: rewrap without it. This does not revoke it, the old `.age` file stays in git history: after a loss or compromise, rotate (`--rotate`).
- Several identity files can be concatenated for `age -d -i` (one per YubiKey).

### The signing key (`keys signing.key`)

`signing.key` stands in for an environment name (an environment cannot contain a dot, so it never collides with one, not even an environment called `signing`).
`config-vault keys signing.key` generates an Ed25519 signing key:

- `vault/.gitignore` gets the `signing.key` pattern first, then `vault/signing.key` is written (0600, base64 of the 32-byte seed). The command prints the **public** key and its key id, never the private one: `--show` is refused.
- With `--wrap-age=age1...` (repeatable) the seed is stored only as `vault/signing.key.age` (commit it). Like for an environment, the recipients are not listed anywhere until you run
  `config-vault access init signing.key name=age1...`.
- It refuses to overwrite an existing `signing.key` or `signing.key.age` without `--force`, which asks first. `--force` with an existing envelope needs `--wrap-age` again.
- `--rewrap --wrap-age=...` re-encrypts the current seed for a new recipient set (the key itself does not change), `--public` prints only the base64 public key and a newline on stdout (`VAULT_SIGNING_PUBLIC_KEYS="$(config-vault keys signing.key --public)"`; anything else it says goes to stderr).
- `--rotate` is refused: nothing is encrypted with the signing key. To replace it, in this order (the old public key leaves the anchor **last**, otherwise enforcing servers reject the release that is live in between):
  1. `keys signing.key --force` (with `--wrap-age` again for a wrapped key); `keys signing.key --public` prints the new public key.
  2. Add the new public key to `VAULT_SIGNING_PUBLIC_KEYS` **next to the old one** and deploy that setting.
  3. `config-vault sign --all`, commit the `vault/*.sig` files (and, for a wrapped key, `signing.key.age`, `signing.key.recipients.json` and `signing.key.recipients.signature`) and deploy the release everywhere.
  4. Only when every server runs the re-signed release, remove the old public key from `VAULT_SIGNING_PUBLIC_KEYS`.

  If `VAULT_SIGNING_KEY` or `VAULT_SIGNING_KEY_COMMAND` is set, it takes precedence over the key on disk: after `--force` the command warns, and `sign` would still sign with the old key until you unset it or point it at the new one.
  To revoke a **compromised** key immediately, remove its public key from `VAULT_SIGNING_PUBLIC_KEYS` first: servers in `enforce` mode then refuse to boot until a release signed with the new key is deployed, so expect downtime. Removing a recipient from `signing.key.age` does not revoke anything: the old file stays in git history.
- Two copies of a key (a plain `signing.key` next to `signing.key.age`) are compared by their full public keys. A re-wrap refuses to overwrite the envelope when it cannot read it here to confirm that the plain copy is the same key: set up the age identity, or delete the stale copy deliberately.
- Two processes that start the same change cannot both win: the key files are checked again under the lock and a change made in between aborts the command with nothing written (run it again). The files of one change (envelope, manifest, recipients signature, plain key) are written together and put back when one of them cannot be written.

## Named recipients

An environment can name the age recipients that can read its `{env}.decrypt.key.age`. They are listed in the committed `vault/{env}.recipients.json`
(its format is described in the [core package](../config-vault/README.md); the hash in it is the sha256 of the `.age` file), so "add a backup token" does not mean
recalling the list from memory. The key pair, the secrets and the servers' `VAULT_DECRYPTION_KEY` never change.

| Action | Does |
| --- | --- |
| `access list {env}` | Names and recipients; warns when the hash does not match the envelope. Needs no key. |
| `access add {env} {name} {recipient}` | Adds a recipient. |
| `access remove {env} {name}` | Removes one (refuses the last; warns when one is left: no backup). Does not revoke it, see below. |
| `access init {env} {name=recipient}...` | Starts managing an environment. With an existing envelope (or a plain `.decrypt.key`, which is kept) it wraps the current key for the list; without a key pair it generates one and prints the private key once like `keys --wrap-age`. Refuses when a manifest exists. |
| `access sync {env}` | Re-wraps for exactly the manifest's list (repair after an interrupted write or a merge conflict). |

```bash
config-vault access init production krystian=age1yubikey1... krystian-backup=age1...   # migrate an existing envelope
config-vault access add production ci-bot age1...
config-vault access remove production krystian-backup
```

Every operation that re-wraps (`add`, `remove`, `init`, `sync`, and `keys --rotate` or `--rewrap` of a managed environment) prints the **complete resulting list**
(name and recipient) and asks for confirmation; `--force` skips the question. With `--no-interaction` and no `--force` it refuses, and declining writes nothing.
`add`, `remove`, `sync` and `keys` also say that the list comes from the manifest as it is in the working tree, and inside a git repository every entry that differs
from the manifest in `HEAD` is marked (`NEW`, `CHANGED ... (was ...)` for another recipient under an existing name, `REMOVED`).

Before any re-wrap the CLI checks the manifest against the envelope (the problems `config-vault check` reports: hash mismatch, a different number of recipient
stanzas than listed). While such a problem exists, `add`, `remove` and `keys --rotate`/`--force` refuse outright (the list may contain someone you did not add:
review `git diff` / `git log -p` of the manifest). Only an interactive `access sync` (or `keys --rewrap`) can re-wrap then: it prints the problem and asks a question
that names it; `--force` and `--no-interaction` do not apply to it. If the manifest changes while you are confirming, the command aborts without writing. The current key
is resolved as usual (the age envelope may ask for a PIN or touch), age runs first and a failure changes nothing; then the envelope is written, then the manifest,
under the vault lock. If that is interrupted (or a merge mixes two branches) `config-vault check` reports a hash mismatch; `config-vault access sync` repairs it.

`keys` of a managed environment takes its recipients from the manifest (`--rotate` and `--force` need no `--wrap-age`); an explicit `--wrap-age` is accepted only when
it equals the manifest set. Under `--no-interaction` a managed `keys` run refuses ("run it interactively") and writes nothing. Environments without a manifest behave
as described in [Key management](#key-management).

Removing a recipient does not revoke it: the old envelope stays in git history. After a loss or compromise rotate the key (`keys --rotate`).

The same actions work for the signing key: `access list|add|remove|init|sync signing.key ...` manages `vault/signing.key.recipients.json` and `vault/signing.key.age`, with the same confirmations
and checks (messages say "the signing key"). `init` wraps an existing `signing.key`/`signing.key.age`, or generates the key when there is none. The seed is read from the
stored key before the lock is taken: a re-wrap (`access`, `keys signing.key --rewrap`) reads only `vault/signing.key.age` (else `vault/signing.key`), **never** `VAULT_SIGNING_KEY` or
`VAULT_SIGNING_KEY_COMMAND`, so it cannot swap the key inside the envelope; it prints the key id it re-wraps, and refuses when both files exist and hold different keys.

`vault/signing.key.recipients.json` is not covered by any signature of the vault, so two safeguards protect it:

- **`--force` is ignored for `signing.key`.** The complete list is always shown and confirmed; without a terminal the command refuses.
- **The list is signed by the signing key itself.** Every write by `access`/`keys` also writes `vault/signing.key.recipients.signature` (a detached Ed25519 signature, base64, over
  `"config-vault-signing-recipients\0v1\0"` and the manifest with CRLF normalised; commit it). The next re-wrap verifies it with the stored key before trusting the list. When it is
  missing or does not verify, a loud warning says the list was changed by someone without the signing key, and a stronger question (default no) must be answered. `access list signing.key`
  also verifies it against `VAULT_SIGNING_PUBLIC_KEYS` when that is set. (The file is not named `*.sig` because `check` reads every `vault/*.sig` as `{env}.sig`.)

After a loss of a recipient, replace the key (see above) instead of only removing it.

## Signing

Sealed boxes give confidentiality, not authenticity: anyone who can push to the repository can write a valid ciphertext or swap a value. A **signed manifest** (`vault/{env}.sig`,
Ed25519, see the [Laravel package](../laravel-config-vault/README.md#signed-vaults) for the format and the `VAULT_SIGNATURE_MODE` modes `off`, `warn` and `enforce`) detects that
before the vault is loaded. The private key stays with the person who signs (best on a YubiKey, through age), servers and CI hold only the public key.

```bash
config-vault keys signing.key --wrap-age=age1yubikey1...   # once: the signing key, only as age-encrypted vault/signing.key.age
config-vault access init signing.key me=age1yubikey1... backup=age1...   # (optional) name who can read it
config-vault keys signing.key --public                      # the public key: set it as VAULT_SIGNING_PUBLIC_KEYS on the servers and as a GitHub variable

config-vault set dev APP_NAME MyApp --plain                 # a change makes vault/dev.sig stale (the command says so)
git diff vault/                                             # review: signing says "this is what I meant to deploy"
config-vault sign dev                                       # touch the YubiKey; commit vault/dev.sig with the change
```

In CI run `config-vault verify` (or `php artisan vault:verify`) with `VAULT_SIGNING_PUBLIC_KEYS` set; servers set `VAULT_SIGNATURE_MODE=enforce` and the same variable.

`config-vault sign {env}` or `sign --all`:

- prints the current state of each environment first: with `VAULT_SIGNING_PUBLIC_KEYS` set here it verifies (`valid`, `stale`, `untrusted`...), otherwise it says "unverified" and judges from the files only
  (a `.sig` hash can be forged, so it is never called "signed" without verification);
- resolves the signing key once (an announced PIN or touch), takes the vault lock and refuses environments for which `config-vault check` reports problems unless `--force`;
- prints `Signed dev as ab12cd34`, or `dev: already signed by ab12cd34` (the file is not rewritten; signatures are deterministic), and `dropped N signature(s) made for an older state` when the vault changed since;
- warns when `VAULT_SIGNING_PUBLIC_KEYS` is set here and does not contain the key that signed, and ends with the files to commit (`Commit vault/dev.sig`). The key is forgotten at the end.

What goes stale: any change of a layer value, `config.json`, `{env}.public.key` or `{env}.recipients.json`, and disabling or enabling a definition (`disable`, `enable`: a disabled `#~` definition is not loaded, so it is not signed, and restoring one loads it). What does not: comments and the vault layout (sections, groups, headings, separators, descriptions, notes, the position of a variable). `set`, `remove`, `disable`, `enable`, `keys` (rotate, force, rewrap) and `access` on an
environment tell you when its signature no longer matches. Changing the signing key itself (`keys signing.key`, `access ... signing.key`) stales nothing.

## YubiKey

`config-vault yubikey setup` saves the identities of your YubiKey into your identities file, see [The age envelope and identities.txt](#the-age-envelope-and-identitiestxt).
It is a per-user command: it needs no vault, no key and no environment (it works outside a project too).

- `setup` (default) needs the `age` and `age-plugin-yubikey` binaries (it prints install links when one is missing) and asks the plugin (`age-plugin-yubikey --identity`)
  for the identities on the connected YubiKeys. A multiselect lets you choose which to save (those already in the file are marked and adding them again changes nothing).
  They are appended to `identities.txt` as `# name: yubikey-<serial>-slot<slot>`, `# recipient: age1yubikey1...` and the `AGE-PLUGIN-YUBIKEY-1...` line, existing entries
  untouched (the file is created with mode 0600).
  Then it prints the path of the file and your recipient(s) `age1yubikey1...` (public): send them to the vault admin, who grants access per environment with
  `config-vault access add <env> yubikey-<serial>-slot<slot> age1yubikey1...` (one line per saved recipient). Environments without `vault/{env}.recipients.json`
  are re-wrapped with `config-vault keys <env> --rewrap --wrap-age=<every recipient>` (the complete set).
  When the token holds no age identity, it offers to run the plugin's own setup wizard (needs a terminal), then detects again.
  Ctrl+C or an empty selection saves nothing.
- With `--no-interaction` nothing is asked: the command saves the only identity found, or the one `--serial` / `--slot` narrow it down to (`--slot` is 1 to 20);
  zero or several matches are an error (the message lists them).
- `status` never touches the token and never runs `age-plugin-yubikey`: it prints the identities file (path, existence, a warning when its mode is looser than 0600 on POSIX),
  the stored identities (name, recipient when known, kind: YubiKey / age X25519 / other plugin; identity lines are never printed), whether `age` and `age-plugin-yubikey`
  are on `PATH` (with a warning when a plugin identity is stored but the plugin is missing: age then fails instead of trying your other identities) and the
  environments of the vault that have a `{env}.decrypt.key.age`. For each of those it says whether the environment is managed (has a `vault/{env}.recipients.json`) and
  whether one of your stored identities is listed in it (`production: managed, you are listed as "krystian"`, `managed, none of your identities is listed (only those
  with a known recipient are compared)`, `no recipients manifest`, or `invalid recipients manifest (run config-vault check)`). The manifest is read only; the envelope is never opened.

Setting it up by hand (same result as `yubikey setup`):

```bash
mkdir -p ~/.config/config-vault
age-plugin-yubikey --identity >> ~/.config/config-vault/identities.txt
chmod 600 ~/.config/config-vault/identities.txt
```

`age` tries the identities in file order; an `AGE-PLUGIN-YUBIKEY-1...` line needs `age-plugin-yubikey` installed even when another identity would match.
On macOS without a usable `LANG`, age-plugin-yubikey 0.5 crashes on a system locale with a region override; the CLI sets `LANG=en_US.UTF-8` for age and the plugin in that case.
Plain `age-keygen` identities work too (no hardware needed). Keep at least two recipients (a second YubiKey or an offline age key).

## The age envelope and identities.txt

`vault/{env}.decrypt.key.age` holds the private key of the environment, encrypted for [age](https://github.com/FiloSottile/age) recipients (typically a YubiKey).
Creating it needs the `age` binary (`keys --wrap-age`, `access`, `keys --rewrap`). **Reading it is done by the CLI only**, with your age identities:

- `identities.txt` lives in `$XDG_CONFIG_HOME/config-vault/`, else `~/.config/config-vault/`, else (Windows) `%APPDATA%\config-vault\`. Empty variables count as unset.
- It is a plain age identity file, each identity optionally preceded by `# name: ...` and `# recipient: ...` comments. `config-vault yubikey setup` appends to it
  (without duplicates, mode 0600); you can also edit it by hand.
- A source earlier in the [key order](#where-the-private-key-comes-from) (variable, key command, `VAULT_DECRYPTION_KEY`, `vault/{env}.decrypt.key`) that provides the key
  means the envelope is not touched.
- Every command that needs the private key reads the envelope this way: `show --reveal`, `export`, `check --decrypt`, `keys --rotate` and `keys --rewrap`, `access`
  (it re-wraps the key), and the reveal of `edit --reveal` and `tui --reveal`.
- Every such command is a new process, so it asks for the PIN and the touch again; the key is not cached on disk. For many reads use `tui --reveal` or `edit --reveal`
  (one resolution, kept in memory until `--key-ttl` minutes after the last reveal).

**The Laravel application never uses the envelope.** Neither the application boot nor `php artisan vault:*` discover or read it, so the envelope never makes `artisan serve`, php-fpm,
queue workers or `migrate` wait for a PIN or a touch. `vault:list --reveal`, `vault:export` and `vault:check --decrypt` need one of the other key sources, for example a key command
in a local `.env` (never committed):

```dotenv
VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION="age -d -i ~/.config/age/yubikey-identity.txt vault/production.decrypt.key.age"
```

Such a key command also runs at boot whenever an encrypted value is loaded, and with a YubiKey it blocks until the PIN or touch is given: keep it to developer machines, never unattended servers, queue workers or CI.

`gpg -d vault/production.decrypt.key.gpg`, `op read 'op://Vault/production/private-key'` and `security find-generic-password -s my-vault-production -w` work the same way.
The key command runs in the background in the web editor, which asks for the PIN and the touch in the browser; other commands keep asking in the terminal (`tui` leaves its screen for it).

## Web editor

`config-vault edit` starts a local web editor for the vault: a spreadsheet of names × layers (`default`, then each environment and its variants) with preview, diff
and save. It prints a one-time URL (`http://127.0.0.1:<port>/?token=...`) and needs no private key. Secrets are write-only by default: no plaintext and no
private key is sent to the browser.

- It listens on `127.0.0.1` only. `--open` also opens the URL in the browser (`open`, `xdg-open` or `start`; if that fails you get a hint). It opens a temporary local
  launcher file (private directory, mode 0600, removed when the editor stops) that redirects to the URL, so the one-time token never appears in process arguments.
- `--idle` is the number of minutes (1 to 1440) without a successful authenticated API request after which it stops (the open page pings the server while changes are
  queued). `--port` is a fixed port (0 = random). Stop it with the Quit button, Ctrl+C or by waiting. It refuses to start without a vault.
- `--reveal` allows revealing single secrets one at a time in the browser. It needs the private key, found like everywhere else, including key commands, which run in the
  background (see [below](#key-commands-pin-and-yubikey-in-the-browser)); it prints a warning when on. `--key-ttl` is the number of minutes the key stays in memory after the
  last reveal (1 to 1440, default 5).
- Signing is on by default: after a save the editor offers to sign what the save made unsigned (see [Signing in the web editor](#signing-in-the-web-editor)). `--no-sign` switches it off.
- The editor sends an in-memory page key in the `X-Vault-Page` header alongside its session cookie on every API request, including CSV downloads. After refreshing the tab,
  restart `config-vault edit` and open the new URL.

Each cell can carry a **layer note**: the inline comment of its entry line (`KEY=value # note`), one line of public text that belongs to that layer only. Notes are shown
under the value of each cell (inherited cells show the note of the layer they come from). The **Edit layer note** action of a cell edits it (one line of up to 500 characters; the ☰ marker and **Show comments** display it); a new variable or a cell without its
own value can take a layer note with its value. A layer note is public text: it is never encrypted. The **description** of a variable (the comment block directly above its entry,
up to 20 lines) is shared and kept identical in every layer. It is edited in a textarea (Enter adds a line, Ctrl/Cmd+Enter saves, Escape cancels) in the Structure view and the Variables
row actions; the matrix shows its first line with an ellipsis and the whole text as a tooltip, Structure shows it whole as plain text. The limits are those of the server (`CommentText`: 20 lines,
500 characters per line, 2000 in total; no banner-like or header-like lines, no `KEY=value` line in a description); a text over a limit is refused in the field with a message.

**Notes of sections and subsections** are Markdown text of up to 20 lines, written under the header (banner) in every layer file that has that header and in `default.env`.
In **Structure** every section and subsection row shows its note (rendered; collapsed to its first line with **more** / **less** when longer) and offers **Edit note** (the button and the row menu).
The textarea saves with Ctrl/Cmd+Enter, Escape cancels, and the edit is queued as one change (`Note of Storage / Images changed`). In **Variables** the note appears in the group heading, collapsed to
one muted line (the rows of the matrix do not move), with **more** to read it whole and **Edit note** to continue in Structure. The Markdown subset is: paragraphs separated by a blank line (line breaks inside a
paragraph are spaces), `**bold**`, `*italic*` or `_italic_`, `` `code` ``, `-` / `*` bullet lists, `1.` numbered lists and `[text](link)` for web (`http`, `https`) and `mailto` links only (opened in a new tab with
`rel="noreferrer noopener"`). Everything else, including HTML and links with another scheme such as `javascript:`, is shown as the plain text it is: the page builds the note from DOM nodes and never from markup.

**The structure lives in the layer files.** There is no separate layout file: sections, subsections, their notes, the order of the keys and the descriptions are read from the
headers (banners) and comments of `default.env` and the environment files, merged as described in the core package ("Structure in layer files"). Saving a structure change (a
move, a rename, a description) rewrites the structure into **every** layer file, leaving the values and the entry lines untouched; a layer file only contains the groups where it
has keys, `default.env` always carries the whole skeleton. Differences between layers (a key in different groups, a different description or order) are warnings (`matrix.layout.drift`), never errors. The structure is read-only (and says why) when a layer file cannot be rewritten: a symbolic link, a duplicate key, a value that spans several lines.

The section tabs follow the structure. The matrix shows group names as plain headings: sections and subsections are arranged in the **Structure** view (the **Layout…** menu adds a section and opens the advanced file headers). A variable's row actions in the matrix offer **Move to…** for that one variable, **Show in structure**, the value actions (**Discard draft**, **Remove everywhere**, enable or disable everywhere) and the **Edit description** action.

**Adding variables.** Every section and subsection heading in Variables has an **Add variable** button (its accessible name includes the group, for example `Add variable to Mail / Delivery`; it is hidden while a filter is active or the layout is read-only). It opens a one-line field in a new row at the end of that group, where the key will appear (for a section, after its last subsection); Enter creates the row, Escape cancels and returns to the button, and an invalid or duplicate name keeps the field open. The focus lands in the first visible editable layer cell of the new row. The toolbar's **Add variable** opens a compact dialog with `Variable name` and `Layout group` (the group list also offers `New section…`). It starts in the current tab's section (`All` means Unassigned), or, in Structure, in the group of the focused row; after you submit it switches to Variables, shows the row and focuses the same cell. A new variable is a draft: its assignment to a group is saved only together with its first value, so a draft without a value changes nothing on disk and **Discard draft** removes it with its assignment. A value saved without any structure change goes to its canonical slot in its layer file (after the nearest preceding key or heading of its group that the file has, else at the start of the group, whose banner and note are created when the file lacks it) with the shared description copied above it; when the key belongs under a heading the file lacks, the heading is written first with its note (a separator is not written for a new key; the next structure save places it). Search matches variable names and saved descriptions. On narrow screens the description appears under the name.

**Headings and separators.** Inside a section or subsection the keys can be divided by headings (a one-line banner, optionally with a note) and separators (a lone full `#` line); see the core package for how they look in the layer files. In **Variables** a heading is a light row inside its group (its name in small caps and the first line of its note, muted, with **more** / **less**) and a separator a thin spacer row; both are hidden while a filter is active, and the density of the matrix does not change (a heading row is not taller than a variable row). In **Structure** a heading is a labelled divider at the level of the keys (name, the first line of its note, a thin rule), the keys of its run are indented a little, and a separator is a thin rule; both are tree items for the keyboard (↑ ↓, Home, End) and have no checkbox. **Find in structure** matches heading names and heading notes. When the layout is writable: the menu of a group row has **Add heading** (an inline field; the heading is added at the end of the group's own keys, before its subsections) and **Add separator**; the menu of a key row has **Insert heading above** and **Insert separator above**; the menu of a heading has **Rename**, **Add note** / **Edit note** (the same Markdown editor as a group note), **Move to…** and **Remove heading** (its keys stay and join the run above), the menu of a separator **Move to…** and **Remove separator**. A heading name is single-line, at most 200 bytes, without `==`, and unique in its group; a note follows the limits of group notes; the page checks this before queuing and the server stays the judge. A **heading moves together with its run**, like a section does: dragging its row (the whole block shows the dragging style, the drag label reads `<name> + 5 variables`) or **Move to…** (or `M`) moves the heading and its keys in order as one queue entry and one Undo (`Move heading <name> (5 variables)`; **Preview** lists the heading and its keys). A heading block only lands at a run boundary, so it never takes someone else's keys: before a heading, a separator or a subsection, or at the end of a group's own variables; a drop inside a run (or among the first keys of a group, which have no heading) snaps to the end of that run, and the drop line is drawn where the block will land (**Move to…** offers only these places). A heading can be moved into another group unless that group already has one with its name; inside a section they always stay before its subsections. If a key of its run was moved or added on disk in the meantime, the queued move is skipped after a reload with a message that names the key. Separators move alone, by dragging their row or **Move to…**, and may be dropped anywhere between keys (that ends the run above); a key dropped on the lower half of a heading row becomes the first key of its run, and a key dropped on the upper half lands at the end of the run above. A group dropped *as a heading* snaps in the same way, so the new heading takes only its own variables. In a heading or separator row the note link and the **⋯** menu follow the label (the thin rule fills the rest of the row). The queue shows them as `Add heading <name>`, `Add separator`, `Rename heading <name>`, `Note of heading <name> changed`, `Remove heading <name>` and `Move heading <name>`, and **Preview** lists each with its place. A save writes a heading and its note into every layer that has a key of its run, `default.env` carries all of them, and a separator is written as a lone line of 60 `#` after a blank line; a layer that has none of the keys of a run gets neither its heading nor its note.

The **Variables | Structure** switch in the toolbar changes the view of the same session: the queue, Preview and Save are shared, and switching never resets the filters, drafts, visible layers or queued changes. **Variables** is the matrix. **Structure** is a tree of the layout (sections, subsections, variables with their descriptions, then **Unassigned** when some variables have no group) in the order of the layer files; it reflects queued layout edits and new draft variables. It starts collapsed and remembers what you expanded until the page is closed, also across a save that renames groups. The matrix-only controls (filters, **Show comments**, section tabs) are hidden there. Use ↑ ↓ to move, → to expand or enter a group, ← to collapse or go to the parent, Home and End to jump, Enter or Space to expand or collapse. A read-only structure still shows the tree and says why in the toolbar.

- **Show in structure** (in a variable's row actions) opens the tree at that variable with its groups expanded. Switching back to Variables focuses the same variable and layer, with the same scroll position; if the variable was moved to a section the current tab hides, the tab follows it.
- **Find in structure** searches group names, variable names and descriptions without case and without filtering the tree. The status shows `N of M`; the current match is highlighted and its groups expanded. Enter and Shift+Enter go to the next and previous match (wrapping around), Escape closes the search and focuses the current match. It does not touch the Variables filter.
- **Selecting.** Each variable row has a checkbox (`Select NAME`); Space on the checkbox or on a focused variable toggles it. The selection survives find, switching views and every re-render, drops variables that disappear, and is summarised in the toolbar (`3 selected`, **Clear selection**, **Move to…**).
- **Moving by drag and drop.** Drag a selected variable to move the whole selection, an unselected one to move only itself (the drag label shows `3 variables`). A line between rows shows where it lands (upper half of a row = before it, lower half = after it); a group header highlights to say "at the end of this group", and a collapsed group opens after the pointer rests on it for 600 ms. The tree scrolls near its edges, Escape cancels, and a drop that changes nothing queues nothing. Section and subsection headers are dragged the same way, see **Changing the level of a group** below.
- **Changing the level of a group.** Dragging a section, a subsection or a heading can change its level; the pointer decides, and a small hint next to the drop indicator says what the drop makes (`as section`, `as subsection`, `as heading`). The edges of a section header (and the line between sections) are a place among the sections: a subsection or heading dropped there becomes a **section**. The middle of a section header, or the line between its subsections, makes a section or heading a **subsection** there (a subsection dropped there moves across, its level stays). The middle of a subsection header, or a line between rows inside a subsection or among a section's own variables, makes a section or subsection a **heading** at that place; a heading dropped on a subsection header or among rows only moves (with its run) as before. A group that becomes a heading snaps to a run boundary, see the headings paragraph. Rules: a section or subsection that becomes a *subsection* keeps its note and its variables; a section's former subsections become headings (with their notes) inside it, each followed by that subsection's variables, and a subsection's own headings and separators stay in order. A group that becomes a *heading* is followed by its variables, nested groups and headings are flattened to sibling headings in order, and the heading never lands inside a run, so it takes none of the variables after the drop position. A heading that becomes a subsection or section takes its *run* (the variables up to the next heading, separator or the end of the group) and its note. A section's own items stay before its subsections. A name that would not be unique among the new siblings (a section, a subsection, a heading) blocks the drop with a message that names it. Each change is one queue entry and one Undo (`Make Billing a subsection of Payments`, `Make Refunds a section`, `Make Gateway a heading in Billing / Invoices`, `Move Refunds to Payments`); **Preview** says what becomes of the subsections, and the Variables matrix and tabs follow the projected structure. Keyboard: the menu of a section or subsection has **Move to…** (destinations `Top level (section)`, `<section> (as subsection)`, `<section> / <subsection> (as heading)` and a position), **Make section** (subsections), **Make subsection of…** (sections) and **Make heading in…**; the menu of a heading has **Make section** and **Make subsection of…** next to its plain **Move to…**; **M** on a group row opens **Move to…**. **Make section** puts the group right after the section it came from.
- **Move to…** (toolbar, a variable's `⋯` menu, or **M** on a focused variable) moves the selection (or the focused variable) with a destination group and a position (`Before NAME` or `At the end`): the keyboard path of drag and drop. **Shift+F10** or the Menu key opens the actions of the focused row.
- **One batch, one change.** However many variables are moved at once, the queue gets one entry (`Move 3 variables to Billing / Gateway`), one Undo and one line in the preview (`Move 3 variables → Billing / Gateway (before WEBHOOK_URL): API_URL (from Payments / Stripe), NEW_FLAG (new)`). Undo removes just that entry; later edits stay (a move that was placed before a moved variable falls back to the next neighbour). A new variable moved together with others is saved with the layout only once it has a value.
- **Groups.** **Add section** is in the toolbar; a group's `⋯` menu has **Rename**, **Add subsection** (sections only), **Remove empty group**, **Move up** and **Move down**. A read-only structure shows no checkboxes, drag handles or edit actions, only the tree, find and the reason.
- **After a conflict.** Reloading replays the queued structure changes on the structure now on disk. A batch is replayed whole or skipped whole; a skipped batch is listed under the toolbar (and in the next preview) with the variable or group that no longer matches, until you dismiss it.

**Ordering rule.** A section's own variables come before its subsections (the env format cannot express anything else). A variable moved or added into a section lands among those variables, before its first subsection:
dropping on the section header means the end of the section's own variables, a drop line after the last row of a subsection means the end of that subsection, and the **Add variable** field of a section heading is shown after the section's own variables.

**Every variable in `default.env`.** `default.env` lists every variable: a variable it has no value for is written there as a placeholder line `# KEY=` (with the shared description above it, in its canonical slot), so variables defined only in sublayers keep their order. The loader ignores it. In the matrix such a default cell is *missing* (not disabled, never offered as a commented definition), and a variable that has a placeholder and no value anywhere is a row with all cells missing; **Remove everywhere** on it asks to remove it from the layout, which removes the placeholder. Value saves keep this up without a structure operation: setting a value in `default.env` replaces the placeholder in place (the description stays); removing the default value of a variable that is still defined in another layer turns it back into a placeholder in place; a **new** variable whose first value goes to another layer gets its placeholder in `default.env` in its canonical slot; removing the last definition of a variable in every layer (**Remove everywhere**) removes its placeholder, also when the same save carries a layout (the variable then leaves the document). Because these saves touch `default.env`, the request must carry its etag: the web editor and the TUI send it with every `set`, `remove` and `remove-disabled` (a missing etag is a 422, a stale one a 409). A vault older than this rule shows the drift `KEY is missing from default.env`; **Synchronise all layers** is the one-off migration (nothing is written when a file is only read). A vault without a `default.env` is left alone by value saves.

**Drift and import panel.** When the layers disagree (`matrix.layout.drift`) or some legacy inline comments could become descriptions (`matrix.layout.inlineCandidates`), Structure shows a compact collapsible panel above the tree
(hidden when there is nothing to report). It lists the warnings and offers **Synchronise all layers**, which queues a structure save of the structure shown (even with no other edit) so that every layer file is rewritten in the same
order, with the same headers, notes and descriptions; the values do not change. If a key has the same inline comment (`KEY=value # text`) in every layer that has one and no description yet, **Import N inline comments as descriptions**
queues one change (`Import 12 descriptions`, one Undo) that moves each comment above its key as the shared description in every layer and drops the identical inline copies; a different inline comment in some layer stays a layer note. The list
of keys is in the panel. Variables that belong to no group cannot take a description: put them in a group first.

A structure edit is saved into every layer file and the preview lists each file that changes (a line above the diffs names them). Value edits alone never move an existing key. After a conflict, reload and review the queued changes again. The editor reports edits whose targets or original fields changed. Physical layer headers remain available through the advanced file-header menu.

A parked value appears alongside the effective inherited, missing or active value. Use the selected layer’s conversion action for a regular `# KEY=value` comment. Conversion candidates appear in the layer picker and become matrix and CSV rows after conversion if the key has no other definition. Layer actions enable, disable or remove the parked assignment, convert a commented assignment, or set a literal `null`. The disabled filter includes rows whose only definitions are parked.

### Matrix model

The editor and the TUI share one model (the matrix, `App\Matrix\VaultMatrix` in the CLI sources), built without any private key: names × layers.
Inheritance is `{env}.{variant}` -> `{env}` -> `default`. Only plain values are exposed; encrypted cells carry `kid` and fingerprint only, so the model cannot leak a
secret. A plain value that is not valid UTF-8 is shown read-only and the editor refuses (422) to set or remove such a key, so its bytes are never overwritten through
the editor. A layer that cannot be read is a column with `editable = false` and a `reason`, and contributes no values.

### Security model

- Listens on `127.0.0.1` only (never `0.0.0.0` or `::`), one process, `Connection: close`, at most 16 connections.
- The `Host` header must be exactly `127.0.0.1:<port>` or `localhost:<port>` (421 otherwise: DNS rebinding). A present `Origin` must equal `http://<Host>` (403 otherwise; `null` too).
- The start URL carries a one-time token (32 random bytes). `GET /?token=...` exchanges it for an `HttpOnly; SameSite=Strict` session cookie and invalidates it; the answer is the editor page itself (200) rather than a redirect, because browsers withhold `SameSite=Strict` cookies from a redirect that follows a cross-site navigation (e.g. the `--open` launcher file), and the page removes the token from the address bar. A wrong or used token gets 403 (a redirect to `/` if the browser already has the session).
  Subsequent requests for the editor page, JavaScript and stylesheet require the session cookie (401 if missing or invalid).
- Only the exchange HTML contains an independent 32-byte page key in `<meta name="vault-page" content="...">`. JavaScript removes the element and keeps the key in memory. Every `/api/*` request requires both the session cookie and the `X-Vault-Page` header (401 if either credential is missing or invalid). Browsers send cookies to other services on the same host across ports. The page key prevents those services from using the cookie to access the API. Reloading loses the key, so restart the editor to get a fresh one.
- `POST` needs `Content-Type: application/json` (415) and the `X-Vault-CSRF` header with the session's CSRF token (403).
- Every response carries `Cache-Control: no-store`, a strict `Content-Security-Policy` (`default-src 'self'; frame-ancestors 'none'; ...`), `X-Content-Type-Options`, `Referrer-Policy: no-referrer`,
  `X-Frame-Options: DENY` and the `Cross-Origin-*` policies. Only `GET` and `POST`; no `Transfer-Encoding`.
- Limits: header block 16 KiB, body 1 MiB (decided from `Content-Length` before reading), 10 s to send a request. The server stops after 15 minutes (configurable) without a successful authenticated API request,
  on `POST /api/quit` and on SIGINT/SIGTERM. It never logs requests.
- Saving is a preview/save flow: changes are rendered per file (comments preserved), compared by etag with the files on disk (409 when they changed), and the result is validated with
  `config-vault check` logic on a temporary copy (without any private key; the checks before and after the edit see the same files, symbolic links to layer files are left out, `.gitignore` and `*.public.key` are read by content);
  only problems introduced by the change block the save (422). A save is all-or-nothing across files: under an exclusive lock on `vault/.vault-lock` (gitignored by `.vault-*`, never deleted) the etags are checked
  again, every file is staged in a temporary file and then renamed; when a rename fails the files already replaced are restored and the save fails with "nothing was saved". Concurrent saves are serialised by the lock,
  the later one gets a 409. The UI saves exactly the changes that the shown preview was made from: any change of the queue after the preview closes it and requires a new preview.

### Signing in the web editor

With the default `--no-sign` unset, `config-vault edit` tracks the signature state of every environment (`vault/{env}.sig`, see the signing section above) and makes signing the obvious next step after editing.

- After a successful save that left environments unsigned, a dialog says "Saved. dev, prod are now unsigned" with the environments ticked and **Sign now** / **Later**. Signing is an offer, never automatic.
- Only a save that changes what is loaded makes an environment unsigned: a value, adding or removing a variable, disabling or enabling a definition (a disabled `#~` definition is not loaded, so restoring one counts). Saving the **layout** (sections, groups, headings, separators, descriptions, notes, moving variables in the Structure view) writes comments and the position of lines only, which are not signed: no offer, no banner. The Structure view and the Variables view save through the same `POST /api/save`, so both are attributed the same way.
- A banner under the problems box (above the section tabs, in the Variables and in the Structure view) lists the unsigned environments and their state, with a **Sign** button. It is hidden when everything is good. **Sign** is disabled while changes are queued ("Save or discard your pending changes first").
- "Changed in this session" means changed by a save of this editor. Those environments are signed by default. Every other environment that is not validly signed (never signed, or changed behind the editor's back, for example by a `git pull`) needs an explicit tick and `confirmReview`: review `git diff vault/` before you vouch for it.
- With `VAULT_SIGNING_PUBLIC_KEYS` set the states are verified. Without it the banner says "unverified — set VAULT_SIGNING_PUBLIC_KEYS to verify": only the hash in the `.sig` is compared, which anyone can forge, so nothing is shown as signed, nothing is ticked for you and every sign needs the review confirmation (the server refuses without `confirmReview`). Signing with a key that the anchor does not contain works but warns (toast and banner: "verify will not accept it"), and those environments are not offered again.
- The signing key comes from `VAULT_SIGNING_KEY`, `VAULT_SIGNING_KEY_COMMAND`, `vault/signing.key` or `vault/signing.key.age`. A key command or age envelope that asks for a PIN or a touch uses the same unlock dialog as reveal ("Unlocking the signing key"). Without a key source the banner says why. The key is forgotten right after each sign and when the editor stops; a key that was unlocked but not used to sign (the retry was refused, the job was cancelled, the tab never came back) is forgotten at once or after 60 seconds, and a signing unlock never extends the reveal TTL. It shares the one key-job slot with reveal (`409 key_busy` while the other unlocks).
- The client sends the manifest hash it showed per environment; the server recomputes it under the vault lock and answers 409 `conflict` if the vault changed meanwhile (the editor reloads). Environments with `check` problems are refused (422). One signing touch signs every selected environment; the result reads "Signed dev, prod as ab12cd34 — Commit vault/dev.sig, vault/prod.sig".
- Quitting with environments left unsigned by your save asks first.
- The banner, the offer and the quit prompt appear only when the vault uses signing (a `vault/*.sig`, a signing key file, `VAULT_SIGNING_PUBLIC_KEYS`, a signing key source, or `VAULT_SIGNATURE_MODE` set to `warn` or `enforce`; reported as `signatures.inUse`); a vault without any of these stays quiet, and an explicit `POST /api/sign` says "Signing is not set up for this vault".
- The sign and key routes use the same capability token (`X-Vault-Reveal`) as reveal; it is issued when reveal or signing is on. With `--no-sign` and no `--reveal` it is not issued and `POST /api/sign` is a 404.

### Reveal (opt-in)

The reveal path is the single place that decrypts one cell; the web editor and the terminal UI (`tui --reveal`) both use it. It accepts only a column of the matrix (never `default`),
refuses a symbolic link, decrypts only the column's own encrypted entry (an inherited value must be revealed in the column that defines it) and its messages never contain values.
Without `--reveal` the route `POST /api/reveal` does not exist (404, exactly like any unknown route), and no private key is ever looked up.

- A reveal decrypts exactly one entry: the encrypted value in the column's own layer file, with the key of that environment. Inherited cells must be revealed in the column
  that defines them; plain, missing and `default` cells and a missing key are 422 (messages never contain values). The plaintext is only in that one `200 {column, name, value}` response
  (`Cache-Control: no-store`); it is never in the matrix, a preview, the CSV export, a log line or an error. Private keys are never sent.
- The one-shot reveal key: `/api/matrix` returns `reveal: true|false` and, only in the first matrix response of the editor session, a random `revealKey` (32 bytes, base64url). Every
  reveal needs it in the `X-Vault-Reveal` header (`hash_equals`; missing or wrong is 403 with an empty body). The UI keeps it in memory only. Subsequent matrix responses omit the reveal key.
- Key TTL: the resolved private keys are memoized by the key resolver; when `--key-ttl` minutes pass after the last reveal (checked on the server's 1 s tick) and when the editor exits (any reason),
  they are forgotten, and the next reveal looks the key up again (so a key command runs again). PHP strings cannot be wiped reliably, the references are only dropped.
- Key commands (`VAULT_DECRYPTION_KEY_COMMAND_{ENV}`) and the age envelope do not block the editor: a reveal that needs one
  answers `202` and the command runs as a background job (see [Key commands, PIN and YubiKey in the browser](#key-commands-pin-and-yubikey-in-the-browser)); the UI shows "Waiting for the private key…" meanwhile.
  The stderr of age or the command goes to the terminal, so prompts are visible there, and the web editor shows it too. The timeout is 120 s by default; a timeout fails the job
  ("timed out after Ns") and the server keeps serving.
- Secret inputs of the UI are one-line textareas masked with CSS (`-webkit-text-security`, so Safari AutoFill does not treat them as password fields); a `type=password` input is used only as a fallback, and they carry the opt-out attributes of common password managers.

#### Key commands, PIN and YubiKey in the browser

- Sources: both prompting sources run in the background, `VAULT_DECRYPTION_KEY_COMMAND_{ENV}` and the age envelope `{env}.decrypt.key.age` (`age -d -i identities.txt`),
  in the order of the key resolution. `yubikey setup` users get the PIN prompt in the browser. Failure messages stay source-specific (`VAULT_DECRYPTION_KEY_COMMAND_X ... failed` or `reading X.decrypt.key.age ... failed`), plus the same detail lines.
- Routes: `POST /api/reveal` answers `202 {"pending":true,"job","env"}` when the key must come from a key command or the age envelope. The page polls `POST /api/key/status {job}` (state `running|done|failed|cancelled`,
  elapsed and timeout, `log` with the command's stderr lines, optional `prompt`, `status: "waiting-device"`, on failure `error: {message, detail[], triesLeft?, locked?}`); `POST /api/key/cancel {job}` stops it.
  When the job is `done` the reveal is repeated and answered as above (200). One job at a time: another env that also needs unlocking gets `409 {"error":"key_busy"}` (envs whose key is already in memory or not prompting reveal normally meanwhile). The key routes need `X-Vault-Reveal`, CSRF and JSON like reveal.
- Prompts: the job gets a private directory (0700) with a unix socket (0600, random token), and `age-plugin-*` shims first on the PATH of the key command or of age (one per `age-plugin-*` found on PATH).
  A shim runs a dependency-free helper script (`resources/helper/prompt-helper.php`, `php -n`), which proxies the age plugin protocol between `age`/`rage` and the real plugin. Why a proxy: neither Go `age` nor
  `age-plugin-yubikey` uses pinentry: the plugin asks age through the protocol and age asks through /dev/tty only. The plugin's `request-secret` (PIN), `request-public` and `confirm` ("Please insert YubiKey with serial N") questions are shown in the
  browser and answered with `POST /api/key/answer {job, prompt, value | confirm | dismiss | fail}` (204; 409 `stale_prompt`). `msg` and `error` texts go to the log (relayed through the socket, as real age discards plugin stderr); everything else passes through unchanged.
  "Use terminal" (`dismiss`) hands the question back to age, which then asks in the terminal.
- Messages: the dialog shows the error message and every detail line, e.g. `Invalid PIN (2 tries remaining before it is blocked)`, `PIN locked`, `pcscd is not running.`. It warns when one PIN attempt
  is left and offers no retry when the PIN is locked. Touch is not announced by the plugin: "waiting for the YubiKey, touch it" is a heuristic (the plugin is silent ~1.5 s after a PIN was given).
- Time limits: the 120 s command timeout does not count the time a prompt waits for an answer; a single prompt waits at most 120 s and is then failed (a re-asked prompt gets its own window); a timeout of 0 means none.
- Processes: cancel, timeout and editor stop terminate the whole process tree of the command (TERM, then KILL). The helper also stops the real plugin when age dies, and the plugin
  does not see `VAULT_PROMPT_SOCKET`, `VAULT_PROMPT_TOKEN` or the shim directory on its PATH. `age` and its plugins never see `VAULT_DECRYPTION_KEY*` variables.
- Security: the answer is never echoed, logged or stored. stdout (the key) never appears in any message. The stderr lines shown are sanitized (control characters, ANSI) and redacted: the command's
  stdout (4+ characters), standalone base64 32-byte-key-like tokens (also after `=`, `:` or quotes; long paths survive), `AGE-SECRET-KEY-1…` and every typed answer (whole tokens).
  Up to 16 KB of stderr is kept and redacted first, then cut to ~20 lines / 4 KB (a partial first line is dropped). This is the editor path only; terminal commands and exception
  messages are unchanged. The directory is removed when the job ends, is cancelled, or the editor stops.
- Fallback: on Windows, or when `PHP_BINARY` is unusable, there are no shims: the job is still async and the log is shown, but age asks in the terminal. Commands other than age/rage with a plugin
  (gpg, op, pass) keep their prompts in the terminal (the same for the envelope when age is not Go `age`/`rage`); the browser shows the live log and the hint "the key command may be waiting for input in the terminal". The other commands resolve keys synchronously and the
  terminal asks; `tui` asks the age envelope's questions in its own unlock panel through the same shims, and leaves its screen for a key command (see [Terminal UI](#terminal-ui)).

### CSV export

The editor downloads the CSV through `fetch` so it can send the `X-Vault-Page` header with the session cookie.

`GET /api/export.csv` (always available, read-only) downloads the matrix as `vault.csv` (`text/csv; charset=utf-8`, RFC 4180 quoting, CRLF, UTF-8 without BOM): the header is
`section,name,` followed, for every column, by `<id>,<id> note` (the layer note), then `subsection`, `heading` (the heading of its group the key is under, empty before the first heading and after a separator), `description` (the shared description, which may span lines) and one `<id> disabled` column per column; a cell is the plain value, `not UTF-8 fp=<fp>` (a plain value that is not valid UTF-8), `encrypted kid=<kid> fp=<fp>`, `inherited from <column>` or empty.
The note column holds the layer note of the column's own entry; inherited and missing cells are empty there. Fields starting with `=`, `+`, `-`, `@`, TAB or CR get a
leading `'` (spreadsheet formula injection). Secrets are never included, not even with reveal.

### API

All routes in the table require the session cookie and the `X-Vault-Page` header. All JSON is UTF-8. `GET /`, `/app.js`, `/app.css` are the UI; anything else unknown is 404.

| Route | Description |
| --- | --- |
| `GET /api/matrix` | `{csrf, vault, matrix, problems, idleSeconds, reveal, revealKey?, signatures?}` (the UI pings every `min(60, max(5, idleSeconds/3))` s while changes are queued); the matrix columns carry the etag of their file and `matrix.layout.etags` lists the etag of every layer file; `revealKey` only in the first response, with reveal or signing; `signatures` (absent with `--no-sign`) is `{enabled, inUse, canSign, cannotSignReason, verified, envs: {env: {status, good, sessionStale, sha256, signedBy, message}}, attention: {session, preexisting}}` |
| `GET /api/export.csv` | the matrix as CSV (see above) |
| `POST /api/sign` | signing only; body `{envs, expected: {env: sha256}, confirmReview?, pending?}` + header `X-Vault-Reveal` -> `200 {signed, kid, warning, commit, signatures}`; `202 {pending, job, env: "signing.key"}` when the key needs an unlock (poll `/api/key/status`, answer through `/api/key/answer`, post again); 409 `conflict` (the vault changed) or `key_busy`; 422 `{error: "invalid", messages}` (pending changes, pre-existing environments without `confirmReview`, check problems, no key) |
| `POST /api/reveal` | reveal only; body `{column, name, disabled?}` + header `X-Vault-Reveal` -> `{column, name, value, notUtf8?}` (`notUtf8`: the plaintext is not valid UTF-8 and `value` shows U+FFFD in place of those bytes) |
| `POST /api/preview` | body `{etags, changes}` -> `{files: [{file, diff}], problems}` |
| `POST /api/save` | same body -> `{saved, matrix, signatures?}`; 409 `{error: "conflict", files}`; 422 `{error: "invalid", messages}` |
| `GET /api/ping` | keep-alive: empty `204`; counts as activity. The UI calls it every 60 s while changes are queued (and the tab is visible) and warns when the server stops answering |
| `POST /api/quit` | `{}` and the server stops |

The matrix includes a `layout` object: `{source: "layers", writable, reason, document, drift, etags}`. `document` is the merged structure (sections with an optional `note`, subsections with an optional `note`, keys with an optional multi-line `description`; keys that belong to no group are not listed, and a section cannot be named `Unassigned`), `inlineCandidates` maps the keys without a description whose inline comments (layer notes) are the same in every layer that has one to that text (setting it as the description in the document imports it: it moves above the key and the identical inline copies are dropped), `drift` lists the warnings (stable strings without values), `etags` maps every layer file of the matrix (also a missing one: `null`) to its etag, and `writable` is false, with a `reason`, when any layer cannot be rewritten (a symbolic link, a duplicate key, a value that spans several lines, a description or note the editors cannot keep). Each column includes `commentedCandidates`, an array of names available for explicit conversion. A placeholder `# KEY=` of `default.env` is never a candidate; its cell is `missing`, and `disabledOnly` is true only for a row with no value and a parked definition. Each row includes its section, subsection and shared description. Each cell can include a separate `disabled` value or ciphertext metadata and its layer note as `comment`. Each row also includes `heading`, the heading of its group the key is under (`null` before the first heading and after a separator). `document` lists headings (`{heading, note?}`) and separators (`{separator: true}`) between the keys of a group, see the core README. CSV appends `subsection`, `heading`, `description` and one `<id> disabled` column per layer.

Send `{op: "layout", document}` at most once in a preview or save, with the etag of **every** layer file (`matrix.layout.etags`): the structure is rendered into each of them, so a missing etag is a 422 and a stale one a 409 naming the files. The document is validated (`note` on sections and subsections, `description` of a key up to 20 lines, 500 characters a line, 2000 in total; unknown fields are refused; a section's own keys come before its groups, the name `Unassigned` is reserved) and need not list every key: keys it leaves out stay where they are, in the unassigned zone before the first header. An etag for `layout.json` is refused (422): the file is not used any more. The same request can carry value changes: they are applied first, then every layer is rendered from the document and the result must have no drift. A comment above a key that differs from its description and cannot become its layer note (several lines, or the key already has a note) makes the save a 422 that names the key and the file. The layer operations `disable`, `enable`, `remove-disabled` and `convert-commented` each take `column` and `name`.

A change is `{op: "set", column, name, value, mode: "literal"|"expression"|"secret", section?, after?}`, `{op: "remove", column, name}`, `{op: "comment", column, name, comment: string|null}` (the **layer note**, the inline comment of the entry line: one line, `null` or empty removes it; public text, normalised and validated as in the core `CommentText`), `{op: "add-section", column, name, before?}` or `{op: "remove-section", column, name}` (empty sections only, else 422); `column` is `default`, `{env}` or `{env}.{variant}`.
A note needs the key defined in that layer file, or set in the same save; within one file the note edits run after its set and remove edits. Removing and commenting the same key in one save is rejected. Each column in the matrix carries `sections`: a list of `{name, entries, keys}` for the sections declared in that column's file, where `keys` are the variable names in the section and `entries` their count (a section is removable when it reaches 0).
In the diff of a preview, bytes that are not valid UTF-8 are shown as U+FFFD (display only). A new key that the structure knows goes to its canonical slot (see above, `section` and `after` are ignored); one that it does not know and that has neither `section` nor `after` is placed outside every section: after the last entry above the first section header, or (when the file has only sections) before the first header.

## Terminal UI

`config-vault tui` is a full-screen terminal editor on the same matrix model as the [web editor](#web-editor). It works without any private key.

```bash
config-vault tui                      # edit names and values, review the diff, save
config-vault tui --reveal --key-ttl=5 # also reveal single secrets (see below)
config-vault tui --no-sign            # without the signing offer and state (see Signing, below)
```

The screen is the matrix of names × layers: one row per variable, grouped under `§ section` rows, one column per layer (`default`, each environment and each
variant). The name column and the header stay in place while you scroll in either direction. All layers are shown at first; `c` narrows the matrix to `default` plus one
environment and its variants. A cell shows the plain value (`(empty)` for an empty one), `🔒 <kid> <fingerprint>` for an encrypted one, `↑ <layer>` for an inherited
one, nothing for a missing one, and `*` for a pending change. The footer shows the keys, the number of pending changes and the active filter. A terminal smaller
than 40×10 shows only "Terminal too small" until it is enlarged; resizing the window redraws the screen.

| Key | Action |
| --- | --- |
| `↑ ↓ ← →  k j h l` | Move between cells |
| `PgUp PgDn` | One screen up or down |
| `Home End` | First or last column |
| `g G` | First or last variable |
| `/` | Find a variable by name |
| `c` | Columns: all, or default + one environment |
| `m` | Show only the variables missing in a column |
| `Enter` | Open the cell: change, remove, layer note, reveal |
| `a` | Add a variable |
| `S` | Manage the structure (sections, subsections, copy layer notes to descriptions) or open advanced layer-file headers |
| `[` / `]` | Previous / next section |
| `u` | Undo a pending change |
| `D` | Discard all pending changes |
| `s` | Review the pending changes and save them |
| `V` | Sign the environments changed in this session (see [Signing](#signing-1)) |
| `q` | Quit (asks first when changes are pending) |
| `Ctrl+C` | Quit; pressed again after a declined quit, discards and quits |
| `M` | Mouse on or off (while on, hold Shift to select text) |
| `Tab` | Actions menu: every action, with its key |
| `?` | This help |
| `Esc` | Step back in a panel or field (nothing on the matrix) |

`Enter` opens the **cell panel** of the cell under the cursor: set a plain value (literal or `${...}` expression), set a secret (typed hidden, encrypted with the public key
only), remove the entry, add, change or remove its layer note (one line), and, with `--reveal`, reveal the secret. The panel also says why a cell cannot be edited: an inherited cell is
changed in the layer that defines it, a value that is not valid UTF-8 is edited by hand, and a layer file that is a symbolic link or holds a multi-line value is read-only. Changes are queued in memory
and nothing is written until you save; secrets in the queue are blanked when they are saved or discarded.

In the structure menu (`S`) the sections and subsections are added, renamed, reordered and removed, and **Copy layer notes to descriptions** imports the layer notes that are the same in every layer that has one as the shared description (the identical inline copies disappear on save; the status line counts the variables whose notes differ, which are left alone). The cell panel edits the **layer note** (one line) and the variable's **description** (one line: a description with several lines is edited in the web editor). The headings of sections and subsections show the first line of their note, read-only and as plain text. Headings inside a group appear as dim lines (`· title`) and separators as a thin rule (`╌╌╌`) in front of the first variable of their run, without a cursor stop; a move of a variable leaves them where they are. The footer shows the number of structure warnings (differences between layers) or, when a layer cannot be rewritten, `Structure read-only: <file>`; the structure menu shows the whole reason. A structure change is saved into every layer file, so the review lists each file that changes.

`s` shows the diff of every file that would change and the problems of the result, then asks for confirmation. The write is atomic and follows the rules of the web editor:
a file that changed on disk in the meantime is a conflict (nothing is written, the vault is reloaded, the queue is kept), and problems the vault did not have before block
the save.

`q` leaves at once when nothing is pending, otherwise it asks whether to discard the changes. Ctrl+C does the same; when that question was declined or cancelled, a second Ctrl+C
on the matrix discards the queue and quits with exit code 0 ("N pending change(s) were discarded."). When the input closes (the terminal is gone, the SSH session dropped),
the editor ends with exit code 1 and nothing is written. The terminal is restored before the end messages are printed.

Pasting works in fields: a value is one line (a trailing line break is dropped, a line break inside is refused), a comment may have several lines; on the matrix and in lists
a paste does nothing, and so do keys that arrive together (a paste on a terminal without bracketed paste) unless they are one moving key or
one character repeated, so a stray paste cannot trigger an action.

**Mouse.** The mouse is on by default: a click selects a cell (on a name: that row, on a column header: that column), a double click opens the cell panel like `Enter`,
and the wheel moves the cursor three rows (Shift + wheel or a tilt: one column) and scrolls the diff, the help and a revealed value. In a list a click selects an entry
and a second click on it chooses it; one click on an entry never chooses it, and a click outside a panel does nothing. A click in a field moves the cursor. The footer is a
row of buttons (`Enter open`, `s save`, `D discard`, … as many as fit, always `Tab menu` and `q quit`), every dialog has buttons at its bottom (`[ OK ]`, `[ Cancel ]`,
`[ Choose ]`, `[ Save… ]`, `[ Back ]`, …), and `Tab menu` opens the Actions menu with every action of the matrix, so the editor can be used with the mouse alone except
for typing. A button does exactly what its key does, and reacts only to a click that arrives alone, not together with other input such as a paste. A question that
discards or saves has "No" preselected: `[ Choose ]` alone answers No, Yes needs a click on "Yes" first. In the cell panel and the undo list `[ Choose ]` works only
after an entry was selected. While the mouse is
on, the terminal's own text selection needs Shift held (Option on macOS) to select and copy text; `M` on the matrix turns the mouse off and on again, and
`config-vault tui --no-mouse` starts with it off. The mouse is always switched off again when the editor leaves the screen.

**Requirements.** An interactive terminal on a POSIX system with `stty` (Linux, macOS, WSL; the native binaries for Linux and macOS included). Without a terminal, or
without a working `stty`, the command refuses to start; on native Windows (also the Windows binary) it refuses too ([see above](#windows)): use WSL, or
[`config-vault edit`](#web-editor), the editor in the browser. The `pcntl` extension is optional. With it the window size is followed at once and Ctrl+C while a key prompt
is open on the normal screen (below) cancels only that prompt. Without it a resize is noticed within a second, and Ctrl+C during such a prompt ends the editor and discards the pending changes (the
prompt says so). If the terminal is left in a bad state after the process was killed (for example with `kill -9`), run `stty sane`.

### Reveal

`--reveal` adds a "Reveal" action to the panel of an encrypted cell (an inherited secret is revealed in the layer that defines it). `--key-ttl=MIN` (1 to 1440, default 5) is the
number of minutes the private key stays in memory after its last use; then it is forgotten and the next reveal looks it up again. The key is only looked up when a value is
revealed, never when the editor starts, and without `--reveal` no private key is ever looked up. It is forgotten when the editor ends, in every case.

When the key comes from the age envelope (`vault/{env}.decrypt.key.age`, e.g. a YubiKey), the editor asks for it in an **unlock panel** over the matrix, without
leaving its screen. `age` runs in the background with the prompt shims of the [web editor](#key-commands-pin-and-yubikey-in-the-browser): the PIN is typed into a masked
field (only `•` is drawn, and the field is blanked once Enter is pressed), another question gets a plain field, and a confirmation ("Please insert YubiKey with serial N")
two entries with the plugin's own labels. While the plugin is silent after a PIN the panel says "Touch your YubiKey…", and messages of age and the plugin are shown
above. The 120-second limit does not count while a question waits for an answer (a single question waits at most 120 seconds). A failure shows the message, every
detail line and the PIN tries left (e.g. `Invalid PIN (2 tries remaining before it is blocked)`, with a warning when one try is left); the tries left stay visible while
the next PIN is typed. Then you choose Retry or Back (Back is the default); it is never retried automatically, and a locked PIN offers only Back. Esc (or Ctrl+C) cancels:
age and the plugin are stopped, and the editor returns to the same cell with the queue intact. Ctrl+T hands the terminal over instead: the job is cancelled and the reveal
continues on the normal screen as described next. Use it when something asks where the panel cannot see it (for example a passphrase-protected identity file).

A key command (`VAULT_DECRYPTION_KEY_COMMAND_{ENV}`: gpg, op, pass, a script around age, ...) asks on the terminal itself, so for it the editor leaves its
screen first, prints a hint, and the prompt happens in the normal terminal; then the editor returns to the same cell with the queue intact. The same happens for the
envelope where the shims cannot work (without a usable `PHP_BINARY`). The command may run for 120 seconds, and there that limit also counts while you type
the PIN. If it fails, its output stays readable until you press Enter, then you choose Retry or Back; it is never retried automatically. A key that is already in memory,
or comes from a variable or a key file, is used without asking.

The value is shown in a view of its own, one at a time, and is removed from the screen when the view is closed with Enter or Esc (it also closes when the key's time to live runs out).
It is never queued and never printed: it is drawn only on the editor's own screen, so it does not end up in the scrollback. Values are shown for display only: control characters
are replaced.

### Signing

Besides `--reveal`, the editor can sign the vault's manifests (see the top-level Signing section for what a signature means), so signing is not a separate step
after editing. It is on by default; `--no-sign` switches it off. It needs a signing key source (`VAULT_SIGNING_KEY`, `VAULT_SIGNING_KEY_COMMAND`, `vault/signing.key` or `vault/signing.key.age`);
without one the editor says what to set, and never looks a key up before you sign.

- After a save that made environments unsigned, it asks **"dev, prod are now unsigned. Sign now? [Y/n]"**. Yes signs them, No says "Press V to sign later". It never signs on its own. Only a save that changes what is loaded asks (a value, a variable added or removed, a definition disabled or enabled); a save of the layout (the Layout menu, sections, headings, descriptions, notes, moves) writes comments and line positions, which are not signed, and says nothing about signing.
- `V` (also the Actions menu entry "Sign" and the `V sign` footer button, shown while something needs signing) signs the environments **this session's saves changed**. It refuses while
  changes are pending ("Save or discard your pending changes first"), because the signature would not cover them.
- Only a save of this editor makes an environment "changed in this session". Every other environment that is not validly signed (never signed, or changed on disk by a pull or another tool) is listed
  with a warning ("review `git diff vault/` first") and signed only after you confirm. Without `VAULT_SIGNING_PUBLIC_KEYS` (unverified) every sign asks for that confirmation, also for your own
  save: signing vouches for what the files contain now, not only for your edits.
- What `V` signs is what the grid showed: the manifest hashes are taken when the matrix is (re)loaded (start, after a save, after a conflict), not when you press `V`. If a file changed on disk since,
  nothing is signed, the matrix is reloaded and the status says "the vault changed on disk since you last looked; review and press V again".
- Signing with a key that `VAULT_SIGNING_PUBLIC_KEYS` does not contain works but warns (a closable view, and "untrusted key: dev" in the footer): `verify` will not accept it. A signing key that
  cannot be unlocked says so and signs nothing. If the signing session cannot be built, the editor starts anyway with a warning "Signing is off: ...", like `config-vault edit`.
- The key is unlocked the same way as for a reveal (the unlock panel for the age envelope, the normal screen for a key command), one touch signs all selected environments, and the key is forgotten
  right away. The result reads "Signed dev, prod as ab12cd34 — Commit vault/dev.sig, vault/prod.sig". If the vault changed while the key was being unlocked, nothing is signed; the same checks as `config-vault sign` apply (problems reported by `check` refuse the signing).
- The footer shows `unsigned: dev, prod` while any environment is not validly signed, with `(unverified)` added when `VAULT_SIGNING_PUBLIC_KEYS` is not set here (the editor then only
  compares the hash recorded in the `.sig`, which anyone can write, so it never says "signed"). Quitting while this session's save is still unsigned asks "dev is unsigned since your save; quit anyway?".
- The footer, the offer and the quit prompt appear only when the vault uses signing (a `vault/*.sig`, a signing key file, `VAULT_SIGNING_PUBLIC_KEYS`, a signing key source, or `VAULT_SIGNATURE_MODE` set to `warn` or `enforce`); without any of these they stay quiet, and `V` explains "Signing is not set up for this vault: create a signing key with `config-vault keys signing.key`".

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

The web editor also has browser tests (Node, headless Chrome through `puppeteer-core`, a fictional vault per test): run `npm ci && npm run test:editor` at the repository root
after `composer install` here. They skip when Chrome or `vendor/` is missing; `CHROME_PATH` selects the browser and `EDITOR_BINARY` a built PHAR or binary instead of `./config-vault`.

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

### Native binaries

A native binary is `micro.sfx` (static-php-cli's self-extracting PHP runtime, with the PHP version and extensions of `bin/micro.env`) with the PHAR appended.
Versions, checksums and extensions are set only in `bin/micro.env`. The PHAR is the same one the Composer package ships. Its stub (`stub.php`) is Box's generated one plus one case: micro hides its runtime only for files
opened by exactly its own path, so a binary started through a Windows 8.3 short path (`C:\Users\RUNNER~1\...`) starts itself again by the long path, as a second process (the guard `CONFIG_VAULT_LONG_PATH` is passed to that child only and removed from the environment at once, so programs the application starts
see none of it).

```bash
bin/build-micro linux-x86_64                    # on a Linux x86_64 host: build/micro/linux-x86_64/micro.sfx
bin/build-cli-binary --phar build/composer-package/bin/config-vault --micro build/micro/linux-x86_64/micro.sfx --target linux-x86_64
bin/smoke-cli-binary build/binaries/config-vault-linux-x86_64 0.0.0-dev
```

- `bin/build-micro TARGET` (`linux-x86_64`, `linux-aarch64`, `macos-x86_64`, `macos-arm64` or `windows-x64`) runs on a host of that target only (Git Bash on Windows).
  static-php-cli builds natively, there is no cross compilation. The first build takes about 18 minutes on Linux; the work directory `build/spc/TARGET` is kept, so later builds are much faster.
- `bin/build-cli-binary --phar PATH --micro PATH --target TARGET [--out DIR]` writes `build/binaries/config-vault-TARGET` (`.exe` on Windows). With a PHP 8.5 it also checks
  the extensions the PHAR requires against `bin/micro.env`; `PHP=php85` selects that PHP. Without one the check is skipped with a notice.
- `bin/smoke-cli-binary BINARY VERSION` runs the binary in a new project with a new `HOME`: version, command list, a vault round trip and an export to an absolute path.
  It fails if any file appears next to the binary.

To run the PHAR tests against a binary, set `CONFIG_VAULT_PHAR` to it. The harness starts a native binary directly, not with `php`:

```bash
CONFIG_VAULT_PHAR=/abs/path/to/binary vendor/bin/pest tests/Feature/PharTest.php tests/Feature/EnvironmentTest.php
```

The editor's age-plugin shims run the program with the hidden entry argument `--config-vault-prompt-helper`, followed by `plugin PATH ARGS...`, which runs the prompt helper
(`resources/helper/prompt-helper.php`). The PHAR runs the helper as `php -n prompt-helper.php`; a native binary has no `php -n`, so `app/Editor/PromptBroker.php` makes the shims call the binary itself
with that argument (`app/Support/Standalone.php` tells a native binary from `php`).

CI: `.github/actions/micro-sfx` restores `micro.sfx` from the Actions cache, keyed on `bin/micro.env` and `bin/build-micro`, and builds it on a miss.
`.github/workflows/micro-cache.yml` builds them on `main` when the recipe changes and twice a week, because entries saved on `main` are the ones pull requests and tag runs can read, and an entry unused for 7 days is evicted.
`tests.yml` (job `cli-binary`) builds and smoke-tests all five targets on every push and pull request (so no target is first built on a release), and runs the PHAR tests against the binary on Linux and macOS.
The `config-vault-cli-binary` job of `release.yml` builds all five on a release tag. The target-to-runner map is repeated in these three workflows (the macOS arm64 runner is pinned to `macos-15`, not `macos-latest`: a drifting image would change the minimum macOS of the binary without changing the cache key) and must stay in sync.

To bump static-php-cli, PHP or the extensions, edit `bin/micro.env`: `SPC_VERSION` with all five `SPC_SHA256_*` (the digests GitHub shows for the release assets), `PHP_VERSION`,
and `MICRO_EXTENSIONS_UNIX` / `MICRO_EXTENSIONS_WINDOWS`. The cache key hashes that file, so the next CI run builds the five `micro.sfx` files again by itself (about 18 minutes each).
