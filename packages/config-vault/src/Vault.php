<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Entry;
use Dotenv\Parser\Parser;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LineKind;
use KDuma\ConfigVault\Signing\SignatureFile;
use KDuma\ConfigVault\Structure\VaultStructure;

final readonly class Vault
{
    /** Allowed characters of environment and variant names (and of the file names built from them). */
    private const string NAME_PATTERN = '[A-Za-z0-9_-]+';

    /**
     * @param  array<string, string|false|null>|null  $snapshot  file name => content (false: present but unreadable, null: over the size cap) of a
     *                                                           frozen vault, see {@see self::frozen()}; null for a live one
     */
    public function __construct(private string $directory, private ?array $snapshot = null) {}

    /** Largest file a frozen vault captures; a bigger one is not read into memory and fails when it is read through the frozen vault. */
    public const int MAX_SNAPSHOT_BYTES = 1048576;

    /**
     * A copy of this vault that reads from memory: the files the vault needs are read once, here. Every existence
     * check, listing and read of them afterwards sees exactly these bytes, whatever happens on disk. Verify a signature
     * and load from the same frozen vault, so what is loaded is what was verified.
     *
     * Without $env the whole vault is captured: every valid layer file, *.public.key, *.recipients.json, *.sig,
     * config.json and signing.key.age. With $env only what loading and verifying that environment needs: default.env,
     * {env}.env, {env}.{variant}.env, {env}.public.key, {env}.recipients.json, {env}.sig and config.json.
     *
     * Never captured: private keys (*.decrypt.key, signing.key), *.bak, dot files, anything that is not part of the
     * vault format, and files above {@see self::MAX_SNAPSHOT_BYTES} (reading one through the frozen vault throws a VaultException).
     *
     * Freezing a frozen vault returns it unchanged ($env is ignored: it cannot see more than it captured).
     * A frozen vault is read-only: the methods that write ({@see self::ensureGitignore()}) throw a LogicException.
     * Paths outside the vault directory do not exist for it.
     */
    public function frozen(?string $env = null): self
    {
        if ($this->snapshot !== null) {
            return $this;
        }

        $files = [];

        foreach (is_dir($this->directory) ? (scandir($this->directory) ?: []) : [] as $name) {
            $name = (string) $name;
            $path = $this->directory.'/'.$name;

            if (! $this->isSnapshotName($name, $env) || ! is_file($path)) {
                continue;
            }

            $size = @filesize($path);
            $files[$name] = $size !== false && $size > self::MAX_SNAPSHOT_BYTES ? null : @file_get_contents($path);
        }

        return new self($this->directory, $files);
    }

    private function isSnapshotName(string $name, ?string $env): bool
    {
        if ($name === '' || $name[0] === '.') {
            return false;
        }

        if ($name === 'config.json') {
            return true;
        }

        if ($env === null) {
            return str_ends_with($name, '.env')
                ? $this->classifyLayerFile($name) !== null
                : $name === 'signing.key.age' || str_ends_with($name, '.public.key') || str_ends_with($name, '.recipients.json') || str_ends_with($name, '.sig');
        }

        if (! self::isValidName($env)) {
            return false;
        }

        if ($name === 'default.env' || in_array($name, [$env.'.env', $env.'.public.key', $env.'.recipients.json', $env.'.sig'], true)) {
            return true;
        }

        $layer = str_ends_with($name, '.env') ? $this->classifyLayerFile($name) : null;

        return $layer !== null && $layer[0] === $env;
    }

    public function isFrozen(): bool
    {
        return $this->snapshot !== null;
    }

    /**
     * Whether a regular file exists (in the snapshot of a frozen vault).
     *
     * @internal
     */
    public function fileExists(string $path): bool
    {
        if ($this->snapshot === null) {
            return is_file($path);
        }

        return $path === $this->directory.'/'.basename($path) && array_key_exists(basename($path), $this->snapshot);
    }

    /**
     * Content of a vault file; the one read every layer, config, key and manifest read goes through, so a frozen vault
     * serves them from memory.
     *
     * @internal
     *
     * @return string|null null when the file does not exist
     *
     * @throws VaultException when the file exists but cannot be read
     */
    public function readFile(string $path): ?string
    {
        if (! $this->fileExists($path)) {
            return null;
        }

        $content = $this->snapshot === null ? @file_get_contents($path) : $this->snapshot[basename($path)];

        if ($content === null) {
            throw VaultException::invalidFile(basename($path), sprintf('file is larger than %d bytes', self::MAX_SNAPSHOT_BYTES));
        }

        if ($content === false) {
            throw VaultException::invalidFile(basename($path), 'cannot read file');
        }

        return $content;
    }

    /**
     * A layer file as a document, read through readFile() (so a frozen vault serves the snapshot): a missing file is an empty document.
     *
     * @internal
     *
     * @throws VaultException when the file exists but cannot be read
     */
    public function readDocument(string $path): LayerDocument
    {
        return LayerDocument::parse(basename($path), $this->readFile($path) ?? '');
    }

    public static function isValidName(string $name): bool
    {
        return preg_match('/^'.self::NAME_PATTERN.'\z/', $name) === 1;
    }

    /** Variable names accepted for writing. */
    public static function isValidVariableName(string $name): bool
    {
        return preg_match('/^[A-Z_][A-Z0-9_]*\z/', $name) === 1;
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, 'vault:'); // anything with this prefix is a ciphertext, a malformed one is an error
    }

    /** Names with these prefixes are inlined into the JS bundle by Vite/Mix, so they can never be secret. */
    public const array PUBLIC_PREFIXES = ['VITE_', 'MIX_'];

    /**
     * Whether the name starts with one of the vault's public prefixes (vault/config.json, the defaults without it).
     * Reads the file on every call; hold {@see self::config()} yourself when asking in a loop.
     */
    public function isPublicName(string $name): bool
    {
        return self::startsWithAny($name, $this->config()->prefixes);
    }

    /** @param  list<string>  $prefixes */
    private static function startsWithAny(string $name, array $prefixes): bool
    {
        return array_any($prefixes, static fn (string $prefix): bool => str_starts_with($name, $prefix));
    }

    /** @param  list<string>|null  $prefixes  the vault's public prefixes (read from the config when null) */
    public function publicNameMessage(string $name, ?array $prefixes = null): string
    {
        return sprintf(
            '%s would be public in the JS bundle (%s are inlined at build time); store it as a plain value.',
            $name,
            implode('/', array_map(static fn (string $prefix): string => $prefix.'*', $prefixes ?? $this->config()->prefixes)),
        );
    }

    /** Patterns the vault's own .gitignore must contain: private keys, their backups and temporary write files. */
    public const array GITIGNORE_PATTERNS = ['*.decrypt.key', '*.bak', '.vault-*'];

    /** Gitignore pattern of the plaintext signing key (vault/signing.key); signing.key.age may be committed. */
    public const string SIGNING_KEY_PATTERN = 'signing.key';

    /** Names that belong to the real environment; a layer must not define them (the trust anchor and keys cannot come from the vault). */
    private const array RESERVED_NAMES = ['VAULT_SIGNATURE_MODE', 'VAULT_SIGNING_PUBLIC_KEYS', 'VAULT_LOADED'];

    /** VAULT_SIGNATURE_MODE, VAULT_SIGNING_PUBLIC_KEYS, VAULT_SIGNING_KEY*, VAULT_DECRYPTION_KEY* and VAULT_LOADED: the real environment's, never the vault's. */
    public static function isReservedName(string $name): bool
    {
        return in_array($name, self::RESERVED_NAMES, true) || KeyResolver::isKeyVariable($name);
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /** The vault exists once it has at least one layer (*.env) or public key; a directory with only .gitignore is no vault. */
    public function exists(): bool
    {
        return $this->filesEndingWith('.env') !== [] || $this->filesEndingWith('.public.key') !== [];
    }

    /** The structure (sections, notes, key order, descriptions) merged from every layer file. */
    public function structure(): VaultStructure
    {
        return VaultStructure::read($this);
    }

    /** The committed vault settings (public prefixes and allowed references); not a layer. */
    public const string CONFIG_FILE = 'config.json';

    /**
     * vault/config.json, read fresh on every call (never cached: the vault is a long-lived object and the file is
     * edited by hand). Never throws; see {@see VaultConfig} for the problems and the fallbacks.
     */
    public function config(): VaultConfig
    {
        try {
            $content = $this->readFile($this->directory.'/'.self::CONFIG_FILE);
        } catch (VaultException) {
            return VaultConfig::unreadable();
        }

        return $content === null ? VaultConfig::defaults() : VaultConfig::parse($content);
    }

    /** @throws \LogicException on a frozen vault (read-only) */
    public function assertWritable(): void
    {
        if ($this->snapshot !== null) {
            throw new \LogicException('A frozen vault is read-only.');
        }
    }

    public function gitignorePath(): string
    {
        return $this->directory.'/.gitignore';
    }

    /**
     * @param  list<string>  $extraPatterns  required in addition to GITIGNORE_PATTERNS
     * @return list<string> required patterns missing from vault/.gitignore (all of them when the file does not exist)
     */
    public function missingGitignorePatterns(array $extraPatterns = []): array
    {
        $content = is_file($this->gitignorePath()) ? (string) file_get_contents($this->gitignorePath()) : '';
        $lines = array_map(trim(...), preg_split('/\R/', $content) ?: []);

        return array_values(array_diff([...self::GITIGNORE_PATTERNS, ...$extraPatterns], $lines));
    }

    /**
     * Creates vault/.gitignore or appends the missing patterns (user content is kept). Call before any private key is written.
     *
     * @param  list<string>  $extraPatterns  patterns to require in addition to GITIGNORE_PATTERNS (e.g. SIGNING_KEY_PATTERN)
     */
    public function ensureGitignore(array $extraPatterns = []): void
    {
        $this->assertWritable();
        $missing = $this->missingGitignorePatterns($extraPatterns);

        if ($missing === []) {
            return;
        }

        $path = $this->gitignorePath();
        $existing = is_file($path) ? (string) file_get_contents($path) : '';
        $header = '# Config vault: private keys and write leftovers never go to git (*.decrypt.key.age may)';
        // Patterns added later (signing.key) join the existing block instead of repeating its header.
        $block = str_contains($existing, $header)
            ? (str_ends_with($existing, "\n") ? '' : "\n").implode("\n", $missing)."\n"
            : ($existing === '' ? '' : (str_ends_with($existing, "\n") ? "\n" : "\n\n")).$header."\n".implode("\n", $missing)."\n";

        AtomicFile::write($path, $existing.$block, 0644);
    }

    /**
     * Existing layer files, lowest priority first.
     *
     * @return list<string>
     */
    public function layerPaths(string $env, ?string $variant): array
    {
        $paths = [$this->defaultPath()];
        $paths[] = $this->path($env.'.env', $env);

        if ($variant !== null && $variant !== '') {
            $variantPath = $this->layerPath($env, $variant); // validates the name first: a bad one is an error, not "no variant"

            // Only a variant the directory listing names exactly (variants()): on a case-insensitive filesystem is_file()
            // would also find DEV.eu.env for dev/eu, a file the signed manifest does not list, so it must not be loaded.
            if ($this->hasVariant($env, $variant)) {
                $paths[] = $variantPath;
            }
        }

        return array_values(array_filter($paths, $this->fileExists(...)));
    }

    /** Whether {env}.{variant}.env exists under exactly this name (case-sensitive, also on macOS/Windows). */
    private function hasVariant(string $env, string $variant): bool
    {
        return in_array($variant, $this->variants($env), true);
    }

    /** The file a value for this env/variant is written to (may not exist yet). */
    public function layerPath(string $env, ?string $variant): string
    {
        if ($variant === null || $variant === '') {
            return $this->path($env.'.env', $env);
        }

        return $this->path($env.'.'.$variant.'.env', $env, $variant);
    }

    /** The committed signature file of the environment (see {@see SignatureFile}); may not exist. */
    public function signaturePath(string $env): string
    {
        return $this->path($env.'.sig', $env);
    }

    public function publicKeyPath(string $env): string
    {
        return $this->path($env.'.public.key', $env);
    }

    /** The committed manifest of the named age recipients of the environment (see {@see Recipients}). */
    public function recipientsPath(string $env): string
    {
        return $this->path($env.'.recipients.json', $env);
    }

    /**
     * Every existing layer file of the environment (no default.env), base layer first, then the variants sorted. Only
     * valid layer file names count (see {@see self::variants()}), exactly the files the loader can load; a file such
     * as `dev.a.b.env` is not a layer and is left out (check() reports it). Directory scan, not glob(): a vault path
     * with glob metacharacters (`[1]`) must not hide a layer.
     *
     * @return list<string>
     */
    public function environmentLayerPaths(string $env): array
    {
        $paths = [$this->layerPath($env, null)];

        foreach ($this->variants($env) as $variant) {
            $paths[] = $this->layerPath($env, $variant);
        }

        return array_values(array_filter($paths, $this->fileExists(...)));
    }

    public function defaultPath(): string
    {
        return $this->path('default.env');
    }

    /**
     * @return array<string, VaultEntry> merged, in order of first appearance
     */
    public function entries(string $env, ?string $variant): array
    {
        $merged = [];

        foreach ($this->layerPaths($env, $variant) as $path) {
            $merged = array_replace($merged, $this->readLayer($path));
        }

        return $merged;
    }

    /**
     * Entries of a single layer file. default.env is shared by all environments, so it may hold plain values only.
     *
     * @return array<string, VaultEntry>
     */
    public function readLayer(string $path): array
    {
        $entries = [];

        foreach ($this->parseLayer($path) as $entry) {
            $entries[$entry->getName()] = $this->toVaultEntry($entry, basename($path));
        }

        return $entries;
    }

    /** @return array<string, VaultEntry> */
    public function readDisabledLayer(string $path): array
    {
        [$entries, $problems] = $this->disabledLayer($path);

        if ($problems !== []) {
            throw new VaultException($problems[0]);
        }

        return $entries;
    }

    /** @return array{array<string, VaultEntry>, list<string>} */
    private function disabledLayer(string $path): array
    {
        $document = $this->readDocument($path);
        $entries = [];
        $problems = [];
        $seen = [];

        foreach ($document->lines() as $index => $line) {
            if ($line->kind !== LineKind::Disabled) {
                continue;
            }

            if ($line->name === null) {
                $problems[] = VaultException::invalidFile($document->file(), sprintf('invalid disabled assignment on line %d', $index + 1))->getMessage();

                continue;
            }

            if (isset($seen[$line->name])) {
                $problems[] = VaultException::invalidFile($document->file(), sprintf('%s has more than one disabled definition (line %d)', $line->name, $index + 1))->getMessage();

                continue;
            }

            $seen[$line->name] = true;
            $assignment = substr($line->text, strlen(LayerDocument::DISABLED_PREFIX));
            $entry = (new Parser)->parse($assignment)[0];
            try {
                $entries[$line->name] = $this->toVaultEntry($entry, $document->file());
            } catch (VaultException $e) {
                $problems[] = sprintf('%s (disabled assignment on line %d)', $e->getMessage(), $index + 1);
            }
        }

        return [$entries, $problems];
    }

    private function toVaultEntry(Entry $entry, string $file): VaultEntry
    {
        $raw = $entry->getValue()->map(static fn ($value): string => $value->getChars())->getOrElse('');
        $encrypted = self::isEncrypted($raw);

        if ($encrypted && KeyPair::ciphertextKeyId($raw) === null) {
            throw VaultException::invalidFile($file, sprintf('%s starts with "vault:" but is not in the vault:v1:<kid>:<fp>:<base64> format', $entry->getName()));
        }

        if ($encrypted && $file === 'default.env') {
            throw VaultException::invalidFile('default.env', 'it belongs to all environments and must contain plain values only; move encrypted values to {env}.env');
        }

        return new VaultEntry($entry->getName(), $raw, $encrypted, $file, $entry);
    }

    /**
     * Every dotenv entry of a layer file in file order (duplicates included): the one parse readLayer() and the
     * signed manifest share, so both see exactly the same entries.
     *
     * @internal
     *
     * @return list<Entry>
     *
     * @throws VaultException when the file is unreadable or not valid dotenv
     */
    public function parseLayer(string $path): array
    {
        $content = $this->readFile($path) ?? throw VaultException::invalidFile(basename($path), 'cannot read file');

        try {
            return (new Parser)->parse($content);
        } catch (InvalidFileException $e) {
            throw VaultException::dotenvSyntax(basename($path), $e);
        }
    }

    /** Fails loudly where the vault is meant to be loaded: unknown environment or a variant without a file. */
    public function assertLoadable(string $env, ?string $variant): void
    {
        if ($env === 'default') {
            throw VaultException::invalidName('environment', $env);
        }

        if (! $this->isKnownEnvironment($env)) {
            throw VaultException::unknownEnvironment($env);
        }

        if ($variant !== null && $variant !== '' && (! $this->fileExists($this->layerPath($env, $variant)) || ! $this->hasVariant($env, $variant))) {
            throw VaultException::unknownVariant($env, $variant);
        }
    }

    /** An environment exists once it has a base layer or a key pair. */
    public function isKnownEnvironment(string $env): bool
    {
        return $this->fileExists($this->layerPath($env, null)) || $this->fileExists($this->publicKeyPath($env));
    }

    /**
     * The one place that decrypts: plaintext of every entry (plain ones as they are). The private key is
     * looked up only when something is encrypted.
     *
     * @param  array<string, VaultEntry>  $entries
     * @return array<string, string> name => plaintext
     */
    public function decrypt(string $env, array $entries, KeyResolver $keys): array
    {
        $encrypted = array_filter($entries, static fn (VaultEntry $entry): bool => $entry->encrypted);
        $key = null;

        if ($encrypted !== []) {
            $key = $keys->resolve($env)
                ?? throw VaultException::missingKey($env, array_map(strval(...), array_keys($encrypted)), $keys->ignoredGenericKey($env), $keys->envelopeHint($env));
        }

        return array_map(
            static fn (VaultEntry $entry): string => $key !== null && $entry->encrypted ? $key->open($env, $entry->name, $entry->rawValue) : $entry->rawValue,
            $entries,
        );
    }

    /**
     * Problems found without any private key: unreadable layers, encrypted values in default.env,
     * ciphertexts of another key than the current {env}.public.key, bad file names.
     *
     * Public names are checked against {@see PublicReferences}: what they reference through ${VAR} has to be exported
     * itself or listed in public.references of vault/config.json or in $allowedReferences (the same lists the public export uses).
     *
     * @param  list<string>  $allowedReferences  exact names a public entry may reference without being public itself
     * @return list<string>
     *
     * @throws VaultException on an invalid allow list
     */
    public function check(?string $env = null, array $allowedReferences = []): array
    {
        PublicReferences::assertAllowList($allowedReferences);

        if ($env !== null) {
            $this->assertLoadable($env, null);
        }

        $config = $this->config();
        $allowedReferences = array_values(array_unique([...$config->references, ...$allowedReferences]));

        $paths = $this->filesEndingWith('.env');
        $problems = $config->problems;

        if ($this->exists() && ($missing = $this->missingGitignorePatterns()) !== []) {
            $problems[] = sprintf('Vault: vault/.gitignore is missing or lacks %s; private keys could be committed (generating the keys of the environment creates it).', implode(', ', $missing));
        }

        if ((is_file($this->directory.'/signing.key') || is_file($this->directory.'/signing.key.age')) && $this->missingGitignorePatterns([self::SIGNING_KEY_PATTERN]) === [self::SIGNING_KEY_PATTERN]) {
            $problems[] = 'Vault: vault/.gitignore lacks signing.key although the vault has a signing key; the plaintext key could be committed.';
        }

        $keyIds = [];
        $sets = []; // effective layer sets to lint: "env" or "env/variant" => [env, variant]

        foreach ($paths as $path) {
            $file = basename($path);

            $classified = $this->classifyLayerFile($file);

            if ($classified === null) {
                $problems[] = sprintf('Vault: %s is not a valid layer file name ({env}.env or {env}.{variant}.env).', VaultException::safeName($file));

                continue;
            }

            [$layerEnv, $layerVariant] = $classified;

            if ($layerEnv !== null) {
                $sets[$layerEnv] ??= [$layerEnv, null];

                if ($layerVariant !== null) {
                    $sets[$layerEnv.'/'.$layerVariant] = [$layerEnv, $layerVariant];
                }
            }

            if ($env !== null && $layerEnv !== null && $layerEnv !== $env) {
                continue;
            }

            try {
                $entries = $this->readLayer($path);
            } catch (VaultException $e) {
                $problems[] = $e->getMessage();

                continue;
            }

            foreach (array_keys($entries) as $name) {
                if (self::isReservedName((string) $name)) {
                    $problems[] = sprintf('Vault: %s is defined in %s, but it must be set in the real environment, not in the vault.', $name, $file);
                }
            }

            $counts = array_count_values(array_map(static fn (Entry $e): string => $e->getName(), $this->parseLayer($path)));

            foreach (array_keys(array_filter($counts, static fn (int $n): bool => $n > 1)) as $name) {
                $problems[] = sprintf('Vault: %s is defined more than once in %s (the last one wins).', $name, $file);
            }

            try {
                [$disabled, $disabledProblems] = $this->disabledLayer($path);
                $problems = [...$problems, ...$disabledProblems];
            } catch (VaultException $e) {
                $disabled = [];
                $problems[] = $e->getMessage();
            }

            foreach ($entries as $entry) {
                if ($entry->encrypted && self::startsWithAny($entry->name, $config->prefixes)) {
                    $problems[] = sprintf('Vault: %s (in %s)', $this->publicNameMessage($entry->name, $config->prefixes), $file);
                }
            }

            foreach ([...array_values($entries), ...array_values($disabled)] as $entry) {
                if (! $entry->encrypted || $layerEnv === null) {
                    continue;
                }

                if (! array_key_exists($layerEnv, $keyIds)) {
                    try {
                        $keyIds[$layerEnv] = KeyPair::keyId($this->publicKey($layerEnv));
                    } catch (VaultException $e) {
                        $keyIds[$layerEnv] = null;
                        $problems[] = $e->getMessage();
                    }
                }

                $kid = KeyPair::ciphertextKeyId($entry->rawValue);

                if ($keyIds[$layerEnv] !== null && $kid !== $keyIds[$layerEnv]) {
                    $problems[] = sprintf('Vault: %s in %s was encrypted with a different key (kid %s, current %s); re-encrypt it or rotate the key.', $entry->name, $file, $kid, $keyIds[$layerEnv]);
                }
            }
        }

        $problems = [...$problems, ...$this->recipientsProblems($env), ...$this->signatureProblems($env)];

        return [...$problems, ...$this->publicChainProblems(array_values($sets), $config->prefixes, $allowedReferences)];
    }

    /**
     * Signature files that cannot be parsed (a verifier would call them Invalid).
     *
     * @return list<string>
     */
    private function signatureProblems(?string $only): array
    {
        $paths = $this->filesEndingWith('.sig');
        $problems = [];

        foreach ($paths as $path) {
            $env = substr(basename($path), 0, -strlen('.sig'));

            if (! self::isValidName($env) || $env === 'default') {
                $problems[] = sprintf('Vault: %s is not a valid signature file name ({env}.sig).', VaultException::safeName(basename($path)));

                continue;
            }

            if ($only !== null && $env !== $only) {
                continue;
            }

            try {
                SignatureFile::read($path);
            } catch (VaultException $e) {
                $problems[] = $e->getMessage();
            }
        }

        return $problems;
    }

    /**
     * Manifests of named recipients: valid file, envelope present, hash of the envelope as recorded.
     *
     * @return list<string>
     */
    private function recipientsProblems(?string $only): array
    {
        $paths = $this->filesEndingWith('.recipients.json');
        $problems = [];

        foreach ($paths as $path) {
            $env = substr(basename($path), 0, -strlen('.recipients.json'));

            if ($env === 'signing.key') { // the recipients of the signing key, not of an environment (dots cannot be in env names)
                if ($only === null) { // belongs to the vault, not to one environment
                    array_push($problems, ...$this->signingKeyRecipientsProblems($path));
                }

                continue;
            }

            if (! self::isValidName($env) || $env === 'default') {
                $problems[] = sprintf('Vault: %s is not a valid recipients manifest name ({env}.recipients.json).', VaultException::safeName(basename($path)));

                continue;
            }

            if ($only !== null && $env !== $only) {
                continue;
            }

            try {
                $recipients = Recipients::read($path);
            } catch (VaultException $e) {
                $problems[] = $e->getMessage();

                continue;
            }

            $problem = Recipients::consistencyProblem($env, $recipients, $this->directory.'/'.$env.'.decrypt.key.age');

            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * The manifest of the signing key's recipients: valid file, signing.key.age present, hash and recipient count as recorded.
     * The same checks as {@see Recipients::consistencyProblem()} with the names of the signing key.
     *
     * @return list<string>
     */
    private function signingKeyRecipientsProblems(string $path): array
    {
        try {
            $recipients = Recipients::read($path);
        } catch (VaultException $e) {
            return [$e->getMessage()];
        }

        $sync = 'config-vault access sync signing.key';
        $envelopePath = $this->directory.'/signing.key.age';

        try {
            $envelope = $this->readFile($envelopePath);
        } catch (VaultException $e) {
            return [$e->getMessage()];
        }

        if ($envelope === null) {
            return [sprintf('Vault: signing.key.recipients.json exists but signing.key.age does not (run `%s`, or generate the signing key again after deleting the manifest).', $sync)];
        }

        $problems = [];
        $stanzaMismatch = false;

        if (Recipients::hashOf($envelope) !== $recipients->envelopeSha256()) {
            $problems[] = 'signing.key.age changed outside config-vault access (hash mismatch with signing.key.recipients.json)';
        }

        $stanzas = Recipients::stanzaCount($envelope);

        if ($stanzas !== null && $stanzas !== $recipients->count()) {
            $stanzaMismatch = true;
            $problems[] = sprintf('signing.key.age is wrapped for %d recipient(s), but signing.key.recipients.json lists %d', $stanzas, $recipients->count());
        }

        if ($problems === []) {
            return [];
        }

        return ['Vault: '.implode('; ', $problems).($stanzaMismatch
            ? '. Review vault/signing.key.recipients.json and its git history (git log -p) before any re-wrap; it may have been edited to add someone.'
            : sprintf('; review the change, then run `%s`.', $sync))];
    }

    /**
     * Public references of every effective layer set, judged by {@see PublicReferences} like the public export does
     * (selected = every entry with a public name, no environment view).
     *
     * Every set is evaluated on its own, like {@see self::entries()} merges it: the environment alone, then each of its
     * variants, so a later variant cannot mask a chain of an earlier one. A problem that already shows in the
     * environment's own set is reported once, without a variant; variant sets add only what is new to them.
     * Encrypted public names are reported per layer file by check() itself.
     *
     * @param  list<array{0: string, 1: ?string}>  $sets  environment and variant of every existing layer set
     * @param  list<string>  $prefixes  the vault's public prefixes
     * @param  list<string>  $allowedReferences
     * @return list<string>
     */
    private function publicChainProblems(array $sets, array $prefixes, array $allowedReferences): array
    {
        $problems = [];
        $reported = [];

        foreach ($sets === [] ? [[null, null]] : $sets as [$env, $variant]) {
            try {
                $entries = $env === null ? $this->readLayer($this->defaultPath()) : $this->entries($env, $variant);
            } catch (VaultException) {
                continue; // unreadable layers are reported by check() itself
            }

            $label = $env === null ? '' : sprintf(' [%s]', $variant === null ? $env : $env.'/'.$variant);
            $public = array_values(array_filter(array_map(strval(...), array_keys($entries)), static fn (string $name): bool => self::startsWithAny($name, $prefixes)));

            foreach (PublicReferences::inspect($entries, $public, $allowedReferences, null, false)['violations'] as $violation) {
                if (! isset($reported[$env.'|'.$violation])) {
                    $reported[$env.'|'.$violation] = true;
                    $problems[] = sprintf('Vault: %s%s', $violation, $label);
                }
            }
        }

        return $problems;
    }

    /**
     * Environments that have a valid layer file or public key, sorted; files with invalid names are ignored (check() reports them).
     *
     * @return list<string>
     */
    public function environments(): array
    {
        $names = [];

        foreach ($this->filesEndingWith('.env') as $path) {
            $classified = $this->classifyLayerFile(basename($path));

            if ($classified !== null && $classified[0] !== null) {
                $names[$classified[0]] = true;
            }
        }

        foreach ($this->filesEndingWith('.public.key') as $path) {
            $name = substr(basename($path), 0, -strlen('.public.key'));

            if ($name !== 'default' && self::isValidName($name)) {
                $names[$name] = true;
            }
        }

        $names = array_map(strval(...), array_keys($names));
        sort($names);

        return $names;
    }

    /**
     * Variants of the environment ({env}.{variant}.env files), sorted.
     *
     * @return list<string>
     */
    public function variants(string $env): array
    {
        if (! self::isValidName($env)) {
            throw VaultException::invalidName('environment', $env);
        }

        $variants = [];

        foreach ($this->filesEndingWith('.env') as $path) {
            $classified = $this->classifyLayerFile(basename($path));

            if ($classified !== null && $classified[0] === $env && $classified[1] !== null) {
                $variants[] = $classified[1];
            }
        }

        sort($variants);

        return $variants;
    }

    /**
     * Paths of the vault directory entries whose names end with the suffix, sorted, dot files excluded (what
     * glob('*suffix') matched). Directory scan: glob() reads metacharacters of the vault path itself.
     *
     * @return list<string>
     */
    private function filesEndingWith(string $suffix): array
    {
        $names = [];

        $listing = $this->snapshot === null ? (is_dir($this->directory) ? (scandir($this->directory) ?: []) : []) : array_map(strval(...), array_keys($this->snapshot));

        foreach ($listing as $name) {
            if ($name[0] !== '.' && strlen($name) > strlen($suffix) && str_ends_with($name, $suffix)) {
                $names[] = $name;
            }
        }

        sort($names, SORT_STRING);

        return array_map(fn (string $name): string => $this->directory.'/'.$name, $names);
    }

    /**
     * @return array{0: ?string, 1: ?string}|null [environment, variant] of a layer file name; [null, null] for default.env, null for an invalid name
     */
    private function classifyLayerFile(string $file): ?array
    {
        if ($file === 'default.env') {
            return [null, null];
        }

        if (preg_match('/^('.self::NAME_PATTERN.')(?:\.('.self::NAME_PATTERN.'))?\.env\z/', $file, $m) !== 1 || $m[1] === 'default') {
            return null;
        }

        return [$m[1], ($m[2] ?? '') === '' ? null : $m[2]];
    }

    public function publicKey(string $env): string
    {
        $path = $this->publicKeyPath($env);
        $content = $this->readFile($path);

        if ($content === null || trim($content) === '') {
            throw VaultException::missingPublicKey($env);
        }

        try {
            KeyPair::keyId(trim($content));
        } catch (VaultException) {
            throw VaultException::invalidKey(sprintf('expected base64 of %d bytes', SODIUM_CRYPTO_BOX_PUBLICKEYBYTES), $env.'.public.key');
        }

        return trim($content);
    }

    public function encrypt(string $env, string $name, #[\SensitiveParameter] string $plaintext): string
    {
        return KeyPair::seal($env, $name, $plaintext, $this->publicKey($env));
    }

    private function path(string $file, ?string $env = null, ?string $variant = null): string
    {
        foreach (['environment' => $env, 'variant' => $variant] as $kind => $name) {
            if ($name !== null && ! self::isValidName($name)) {
                throw VaultException::invalidName($kind, $name);
            }
        }

        return $this->directory.'/'.$file;
    }
}
