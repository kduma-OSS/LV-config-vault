# Config Vault (core)

Framework-agnostic core of the config vault: per-environment configuration kept in the repository, with plain values
readable and secrets sealed with the environment's **public** key (libsodium sealed box). Anyone can add a secret,
only the holder of the private key can read it. Decryption is plain PHP, no framework needed.

This package has no Laravel or Illuminate dependency (`php`, `ext-sodium`, `vlucas/phpdotenv`, `symfony/process`).
The Laravel integration (boot hook, Artisan commands) is [`kduma/laravel-config-vault`](../laravel-config-vault/README.md), its Vite plugin is
[`@kduma/vite-plugin-config-vault`](../vite-plugin-config-vault/README.md); a CLI can reuse the same services.

Creating keys, managing named age recipients and YubiKeys, and the interactive tools (the web editor and the terminal UI) are not part of
the core. They live in the standalone CLI [`kduma/config-vault-cli`](../config-vault-cli/README.md) (`config-vault`), which reads and writes the same files.

Requirements: PHP 8.5+, `ext-sodium`.

## Installation

```bash
composer require kduma/config-vault
```

The package is published to a [Serverless Registry](https://opensource.duma.sh/systems/serverless-registry), not to Packagist; the public mirror needs no token.
Add it as a Composer repository first (`composer config repositories.kduma-oss composer https://oss-registry.duma.dev/composer`), see the [repository README](../../README.md#consuming-the-packages).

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
  production.decrypt.key.age  # private key wrapped with age (optional, may be committed; read by the CLI only)
  production.recipients.json  # names of the age recipients of that envelope + its sha256 (optional, committed)
  local.decrypt.key           # private key, git-ignored, chmod 600
  .gitignore                  # *.decrypt.key, *.bak, .vault-*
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
  Removing a variable (`config-vault remove`, the editor, the TUI) or clearing its comment deletes the whole comment block directly above it, so keep file headers,
  section notes and commented-out lines separated from the next entry by a blank line.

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

## Shared editor layout

Editors store shared section order, subsections and variable descriptions in the optional UTF-8 file `vault/layout.json`. To migrate an existing Storage section, open it in either editor, create the FTP subsection and move the host variable into it. Preview and save to create a document like this:

```json
{
  "version": 1,
  "sections": [
    { "name": "Storage", "items": [
      { "key": "FILESYSTEM_IMAGES", "description": "Image filesystem" },
      { "group": "FTP", "items": [
        { "key": "FILESYSTEM_FTP_HOST", "description": "Import server" }
      ] }
    ] }
  ]
}
```

Each key can appear once. A section can mix variables and groups. Groups contain variables. Descriptions are optional public text on one line (up to 500 characters). Loading and exporting use the layer files. File headers and cell comments survive layout changes. With no layout file, the editors derive sections from the layers. Older releases through 0.6.0 ignore the layout file. Keys they add appear as unassigned, and keys they remove retain their layout entry until cleaned up.

## Disabled layer definitions

Prefix a single assignment with `#~ ` to park its value in the layer. For example, `#~ FILESYSTEM_FTP_HOST=archive` lets the environment inherit a host from its parent layer. With no active parent definition the key is absent. An active variant still overrides its parent. The marker works with older dotenv loaders because the whole line is a comment. The editors can explicitly convert ordinary commented assignments into parked entries. The exact `#~ ` prefix is reserved for parked assignments. If a decorative comment uses the prefix, change it to a regular `# ` comment. `check` reports malformed parked assignments by file and line.

## Private key sources

`KeyResolver` looks for the private key of environment `E` (`{ENV}` = `E` upper-cased, `-` as `_`), the first match wins:

1. `VAULT_DECRYPTION_KEY_{ENV}`,
2. `VAULT_DECRYPTION_KEY_COMMAND_{ENV}`: a shell command printing the base64 key (age, YubiKey, 1Password, gpg, ...), run from the project directory,
   only when something has to be decrypted, once per resolver, 120 s timeout. stderr goes to the terminal (PIN, touch),
3. `VAULT_DECRYPTION_KEY`: used only when it matches `{env}.public.key`, otherwise ignored (`ignoredGenericKey()` tells, for error messages),
4. `vault/{env}.decrypt.key`,
5. the **key envelope** (`KeyEnvelope`), only when an interactive tool has set one with `useEnvelope()`. The CLI sets one for `vault/{env}.decrypt.key.age`
   (see the [CLI README](../config-vault-cli/README.md#the-age-envelope-and-identitiestxt)). The application boot never sets one, so the envelope never makes a server, queue worker or `artisan serve` wait for a token (a key command, source 2, still runs whatever it is configured to run).

`KeyEnvelope` is an interface (`usable()`, `decrypt()`, `start()`), so the core contains no age or YubiKey code: a tool implements it and calls
`$keys->useEnvelope($envelope)`. `useEnvelope()` forgets memoized "no key" results, so a key not found at boot can still be found by the command that enables it.
`mayPrompt($env)` tells whether resolving would run a key command or the envelope (front ends print a note first);
`promptsThrough($env)` tells which of the two (`'command'`, `'envelope'` or `null`), for a front end that can answer the envelope's prompts itself.
Both describe the configuration and ignore a memoized key (`isResolved()`, `needsUnlock()`).
Front ends that must not block use `startAsync()` and `complete()`, which hand a `KeyCommand` back to the caller; `resolve()` stays synchronous.
`forget()` drops memoized keys.

Keys from 1, 2, 4 and 5 must match `{env}.public.key` (a mismatch is an error). Variables are read through an injectable `callable(string): ?string`;
the default reads `$_SERVER`, `$_ENV` and `getenv()`.

## PHP API

```php
use KDuma\ConfigVault\{Vault, KeyPair, KeyResolver, VaultLoader, Exporter, VaultWriter, VaultLister, VaultException};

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

**`Recipients`** (read-only): the named age recipients of an environment, `vault/{env}.recipients.json` (committed). It lists who the envelope
`{env}.decrypt.key.age` is wrapped for and the sha256 of that file (CRLF normalised to LF), so the list can be read back and a changed envelope is noticed:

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

`Recipients::read($path)` and `Recipients::parse($content, $file)` only parse and validate. `Recipients::consistencyProblem($env, $recipients, $envelopePath)` compares the manifest
with the envelope without any key: a manifest without envelope, a hash mismatch (an envelope changed outside the CLI, or an interrupted write or a bad merge), or a different number of
recipient stanzas (`Recipients::stanzaCount()` counts the `-> ...` lines of the age header; stanzas whose type contains "grease" are not counted, an unreadable header claims nothing).
The stanza count is what catches a manifest edited alone. `Vault::check()` reports these problems; it never writes. Changing a manifest and re-wrapping the envelope is done by the CLI
(`config-vault access`), which also prints the complete list before it writes.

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

Also: `VaultFileEditor` (comment-preserving edits and the round-trip check), `AtomicFile` (write through a temp file with the final mode), `VaultException`
(messages contain key names and paths, never values or keys).

## Security notes

- Comments are stored in plain text in the layer files, also next to encrypted values (`A=vault:v1:... # text`), and they appear in the CLI's editor and TUI, the CSV export and `config-vault show`. Never put secrets in them.
- The private key never goes into the repository in plain form (`*.decrypt.key` is git-ignored; wrap it with age if it must be stored).
- Do not pass secrets as command arguments (shell history, process list); `KeyResolver` runs the key command through a shell, the command should fetch the key, not contain it.
- The sealed box gives confidentiality for anyone with the public key, not authenticity: whoever can push to the repository can replace a value. Review changes of `vault/` like code.
- `{env}.recipients.json` is not authenticated: whoever can push can add their own recipient, and the next re-wrap by an admin would include it. The CLI shows the complete resulting list and asks for confirmation before every re-wrap; review the diff of the manifest like a permission change.
- Exports contain secrets; `Exporter::write()` uses mode 0600 and the caller should refuse web-reachable directories.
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
