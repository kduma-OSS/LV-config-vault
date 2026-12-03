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
- Files use dotenv syntax. phpdotenv decides what an inline comment is: `A="a # b"` is a value, but `A=abc#def` is the value `abc` with the comment `def`.
  Everything else described below is structure for editors; the loader ignores it. The structure (sections, subsections, notes, descriptions and the order of
  keys) lives **in the layer files only**, see "Structure in layer files".
- A **section** header starts a part of the file, a **subsection** header starts a part inside the current section; the entries below belong to the nearest header.
  Entries before the first header are *Unassigned* (the name is reserved for a top-level section; a subsection or heading may use it). A header is either a **banner** (the form editors write) or a
  compact marker, see the next section.
- A variable's **description** is the comment block directly above it (no blank line between), after its last commented-out `# KEY=value` line. It is shared:
  the same text in every layer that has the key. The trailing inline comment of the line (`KEY=value # text`) is the **layer note** of that file only. Both
  are read without the `#` and one optional space (`LayerEntry::description()`, `LayerEntry::note()`; the older `comment()` joins both and is deprecated).
- Removing a variable (`config-vault remove`, the editor, the TUI) or clearing its comment deletes the whole comment block directly above it, so keep file headers,
  notes and commented-out lines separated from the next entry by a blank line.

- Ciphertexts are not padded, so their length reveals the approximate length of the secret.

## Structure in layer files

The layer files are the only store of the structure; there is no separate layout file. Every layer carries the headers of the sections and subsections where
it has keys (disabled `#~` keys count), so a file stays readable on its own. `default.env` always carries the whole skeleton, empty groups included.
`default.env` also lists **every variable**, because a variable defined only in sublayers would not keep its order: a variable without a value there is a
**placeholder**, a comment line `# KEY=` (the name, `=` and nothing after it), with the shared description above it, in its canonical slot.

```
# Preamble: a comment block at the top, ended by a blank line, stays on top
FREE_KEY=1                                         <- before the first header: Unassigned


############################################################
############################################################
######################### Storage ##########################
############################################################
############################################################
# Note in **Markdown**; an empty line is written as "#"
#
# - list item
                                                   <- a blank line ends the note
# Description of STORAGE_DRIVER (may span several lines)
STORAGE_DRIVER=s3 # layer note

############################################################
########################## Images ##########################
############################################################
# Service host
IMAGES_HOST=media.example.test
#~ IMAGES_PORT=8080                                <- a disabled definition keeps its slot and description
```

- **Placeholders** (`default.env` only): a comment line matching `^#\s*KEY=\s*$` for a valid variable name is the *presence* of the key in the file: it counts for the
  order, the group, the heading run and the description above it, but it is **not** a definition (the loader ignores it, `Vault::load()` does not change), not a `#~` parked
  definition and never a commented-out candidate (`LayerDocument::commentedCandidates()`; `LayerDocument::placeholders()` lists them). In other layers such a line keeps its
  meaning (a comment, and a candidate). A line with a value (`# KEY=5`) is a candidate everywhere. In `default.env` only the first placeholder of a key counts, and
  none for a key the file defines (active or `#~`): those lines stay ordinary comments. A value set in `default.env` for a key with a placeholder replaces the
  placeholder line in place (the description stays); `VaultFileEditor` has the edits `AddPlaceholder`, `MakePlaceholder` (a definition becomes a placeholder in place)
  and `RemovePlaceholder`. The `StructureWriter` writes a placeholder (with its description) into `default.env` for every key of the document, and for every
  unassigned key, that `default.env` has no definition of, never one for a defined key, and removes the placeholder of a key that is no longer in the document or
  unassigned (the variable is gone; refused when comments of their own stand above it). A vault without `default.env` has none until a structure save creates it.
- **Banners** are what editors write: a section is a 5-line banner, a subsection a 3-line banner. Banner lines are 60 characters wide with the title centred
  and at least 3 `#` on each side; there are two blank lines before a section and one before a subsection. When reading, a run of full `#` lines (10 or more)
  around one `### Title ###` line is a section when at least two full lines are on both sides of the title and a subsection when it is one. A run with two titles
  or a title with a full line on only one side is an ordinary comment. A title line with no banner line next to it is a heading and a lone full line a separator
  (see "Headings and separators").
