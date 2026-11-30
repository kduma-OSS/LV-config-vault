# Config Vault (core)

Framework-agnostic core of the config vault: per-environment configuration kept in the repository, with plain values
readable and secrets sealed with the environment's **public** key (libsodium sealed box). Anyone can add a secret,
only the holder of the private key can read it. Decryption is plain PHP, no framework needed.

This package has no Laravel or Illuminate dependency (`php`, `ext-sodium`, `vlucas/phpdotenv`, `symfony/process`).
The Laravel integration (boot hook, Artisan commands) is [`kduma/laravel-config-vault`](../laravel-config-vault/README.md), its Vite plugin is
[`@kduma/vite-plugin-config-vault`](../vite-plugin-config-vault/README.md); a CLI can reuse the same services.

Requirements: PHP 8.5+, `ext-sodium`.

## Installation

```bash
composer require kduma/config-vault
```

The package is published to a private [Serverless Registry](https://opensource.duma.sh/systems/serverless-registry), not to Packagist.
Add the registry as a Composer repository first, see the [repository README](../../README.md#consuming-the-packages).

```bash
composer require kduma/config-vault
```

## Directory layout and layers

```
vault/
  default.env                 # plain values shared by all environments (optional)
  production.env              # environment layer
  production.web.env          # variant layer (variant "web")
  production.public.key       # public key, committed
  production.decrypt.key.age  # private key wrapped with age (optional, may be committed)
  production.recipients.json  # names of the age recipients of that envelope + its sha256 (optional, committed)
  local.decrypt.key           # private key, git-ignored, chmod 600
  .gitignore                  # *.decrypt.key, *.bak, .vault-*

~/.config/config-vault/       # per user, outside any project (XDG_CONFIG_HOME, Windows: %APPDATA%\config-vault)
  identities.txt              # your age identities (e.g. a YubiKey), chmod 600, read by the vault commands only
```

Layers are merged, lowest priority first: `default.env` < `{env}.env` < `{env}.{variant}.env`.

- `default.env` holds plain values only (an encrypted entry is rejected).
- `{env}.public.key` lets anyone add secrets without the private key.
- `vault/.gitignore` is created by `Vault::ensureGitignore()` (missing patterns are appended, your own lines are kept).
  `Vault::check()` reports it when missing. A directory with only `.gitignore` counts as no vault. Never commit a plain private key;
  a `.decrypt.key.age` file may be committed, it is useless without the age identity.
- Environment and variant names may contain `A-Za-z0-9_-` only (`default` is not an environment).
- Files use dotenv syntax (parsed by phpdotenv); `VaultFileEditor` preserves comments and unrelated lines when it edits them.
- A comment of the form `# == Name ==` starts a **section**: the entries below it (until the next header) belong to it. A variable's **comment** is the
  comment lines directly above it (no blank line between) followed by the trailing inline comment of its line (`APP_NAME="DJPromo.pl" # App name`),
  joined by `\n`, each without its `#` and one optional space (`LayerEntry::comment()`). It is per layer file. phpdotenv decides what an inline comment is:
  `A="a # b"` is a value, but `A=abc#def` is the value `abc` with the comment `def`. Sections and comments are only structure for editors, the loader ignores them.
  Removing a variable (`vault:remove`, the editor, the TUI) or clearing its comment deletes the whole comment block directly above it, so keep file headers,
  section notes and commented-out lines separated from the next entry by a blank line.
- Row order (used by editors and `VaultMatrix`): the names of `default.env` in file order, then the names not seen yet in order of first appearance,
  going through `{env}.env` and its variants, environment after environment. A row takes its section and comments from the first layer that defines it.

## Value format

```dotenv
MAIL_HOST=smtp.example.com
MAIL_PASSWORD=vault:v1:3fa9c1d2:5e884898:Z2VuZXJhdGVkLWNpcGhlcnRleHQ...
```

`vault:v1:<kid>:<fp>:<b64>`:

| Part | Meaning |
| --- | --- |
| `kid` | key id: first 8 hex characters of the sha256 of the public key. A ciphertext made with another key fails with a readable error, `Vault::check()` detects it without the private key |
| `fp` | value fingerprint: first 8 hex characters of `sha256("config-vault:fp:v1\0" . plaintext)` |
| `b64` | base64 of the libsodium sealed box (`sodium_crypto_box_seal`) |

- **Binding.** The sealed plaintext is `env\0NAME\0value`. Opening verifies that environment and name match, so a ciphertext copied under another name or into another
  environment does not decrypt. Moving a value between `{env}.env` and `{env}.{variant}.env` is fine (the variant is not part of the binding).
- **Fingerprint.** Unkeyed and not bound to environment, name or key, so the same value has the same `fp` everywhere (also for plain values, `KeyPair::fingerprint()`).
  It shows without any key whether two values are equal. Opening verifies it, so a tampered `fp` is detected.
  Caveat: it is a truncated unkeyed hash; anyone with the repository can guess low-entropy secrets offline against it. A false "same" has a chance of about 1 in 4 billion (32 bits).
- Anything starting with `vault:` is a ciphertext; a malformed one is an error, never a literal. A plain value cannot start with `vault:`.
- `${VAR}` interpolation works in plain values and across layers. Decrypted values are inserted literally.
- Plain values are written as **literals** by default: `$` is escaped, so `${VAR}` stays text. An **expression** keeps `${VAR}` and interpolates when the vault
  is loaded (`VaultFileEditor::formatExpression()`, `ValueMode::Expression`, `VaultWriter::set(..., expression: true)`; plain values only).
  Expressions must be single-line, must not start with `vault:` and must survive a dotenv round trip. `LayerEntry::$expression` is true when the
  dotenv parser records a `$` in the value (so also for a bare `$5`; only `${NAME}` is substituted).
- Names starting with a public prefix (`VITE_`, `MIX_` by default; `public.prefixes` of `vault/config.json`) are public in a JS bundle and must not be encrypted (`$vault->isPublicName()`, reported by `check()`).
- Ciphertexts are not padded, so their length reveals the approximate length of the secret.

## Private key sources

`KeyResolver` looks for the private key of environment `E` (`{ENV}` = `E` upper-cased, `-` as `_`), the first match wins:

1. `VAULT_DECRYPTION_KEY_{ENV}`,
2. `VAULT_DECRYPTION_KEY_COMMAND_{ENV}`: a shell command printing the base64 key (age, YubiKey, 1Password, gpg, ...), run from the project directory,
   only when something has to be decrypted, once per resolver, 120 s timeout. stderr goes to the terminal (PIN, touch); the web editor also captures it, sanitizes it and shows it in the browser, and asks the PIN there ([details](#key-commands-pin-and-yubikey-in-the-browser)),
3. `VAULT_DECRYPTION_KEY`: used only when it matches `{env}.public.key`, otherwise ignored (`ignoredGenericKey()` tells, for error messages),
4. `vault/{env}.decrypt.key`,
5. `vault/{env}.decrypt.key.age`, decrypted with the identities of the user (`age -d -i identities.txt`, may ask for a PIN or touch of a YubiKey, same 120 s
   timeout, stderr to the terminal). **Only after `$keys->useEnvelope(new AgeEnvelope($vaultDir))`**, which the `vault:*` commands and the CLI call and the
   application boot never does: a server, queue worker or `artisan serve` must not wait for a token. Used only when the envelope exists and `identities.txt` holds an identity.

`identities.txt` lives in `$XDG_CONFIG_HOME/config-vault/`, else `~/.config/config-vault/`, else (Windows) `%APPDATA%\config-vault\` (`UserConfig`; empty variables count as unset).
It is a plain age identity file, each identity optionally preceded by `# name: ...` and `# recipient: ...` comments; `AgeIdentities` reads it and appends (without duplicates, mode 0600).
`YubikeyPlugin` runs `age-plugin-yubikey --identity` (`identities($serial, $slot)`: a list of `YubikeyIdentity`: serial, slot, name, created, PIN/touch policy, recipient, legacy recipient, identity line; no token connected = empty list) and its setup wizard (`interactiveSetup()`, needs a terminal); `YubikeyPlugin::parse()` is the pure parser. Only `vault:yubikey` uses it.
`useEnvelope()` forgets memoized "no key" results, so a key not found at boot can still be found by the command that enables the envelope.
`mayPrompt($env)` tells whether resolving would run a key command or the envelope (front ends print a note first).

Keys from 1, 2, 4 and 5 must match `{env}.public.key` (a mismatch is an error). Variables are read through an injectable `callable(string): ?string`;
the default reads `$_SERVER`, `$_ENV` and `getenv()`.

## PHP API

```php
use KDuma\ConfigVault\{Vault, KeyPair, KeyResolver, VaultLoader, KeyManager, Exporter, VaultWriter, VaultLister, VaultException};

$vault = new Vault(__DIR__.'/vault');
$keys = new KeyResolver($vault->directory());
```

**`KeyPair`** (sealed box primitives):

```php
$pair = KeyPair::generate();                                   // publicKey(), secretKey() (base64)
$sealed = KeyPair::seal('production', 'MAIL_PASSWORD', 's3cret', $pair->publicKey());
$plain = $pair->open('production', 'MAIL_PASSWORD', $sealed);   // throws VaultException for a wrong key, name or env
KeyPair::fingerprint('s3cret');                                 // 8 hex characters
```

**`Vault`** (files and layers):

```php
$vault->exists();                              // any layer or public key
$vault->entries('production', 'web');          // array<string, VaultEntry>, merged, with the layer of each entry
$vault->decrypt('production', $entries, $keys); // name => plaintext (the key is looked up only if something is encrypted)
$vault->check('production');                   // list<string> problems, needs no private key
$vault->environments();                        // list<string>: sorted names found in valid {env}.env, {env}.{variant}.env and {env}.public.key files
$vault->variants('production');                // list<string>: sorted variants of {env}.{variant}.env
```

Files with invalid names are ignored by `environments()` and `variants()`; `check()` reports them.

**`VaultLoader`** (what an application boot does): loads the merged vault into a phpdotenv `RepositoryInterface`.
Names already present in the repository win; plain values are interpolated (respecting dependencies between layers), decrypted ones stay literal.
Without a `KeyResolver` only plain entries are loaded.

```php
$repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
$loaded = (new VaultLoader($vault, $repository, $keys))->load('production', null); // list<string> names
```

**`KeyManager`**: generates or rotates the key pair. Computes everything first, then writes sequentially: private key (or `.age`), layers, public key.
The old private key is copied to `{env}.decrypt.key.bak` and removed on success; a failure halfway throws with recovery instructions.

```php
$manager = new KeyManager($vault, $keys);
$result = $manager->generate('production');                                    // KeyResult: pair, rotated, wrapped, reencryptedFiles, removedStaleKey
$manager->generate('production', rotate: true, ageRecipients: ['age1...']);   // needs the old key and the age binary
$manager->generate('production', force: true, confirmOverwrite: fn () => true); // null when the closure returns false
$written = $manager->rewrap('production', ['age1yubikey1...', 'age1backup...'], $keys); // WrappedKey: path (vault/production.decrypt.key.age) and content
```

`generate()`, `rewrap()` and the editor's save take the same exclusive `VaultLock` (`vault/.vault-lock`, never deleted, git-ignored), so two writers never interleave.

`rewrap()` re-encrypts the **current** private key (resolved through `$keys`, so `VAULT_DECRYPTION_KEY_COMMAND_*` / a YubiKey may ask for a PIN or touch) for a new,
complete recipient set, without rotating: the public key, the layers and the secrets are not touched, servers keep their `VAULT_DECRYPTION_KEY`.
Needs an existing `{env}.public.key`, at least one valid recipient and the `age` binary; the key travels to `age` on stdin only. A plain `{env}.decrypt.key` is left in place.
Adding a second YubiKey (backup) = rewrap with all recipients; removing one = rewrap without it, but that does not revoke it (the old `.age` stays in git history): rotate after a loss or compromise.
Several identity files can be concatenated for `age -d -i` (one per YubiKey). A resolver with the envelope enabled (see "Private key sources") reads the new `.age` file
without any `VAULT_DECRYPTION_KEY_COMMAND_*`.

**`Recipients` and `AccessManager`**: named recipients of an environment. `vault/{env}.recipients.json` (committed) lists who the envelope is wrapped for and the sha256 of the
`.age` file (CRLF normalised to LF), so the list can be read back and a changed envelope is noticed:

```json
{
    "version": 1,
    "envelope_sha256": "9f2c...",
    "recipients": {
        "krystian": "age1yubikey1...",
        "krystian-backup": "age1..."
    }
}
```

Names match `^[a-z][a-z0-9._-]*$` (a leading digit would make PHP array keys numeric), names and recipients are unique, recipients are valid age recipients (`age1...` or `ssh-... base64`); the file is written sorted by name.
A manifest with an unknown version, bad JSON or shape, an unknown top-level key or a duplicate key (at the top level or inside `recipients`; `json_decode` would silently keep the last one) is a `VaultException` naming the file.

```php
$access = new AccessManager($vault, new KeyManager($vault, $keys), $keys);
$access->find('production');                                   // ?Recipients (null without a manifest)
$new = $access->current('production')->with('ci', 'age1...');  // Recipients::with()/without() validate; "plan", nothing is written
// show $new->all() to the user and ask: the manifest is a plain repository file, whoever can push can edit it
$access->apply('production', $new, $current->fileSha256());     // resolves the CURRENT key first (may ask for a PIN/touch, no lock held), then under the lock: aborts if the manifest changed since it was planned (null = none existed), stages both files, commits envelope then manifest (the old envelope is restored when the manifest cannot be committed)
$access->sync('production');                                    // re-wrap for exactly the manifest's list (repair)
$access->initMode('production');                                // InitMode::Rewrap | Generate (KeyManager::generate(managed: $recipients)); throws when a manifest exists
$access->problem('production');                                 // ?string: manifest without envelope, hash mismatch, invalid manifest (no key needed)
```

`Vault::check()` reports the same problems. The hash covers only the envelope, so `problem()` also compares the number of recipient stanzas (`-> ...` lines of the age header, read without any key; stanzas whose type contains "grease" are not counted, an unreadable header claims nothing) with the number of recipients in the manifest: a manifest edited alone is reported with "review ..., then run vault:access sync". An interrupted write (envelope written, manifest not) or a bad merge shows as a hash mismatch; `sync` or repeating the command repairs it.
`KeyManager::generate(..., managed: $recipients)` (rotation or `--force` of a managed environment) wraps for the manifest's recipients and writes the manifest last, after the layers and the public key. `KeyManager::rewrap()` and `generate()` without `managed:` throw when the manifest exists, so library code cannot desynchronise a managed environment.

**`VaultWriter`**: name rules (`/^[A-Z_][A-Z0-9_]*$/`, no encrypted `VITE_*`/`MIX_*`, no plain `vault:` prefix), plain or encrypted write, overlap report.
`prepare()` does the checks that do not need the value.

```php
$writer = new VaultWriter($vault);
$writer->prepare('production', 'MAIL_PASSWORD', plain: false, variant: null);
$result = $writer->set('production', 'MAIL_PASSWORD', 's3cret', plain: false, variant: null); // SetResult: path, overlaps
$writer->set('production', 'MAIL_PASSWORD', 's3cret', plain: false, variant: null, comment: 'SMTP password'); // keeps the comment unless one is given
$writer->comment('production', 'MAIL_PASSWORD', null, 'SMTP password'); // comment only (string: the layer file); null or '' removes it
```

**`VaultLister`**: rows with layer, fingerprint (of the ciphertext or of the plain value), and "overridden by the real environment".

```php
foreach ((new VaultLister($vault, $keys))->list('production', null, reveal: false, environment: $repository) as $row) {
    // ListedEntry: name, value ('******' for encrypted unless revealed), fingerprint, encrypted, layer, overriddenByEnvironment, comment
}
```

**`Exporter`**: the values exactly as the application sees them (layers, decryption, interpolation), as dotenv or JSON, optionally only names with given prefixes.
The dotenv output is parsed back and compared, a value that does not round-trip is an error. The key is needed only if a selected entry is encrypted.
Pass the surrounding environment as the optional `environment:` argument (a phpdotenv `RepositoryInterface`) to resolve `${VAR}` like the boot does:
its values win over the vault and may be referenced, but only vault entries are exported (an entry the environment defines is exported with the environment value).
If the environment holds values only because a vault was loaded into it (a running app), pass their names as `loadedFromVault:`: they are not overrides and are ignored entirely, also for `${VAR}`.

```php
$exporter = new Exporter($vault, $keys, environment: $repository); // environment is optional
$dotenv = $exporter->render('production', null, only: ['VITE_'], format: 'dotenv');
$path = Exporter::resolveOutputPath('out.env', forbiddenDirectories: [$publicDir]); // must exist, must not be inside a forbidden directory

// public mode (output for a JS bundle): never decrypts. Strict: throws VaultException unless every selected entry
// is plain and references (${VAR}, transitively) only names that are exported too or listed in $allowedReferences;
// keys (APP_KEY, VAULT_DECRYPTION_KEY*) and encrypted entries never pass, listed or not. Decided on names only.
$json = $exporter->render('production', null, only: ['VITE_'], format: 'json', public: true, allowedReferences: ['APP_NAME']);
$exporter->publicViolations('production', null, ['VITE_'], ['APP_NAME']); // list<string>, e.g. 'VITE_DSN -> DB_PASSWORD (encrypted) would be public in the bundle'
$exporter->publicOverrides('production', null, ['VITE_']);                // list<string>: selected names whose value comes from the environment
// $vault->check($env, allowedReferences: ['APP_NAME']) applies the same rule to every entry with a public prefix.
// Public mode reads vault/config.json (see below): with no $only it selects the vault's public prefixes (never everything),
// each non-empty $only prefix must start with one of them (else VaultException:
// "--only=X is not a public prefix of the vault; add it to public.prefixes in vault/config.json"), and the allow list is
// public.references plus $allowedReferences. A problem in the "public" section makes it throw (fail closed).
// A selected name that is itself a key (APP_KEY under an `APP_` prefix) is a violation: "APP_KEY is a key and can never be public".
$exporter->write($path, $dotenv);                                                    // atomic, mode 0600
```

**`vault/config.json`** (`Vault::config(): VaultConfig`, committed, not a layer, read fresh on every call, never throws):

```json
{
    "public": {
        "prefixes": ["VITE_", "PUSHER_"],
        "references": ["APP_NAME", "CI_TOKEN"]
    }
}
```

- No file: `prefixes` = `Vault::PUBLIC_PREFIXES` (`VITE_`, `MIX_`), `references` = `[]`.
- `public.prefixes` (omitted = the defaults) replaces the defaults; a non-empty array of unique strings matching `/^[A-Za-z_][A-Za-z0-9_.]*$/`. `APP_` is allowed; keys are protected by the key rule above.
- `public.references`: exact names (no wildcards, never a key).
- `VaultConfig` is a `final readonly` value with `prefixes`, `references`, `problems` (everything wrong, shown by `check()`) and `exportProblems` (the subset that fails the public export: invalid JSON, a wrong type, a bad `public` section or an unknown key inside `public`). An unknown top-level key is only in `problems`, so older readers keep working when a section appears. Problems name keys and positions, never values. With problems the fallback is the default prefixes and the valid references.
- `Vault::isPublicName()` and `publicNameMessage()` are instance methods using the configured prefixes; `Vault::PUBLIC_PREFIXES` stays as the default.

The core never references framework paths: the forbidden directories (web root, public storage) are passed by the caller.

**`LayerDocument`** (`KDuma\ConfigVault\Layer`): structural model of one layer file for editors. Lines are kept byte for byte (line endings included).

```php
$doc = LayerDocument::read($vault->layerPath('production', null));   // a missing file is an empty document; ::parse($file, $content) for strings
$doc->entries();    // list<LayerEntry>: name, value, expression, section, comments, line, inlineComment
$doc->entry('A');   // ?LayerEntry: the last occurrence, as dotenv sees it
$doc->entry('A')->comment(); // ?string: comment lines above and inline, joined by "\n" (commentLines(), commentStyle(): above|inline|mixed|null)
$doc->sections();   // list<string>
$doc->etag();       // sha256 of the content, to detect concurrent changes
$doc->editable();   // false (with reason(), never a value) for invalid dotenv, unknown lines, multi-line values, repeated section names
```

Duplicate keys are allowed (the last one wins, `check()` reports them).

**Structural edits**: `VaultFileEditor::renderEdits()` returns the new content, `apply()` writes it atomically. Edits apply in order, only to editable
documents, inserted lines use the line ending of the file, and the result is verified with the dotenv parser (only the requested entries change).
Replacing an existing key keeps its indentation, `export ` prefix and trailing inline comment (`A=1 # note` becomes `A=x # note`); the legacy
`set()`/`render()` still replace the whole line. A literal value starting with `vault:` is refused. `Position::start()` and `AddSection(before:)`
insert above the comment lines directly over a section header, so those comments stay with it.

```php
$editor->apply($path, [
    new SetValue('MAIL_HOST', 'smtp.example.com', ValueMode::Literal, Position::inSection('Mail')), // existing key: replaced in place, position ignored
    new SetValue('APP_URL', '${SCHEME}://example.com', ValueMode::Expression),
    new SetValue('SECRET', $ciphertext, ValueMode::Ciphertext),                                       // must be a valid vault:v1 value
    new RemoveKey('OLD'),                                                                              // comment lines above it stay
    new RemoveKey('OLD2', withComments: true),                                                         // also the comment lines directly above it
    new SetComment('APP_NAME', 'App name'),                                                            // null or '' removes the comment
    new AddSection('Mail', before: 'App'),                                                             // "# == Mail =="; appended at the end without $before
    new RemoveSection('Unused'),                                                                       // only without entries
]);
```

`Position`: `end()` (default), `start()` (before the first entry, with its comments, or section header), `inSection($name)` (after its last entry),
`after($key)`. Unknown sections or keys are an error.

`SetComment($key, ?string $comment)` changes the comment of a defined key (the last occurrence when it is repeated); the value, a ciphertext included,
is not touched and no private key is needed. Style is kept: a comment that is only above the entry stays above it; otherwise one line goes inline
(`KEY=value # text`) and several lines go above the entry as `# ` lines. The same text is a no-op. `CommentText` (`prepare()` normalises and validates
the text) allows valid UTF-8 without control characters, at most 20 lines, 500 characters per line and 2000 in total, and no line that looks like
a section header. Error messages never contain the text.

**`VaultMatrix`** (`KDuma\ConfigVault\Matrix`): names x layers for a spreadsheet-like editor, built without any private key.

```php
$matrix = VaultMatrix::build($vault);
$matrix->columns();                       // default, then each environment followed by its variants: id, env, variant, file, exists, etag, editable, reason
$matrix->rows();                          // MatrixRow: name, section, comments, in the row order described above
$cell = $matrix->cell('MAIL_HOST', 'production.web');   // MatrixCell: state (plain|encrypted|inherited|missing), value, expression, kid, fingerprint, inheritedFrom, binary, comment
json_encode($matrix->toArray());
```

Inheritance is `{env}.{variant}` -> `{env}` -> `default`. Only plain values are exposed (`value`); encrypted cells carry `kid` and `fingerprint` only, so the model
cannot leak a secret. A plain value that is not valid UTF-8 has `value = null` and `binary = true` (the fingerprint is kept, inherited cells too); the editor shows it read-only and
refuses (422) to set or remove such a key, so its bytes are never overwritten through the editor. A layer that cannot be read is a column with `editable = false` and a `reason`, and contributes no values.

Also: `VaultFileEditor` (comment-preserving edits and the round-trip check), `AtomicFile` (write through a temp file with the final mode), `VaultException`
(messages contain key names and paths, never values or keys).

## Editor

`KDuma\ConfigVault\Editor\Editor::run(Vault $vault, EditorOptions $options, callable $say, ?KeyResolver $keys = null): int` serves a local web editor (a spreadsheet of names x layers) until it is quit,
idle or interrupted. It blocks the process and returns the exit code (0). `$say` receives the start URL and the final "stopped" line, nothing else is ever output.

```php
use KDuma\ConfigVault\Editor\{Editor, EditorOptions};

exit(Editor::run(new Vault('vault'), new EditorOptions(port: 0, idleSeconds: 900), fn (string $line) => print $line."\n"));
```

The commands `vault:edit` (Laravel package) and `edit` (CLI) wrap it. The static UI lives in `resources/editor/` (plain HTML/JS/CSS, no build step, no CDN).

Comments are shown under the value of each cell (of the layer's own entry; inherited cells show the comment of the layer they come from). The 💬 button of a
cell edits its comment; a new variable or a cell without its own value can take a comment with its value. A comment is public text: it is never encrypted.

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
- Secrets are write-only by default: no plaintext of an encrypted value and no private key is ever sent to the browser. A new secret travels once from the browser to the process, is encrypted there
  with the public key of the environment and never echoed; the UI only shows `kid` and a fingerprint. Revealing is opt-in, see below.
- Saving is a preview/save flow: changes are rendered per file (comments preserved), compared by etag with the files on disk (409 when they changed), and the result is validated with
  `Vault::check()` on a temporary copy (without any private key; the checks before and after the edit see the same files, symbolic links to layer files are left out, `.gitignore` and `*.public.key` are read by content);
  only problems introduced by the change block the save (422). A save is all-or-nothing across files: under an exclusive lock on `vault/.vault-lock` (gitignored by `.vault-*`, never deleted) the etags are checked
  again, every file is staged in a temporary file and then renamed; when a rename fails the files already replaced are restored and the save fails with "nothing was saved". Concurrent saves are serialised by the lock,
  the later one gets a 409. The UI saves exactly the changes that the shown preview was made from: any change of the queue after the preview closes it and requires a new preview.

### Reveal (opt-in)

`KDuma\ConfigVault\Editor\CellRevealer` (`new CellRevealer($vault, $keyResolver, ?$onReveal)`, `reveal(string $column, string $name): string`) is the single place that decrypts one cell; the web editor and the terminal UI (`vault:tui --reveal`) both use it. It accepts only a column of the matrix (never `default`), refuses a symbolic link, decrypts only the column's own encrypted entry (an inherited value must be revealed in the column that defines it) and its messages never contain values.

`new EditorOptions(reveal: true, keyTtlSeconds: 300)` plus a `KeyResolver` passed to `Editor::run()` (`reveal` without one throws `InvalidArgumentException`;
the commands pass `--reveal` / `--key-ttl=MIN` through). Without `reveal` the route `POST /api/reveal` does not exist (404, exactly like any unknown route).

- A reveal decrypts exactly one entry: the encrypted value in the column's own layer file, with the key from `KeyResolver::resolve($env)`. Inherited cells must be revealed in the column
  that defines them; plain, missing and `default` cells and a missing key are 422 (messages never contain values). The plaintext is only in that one `200 {column, name, value}` response
  (`Cache-Control: no-store`); it is never in the matrix, a preview, the CSV export, a log line or an error. Private keys are never sent.
- The one-shot reveal key: `/api/matrix` returns `reveal: true|false` and, only in the first matrix response of the editor session, a random `revealKey` (32 bytes, base64url). Every
  reveal needs it in the `X-Vault-Reveal` header (`hash_equals`; missing or wrong is 403 with an empty body). The UI keeps it in memory only. Subsequent matrix responses omit the reveal key.
- Key TTL: the resolved private keys are memoized by `KeyResolver`; when `keyTtlSeconds` pass after the last reveal (checked on the server's 1 s tick) and when the editor exits (any reason),
  `KeyResolver::forget()` drops them, and the next reveal looks the key up again (so a key command runs again). PHP strings cannot be wiped reliably, the references are only dropped.
- Key commands (`VAULT_DECRYPTION_KEY_COMMAND_{ENV}`) and the age envelope (`vault/{env}.decrypt.key.age`, read with `identities.txt`, e.g. after `vault:yubikey setup`) do not block the editor: a reveal that needs one
  answers `202` and the command runs as a background job (see [Key commands, PIN and YubiKey in the browser](#key-commands-pin-and-yubikey-in-the-browser)); the UI shows "Waiting for the private key…" meanwhile.
  `KeyResolver::mayPrompt($env)` and `isResolved($env)` let front ends print a similar note.
  The stderr of age or the command goes to the terminal, so prompts are visible there, and the web editor shows it too. The timeout is 120 s by default (`new KeyResolver($dir, null, commandTimeout: 30)`); a timeout fails the job
  ("timed out after Ns") and the server keeps serving.
- Secret inputs of the UI are one-line textareas masked with CSS (`-webkit-text-security`, so Safari AutoFill does not treat them as password fields); a `type=password` input is used only as a fallback, and they carry the opt-out attributes of common password managers.

#### Key commands, PIN and YubiKey in the browser

- Sources: both prompting sources run in the background, `VAULT_DECRYPTION_KEY_COMMAND_{ENV}` and the age envelope `{env}.decrypt.key.age` (`age -d -i identities.txt`; the editor of `vault:edit` / `config-vault edit` enables it like the other vault commands),
  in the order of the resolver. `vault:yubikey` setup users get the PIN prompt in the browser. Failure messages stay source-specific (`VAULT_DECRYPTION_KEY_COMMAND_X ... failed` or `reading X.decrypt.key.age ... failed`), plus the same detail lines.
- Routes: `POST /api/reveal` answers `202 {"pending":true,"job","env"}` when the key must come from a key command or the age envelope. The page polls `POST /api/key/status {job}` (state `running|done|failed|cancelled`,
  elapsed and timeout, `log` with the command's stderr lines, optional `prompt`, `status: "waiting-device"`, on failure `error: {message, detail[], triesLeft?, locked?}`); `POST /api/key/cancel {job}` stops it.
  When the job is `done` the reveal is repeated and answered as above (200). One job at a time: another env that also needs unlocking gets `409 {"error":"key_busy"}` (envs whose key is memoized or not prompting reveal normally meanwhile; `KeyResolver::needsUnlock()`). The key routes need `X-Vault-Reveal`, CSRF and JSON like reveal.
- Prompts: the job gets a private directory (0700) with a unix socket (0600, random token), and `age-plugin-*` shims first on the PATH of the key command or of age (one per `age-plugin-*` found on PATH).
  A shim runs the dependency-free `resources/helper/prompt-helper.php` (`php -n`), which proxies the age plugin protocol between `age`/`rage` and the real plugin. Why a proxy: neither Go `age` nor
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
  messages are unchanged (`VaultException::detail()` carries the lines). The directory is removed when the job ends, is cancelled, or the editor stops.
- Fallback: on Windows, or when `PHP_BINARY` is unusable, there are no shims: the job is still async and the log is shown, but age asks in the terminal. Commands other than age/rage with a plugin
  (gpg, op, pass) keep their prompts in the terminal (the same for the envelope when age is not Go `age`/`rage`); the browser shows the live log and the hint "the key command may be waiting for input in the terminal". `vault:tui` and every other command are
  unchanged: they resolve keys synchronously and the terminal asks.
- Core API: `KeyResolver::startAsync(string $env, array $environment = []): ?KeyCommand` (the key command, else the envelope; null when nothing would prompt or the key is memoized) and
  `complete(string $env, KeyCommand $c): KeyPair` are the async path (`resolve()` is unchanged); `AgeEnvelope::start()` builds the envelope's `KeyCommand`.
  Classes: `KDuma\ConfigVault\KeyCommand`, `KDuma\ConfigVault\Editor\KeyUnlock`, `KDuma\ConfigVault\Editor\PromptBroker`.

### CSV export

The editor downloads the CSV through `fetch` so it can send the `X-Vault-Page` header with the session cookie.

`GET /api/export.csv` (always available, read-only) downloads the matrix as `vault.csv` (`text/csv; charset=utf-8`, RFC 4180 quoting, CRLF, UTF-8 without BOM): the header is
`section,name,` followed, for every column, by `<id>,<id> comment`; a cell is the plain value, `not UTF-8 fp=<fp>` (a plain value that is not valid UTF-8), `encrypted kid=<kid> fp=<fp>`, `inherited from <column>` or empty.
The comment column holds the comment of the column's own entry (lines above and inline, joined by `\n`); inherited and missing cells are empty there. Fields starting with `=`, `+`, `-`, `@`, TAB or CR get a
leading `'` (spreadsheet formula injection). Secrets are never included, not even with reveal.

### API

All routes in the table require the session cookie and the `X-Vault-Page` header. All JSON is UTF-8. `GET /`, `/app.js`, `/app.css` are the UI; anything else unknown is 404.

| Route | Description |
| --- | --- |
| `GET /api/matrix` | `{csrf, vault, matrix, problems, idleSeconds, reveal, revealKey?}` (the UI pings every `min(60, max(5, idleSeconds/3))` s while changes are queued); the matrix columns carry the etag of their file; `revealKey` only in the first response, with reveal |
| `GET /api/export.csv` | the matrix as CSV (see above) |
| `POST /api/reveal` | reveal only; body `{column, name}` + header `X-Vault-Reveal` -> `{column, name, value, notUtf8?}` (`notUtf8`: the plaintext is not valid UTF-8 and `value` shows U+FFFD in place of those bytes) |
| `POST /api/preview` | body `{etags, changes}` -> `{files: [{file, diff}], problems}` |
| `POST /api/save` | same body -> `{saved, matrix}`; 409 `{error: "conflict", files}`; 422 `{error: "invalid", messages}` |
| `GET /api/ping` | keep-alive: empty `204`; counts as activity. The UI calls it every 60 s while changes are queued (and the tab is visible) and warns when the server stops answering |
| `POST /api/quit` | `{}` and the server stops |

A change is `{op: "set", column, name, value, mode: "literal"|"expression"|"secret", section?, after?}`, `{op: "remove", column, name}`, `{op: "comment", column, name, comment: string|null}` (`null` or empty removes the comment; public text, normalised and validated as in `CommentText`), `{op: "add-section", column, name, before?}` or `{op: "remove-section", column, name}` (empty sections only, else 422); `column` is `default`, `{env}` or `{env}.{variant}`.
A comment needs the key defined in that layer file, or set in the same save; within one file the comment edits run after its set and remove edits. Removing and commenting the same key in one save is rejected. Each column in the matrix carries `sections`: a list of `{name, entries, keys}` for the sections declared in that column's file, where `keys` are the variable names in the section and `entries` their count (a section is removable when it reaches 0).
In the diff of a preview, bytes that are not valid UTF-8 are shown as U+FFFD (display only). A new key without `section`/`after` is placed outside every section: after the last entry above the first section header, or (when the file has only sections) before the first header.

## Security notes

- Comments are stored in plain text in the layer files, also next to encrypted values (`A=vault:v1:... # text`), and they appear in the editor, the CSV export and `vault:list`. Never put secrets in them.
- The private key never goes into the repository in plain form (`*.decrypt.key` is git-ignored; wrap it with age if it must be stored).
- Do not pass secrets as command arguments (shell history, process list); `KeyResolver` runs the key command through a shell, the command should fetch the key, not contain it.
- The sealed box gives confidentiality for anyone with the public key, not authenticity: whoever can push to the repository can replace a value. Review changes of `vault/` like code.
- `{env}.recipients.json` is not authenticated: whoever can push can add their own recipient, and the next re-wrap by an admin would include it. Every re-wrap therefore shows the complete resulting list and asks for confirmation; review the diff of the manifest like a permission change.
- Exports and `--show`-style output contain secrets; `Exporter::write()` uses mode 0600 and the caller should refuse web-reachable directories.
- Files holding private keys or backups are written with their final mode before any content lands in them (`AtomicFile`).

## Tests

From the monorepo root (`composer install` first):

```bash
vendor/bin/pest packages/config-vault/tests
```

Plain Pest, no application. The package has its own `autoload-dev` (`KDuma\ConfigVault\Tests\`), which the monorepo root maps for development.

## Credits

- [Krystian Duma](https://github.com/kduma)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