- **Compact markers** are read too: `# == Name ==` (section) and `# -- Name --` (subsection); the name must not start with `-`, `=` or a space, so
  `# -----` and `# =====` stay comments. The next structure write turns them into banners. Comment texts that look like a marker are refused.
- **Notes**: a comment run directly under a header that ends in a blank line is the note of the group (Markdown text, repeated in every layer that has the
  header). A run that leads straight into an entry is that entry's description. Notes and descriptions share the limits of `CommentText`: valid UTF-8, 20 lines,
  500 characters per line, 2000 in total; a description line must not look like a commented-out `KEY=value`.
- **Headings and separators** are the third level inside a group, lighter than a subsection: no collapsing, the keys still belong to the group.

  ```
  ######## Bank login ########                      <- heading: one title line (60 wide, centred, at least 3 "#" each side)
  # Note in Markdown, ended by a blank line          <- optional note, like the note of a header
                                                     <- the blank line
  BANK_USER=me
  BANK_PASS=secret

  ############################################################   <- separator: a lone full line
  BANK_ACCOUNT=1
  ```

  A heading or separator comes after a blank line. The keys after a heading up to the next heading, separator or the end of the group are its **run**; a separator
  ends the run of the heading above it. Headings and separators live in the section's own keys (before its subsections) and in subsections, in any order with the
  keys, and are part of the document (`{"heading": "Bank login", "note": "..."}`, `{"separator": true}`, see below). The same note limits as for a group note apply.
  Before the first header a lone title or full line stays an ordinary comment (a decorative top-of-file header keeps working). A heading that is invalid (empty, over 200 bytes, a control character, `==`) or repeated in its group make
  that layer's structure read-only (`structureReason()`). **Per layer**: the writer puts a heading (with its note) or a separator into a layer only when at least one
  key of its run is in that layer (active or `#~`); `default.env` carries all of them, also those whose run has no key. A key a layer adds later goes under the heading
  of its run; the editors write the heading with its note when the layer lacks it.
- **Free comments** (a comment block before a commented-out `# KEY=value` line, or one that is neither a note nor a description) and the preamble are kept: a
  free block stays with the entry below it, or at the end of its group when there is none. Lines inside notes and descriptions are never offered as commented-out candidates.
- **Order**: a section's own keys come before its subsections (the env format cannot express a section key after a subsection). The canonical order of
  sections, subsections and keys is the first layer's order (`default.env`, then each environment file sorted by name, each variant after its environment). As
  `default.env` lists every variable (placeholders included), it decides the order; the insertion rule (an item first seen in a later layer goes right after the
  nearest preceding item of that layer that is canonical already, or at the start) only applies to the keys `default.env` lacks.
- **Inline comments are always layer notes** (`LOG_CHANNEL="stack" #Main channel`), never descriptions. `VaultStructure::inlineDescriptionCandidates()` lists
  the keys without a description above them in any layer whose inline comment is the same text in every layer that has one (a key in one layer counts). Importing
  is explicit: put that text into the document as the description; the writer writes it above the key in every layer and drops every inline note identical to
  the description of its key. Differing inline comments stay notes. A differing single-line comment above a key becomes its layer note when it has none; a
  differing multi-line comment is refused with a `StructureConflict` naming the key and the file.
- **Read-only structure**: a layer whose values cannot be edited structurally (see `LayerDocument::editable()`), a duplicate key, a key that is both defined and
  disabled, a repeated subsection, a subsection before the first section or a top-level section named `Unassigned` make that layer's structure read-only
  (`LayerDocument::structureReason()`); its values can still be read and, apart from `reason()`, edited.
- **Drift** is a warning, never a `check()` problem. `VaultStructure::drift()` returns stable strings without values or texts:
  `KEY is in "A" in default.env but in "B" in production.env`, `KEY has a different description in production.env`, `production.env: key order differs`,
  `production.env: group order differs`, `KEY is missing from default.env` (only when `default.env` exists; a structure save adds the placeholder), `note of "Storage" differs in production.env`, `note of heading "Bank login" in "Mail / Smtp" differs in production.env`
  and `production.env: structure is read-only (<reason>)`. The order of keys, headings and separators together is `key order differs`.

`VaultStructure::document()` returns the merged structure as a document (only real groups; the keys that belong to no group are `VaultStructure::unassigned()`; keys that a document does not list stay in that zone when it is written):

```json
{
  "version": 1,
  "sections": [
    { "name": "Storage", "note": "Where files go", "items": [
      { "key": "FILESYSTEM_IMAGES", "description": "Image filesystem" },
      { "group": "FTP", "note": "Import server", "items": [
        { "key": "FILESYSTEM_FTP_HOST", "description": "Import server" },
        { "heading": "Login", "note": "Account of the import server" },
        { "key": "FILESYSTEM_FTP_USER" },
        { "separator": true },
        { "key": "FILESYSTEM_FTP_PASSIVE" }
      ] }
    ] }
  ]
}
```

Each key can appear once; a section's own items (keys, headings, separators) are listed before its groups; groups contain keys, headings and separators. A heading name
is unique within its group (not empty, at most 200 bytes, no control character, no `==`). `Layout::parse()` validates such a document (`note` on sections and
groups, multi-line descriptions within the `CommentText` limits, unknown fields rejected, the section name `Unassigned` reserved; headings with an optional note and `{"separator": true}`). `LayoutDraft` moves keys relative to the other
keys and leaves the headings and separators where they are. `VaultFileEditor` has `AddHeading` and `Position::afterHeading()` to put a new key under a heading.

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
$doc->entries();    // list<LayerEntry>: name, value, expression, section, subsection, comments, description lines, line, inlineComment
$doc->entry('A');   // ?LayerEntry: the last occurrence, as dotenv sees it
$doc->entry('A')->description(); // ?string: the comment block above the entry (shared description), lines joined by "\n"
$doc->entry('A')->note();        // ?string: the trailing "# note" of the entry line (layer note)
$doc->entry('A')->comment();     // deprecated: lines above and inline, joined by "\n" (commentLines(), commentStyle())
$doc->sections();   // list<string> (sections only); groups() gives every header with its note, blocks and free comments, preamble() the top comment block
$doc->structureReason(); // ?string: why the structure cannot be rewritten (see "Structure in layer files")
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

`SetDescription($key, ?string $description)` replaces only the comment block directly above the entry (several lines allowed, same limits and the same
no-op rule); `SetNote($key, ?string $note)` replaces only the trailing `# note` of the entry line (one line). Neither touches the value, and `VaultWriter::describe($key,
$description)` applies the first to every layer file that defines the key (all files are checked before any is replaced), `VaultWriter::note($layer, $key, $note)` the second
to one layer (`default`, `production` or `production.web`). `Position::inSection()` adds a key after the section's own keys (before its subsections) and after its note.

**`VaultStructure`** (`KDuma\ConfigVault\Structure`): the structure merged from every layer file, see "Structure in layer files".

```php
$structure = $vault->structure();     // or VaultStructure::fromDocuments(['default.env' => $doc, ...]) for parsed layers
$structure->document();               // the layout document: sections, notes, key order and descriptions
$structure->drift();                  // list<string> warnings, [] when every layer carries the same structure
$structure->writable();               // false when a layer is read-only for structure (or a symlink); reason() says why
$structure->etags();                  // layer file name => sha256 of its content
$structure->files();                  // layer file names in layer order; descriptions(): key => description
```

**`StructureWriter`**: renders layers in the canonical form of a document (banners, notes, descriptions, canonical order). Entry lines are reused byte for byte, line
endings are kept per line, and each rendered layer is verified (same values, same non-structural lines, the canonical structure when parsed again, stable on a second render);
any violation throws.

```php
$writer = new StructureWriter;
$writer->render($layerDocument, $structure->document());   // one layer's new content (default.env gets every group, other layers only the groups they use)
$writer->renderAll($vault, $document);                       // path => content of the files that would change (default.env is created when missing)
$writer->write($vault, $document);                           // stages every file, then replaces them; returns the files written
```

`render()` throws a `StructureConflict` (key and file) for a multi-line comment that differs from the description, and a `VaultException` for a layer with a
structure reason or a key the document does not know. The optional third argument is the descriptions the layers had before the document was edited, so a layer
that still carries the old text is replaced instead of kept as a layer note.

### Signed manifests

The sealed box gives confidentiality, not authenticity. `KDuma\ConfigVault\Signing` adds Ed25519 signatures (libsodium, pure PHP) over a canonical manifest of each environment, so tampering shows before the vault is loaded.

```php
use KDuma\ConfigVault\Signing\{SigningKey, TrustedKeys, ManifestSigner, ManifestVerifier, SignaturePolicy, SignatureStatus};

$key = SigningKey::generate();                                   // or SigningKey::fromSeed($base64Seed); publicKey(), keyId(), sign()
(new ManifestSigner($vault))->sign('production', $key);          // writes vault/production.sig; no-op when already signed by this key
$result = (new ManifestVerifier($vault))->verify('production', TrustedKeys::fromString($key->publicKey()));
$result->status;                                                 // SignatureStatus: Valid, Missing, Stale, Untrusted, Invalid
$result->signedBy;                                               // key id of the trusted key that verified (Valid only)

$policy = new SignaturePolicy($vault, static fn (string $name): mixed => $_SERVER[$name] ?? null);
$policy->check('production', warn: fn (string $message) => error_log($message)); // honours VAULT_SIGNATURE_MODE
```

- **Scope.** The manifest holds the environment name, every parsed entry of `default.env`, `{env}.env` and each `{env}.{variant}.env` (sorted by name within a layer, duplicates included in their file order; names and values base64, with the `${VAR}` positions; an empty `default.env` is left out), the hash of `config.json` and `{env}.recipients.json` (CRLF normalised) and the trimmed `{env}.public.key`. Comments and blank lines are not part of it, and neither is anything presentational that lives in comments: sections, groups, headings, separators, descriptions, notes, and disabled definitions (`#~ KEY=value`), which are not loaded and so are not signed. Disabling or restoring a definition changes the parsed entries and so makes the signature stale; editing a heading, a note, a description or the position of a variable does not (a `${VAR}` reference cycle is loaded in name order, so the order of the lines never changes what is loaded). Changing a value, adding or removing an entry, reordering the definitions of one name, or touching any of those files makes the signature stale. The signed bytes are pinned by a golden test.
- **`vault/{env}.sig`** is pretty JSON: `{"version": 1, "manifest_sha256": "<hex>", "signatures": [{"kid", "signature", "signed_at"}]}`, parsed strictly (unknown or duplicate keys, wrong lengths and more than 16 signatures are rejected). `manifest_sha256` is only a hint that tells *stale* from *invalid*; it is never trusted. `signed_at` is not authenticated and informational. The `kid` (first 8 hex of the sha256 of the public key) is display-only: every signature is tried under every trusted key.
- **Verifier order:** no file is `Missing`, a malformed file `Invalid`, a signature that verifies under any trusted key `Valid`, a different manifest hash `Stale`, no trusted `kid` `Untrusted`, anything else `Invalid`. `hint($env)` looks at the files only: its `Valid` merely means "the recorded hash matches", is unverified, and must never be shown as signed.
- **Trust anchor.** `VAULT_SIGNING_PUBLIC_KEYS` (comma-separated base64 public keys) and `VAULT_SIGNATURE_MODE` (`off`, `warn`, `enforce`; unset means `off`) are read from the real environment only; `Vault::check()` flags them, and `VAULT_SIGNING_KEY*`, inside a layer. The mode fails closed: a non-string value (`true`, `false`) or an unknown one is an error, and `enforce` without a usable anchor throws. The signing key lives in `vault/signing.key` (git-ignored; `Vault::ensureGitignore([Vault::SIGNING_KEY_PATTERN])`) or `signing.key.age`.
- Re-signing after any change to the vault drops the old signatures; sealed boxes and age envelopes are random, so a re-wrap makes the environment stale.

Also: `VaultFileEditor` (comment-preserving edits and the round-trip check), `AtomicFile` (write through a temp file with the final mode), `VaultException`
(messages contain key names and paths, never values or keys).

## Security notes

- Comments are stored in plain text in the layer files, also next to encrypted values (`A=vault:v1:... # text`), and they appear in the CLI's editor and TUI, the CSV export and `config-vault show`. Never put secrets in them.
- The private key never goes into the repository in plain form (`*.decrypt.key` is git-ignored; wrap it with age if it must be stored).
- Do not pass secrets as command arguments (shell history, process list); `KeyResolver` runs the key command through a shell, the command should fetch the key, not contain it.
- The sealed box gives confidentiality for anyone with the public key, not authenticity: whoever can push to the repository can replace a value. Review changes of `vault/` like code, or sign the vault (see Signed manifests); a signature does not stop a rollback to an older signed state or a replay between projects that share a signer and an environment name.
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
