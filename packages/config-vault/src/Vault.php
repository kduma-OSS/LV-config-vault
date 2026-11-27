<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Entry;
use Dotenv\Parser\Parser;

final readonly class Vault
{
    /** Allowed characters of environment and variant names (and of the file names built from them). */
    private const string NAME_PATTERN = '[A-Za-z0-9_-]+';

    public function __construct(private string $directory) {}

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

    public static function isPublicName(string $name): bool
    {
        return array_any(self::PUBLIC_PREFIXES, static fn (string $prefix): bool => str_starts_with($name, $prefix));
    }

    public static function publicNameMessage(string $name): string
    {
        return sprintf('%s would be public in the JS bundle (VITE_*/MIX_* are inlined at build time); store it as a plain value.', $name);
    }

    /** Patterns the vault's own .gitignore must contain: private keys, their backups and temporary write files. */
    public const array GITIGNORE_PATTERNS = ['*.decrypt.key', '*.bak', '.vault-*'];

    public function directory(): string
    {
        return $this->directory;
    }

    /** The vault exists once it has at least one layer (*.env) or public key; a directory with only .gitignore is no vault. */
    public function exists(): bool
    {
        return (glob($this->directory.'/*.env') ?: []) !== [] || (glob($this->directory.'/*.public.key') ?: []) !== [];
    }

    /** The committed allow list of names public entries may reference ({@see PublicReferences}); not a layer file. */
    public const string PUBLIC_REFERENCES_FILE = 'public-references';

    /**
     * Names from vault/public-references (one exact name per line, blank lines and # comments ignored, whitespace
     * trimmed) and a problem per invalid line. Absent file: nothing. Never throws.
     *
     * @return array{names: list<string>, problems: list<string>}
     */
    public function publicReferenceFile(): array
    {
        $path = $this->directory.'/'.self::PUBLIC_REFERENCES_FILE;
        $content = is_file($path) ? @file_get_contents($path) : '';
        $names = [];
        $problems = [];

        if ($content === false) {
            return ['names' => [], 'problems' => [sprintf('Vault: %s cannot be read.', self::PUBLIC_REFERENCES_FILE)]];
        }

        foreach (preg_split('/\R/', $content) ?: [] as $index => $line) {
            $name = trim($line);

            if ($name === '' || $name[0] === '#') {
                continue;
            }

            if (($problem = PublicReferences::allowProblem($name)) !== null) {
                // the line itself only when it is a name: anything else could carry a value (NAME=secret) or unsafe bytes
                $problems[] = self::isValidVariableName($name)
                    ? sprintf('Vault: %s line %d: %s: %s', self::PUBLIC_REFERENCES_FILE, $index + 1, $name, $problem)
                    : sprintf('Vault: %s line %d: %s (one exact name per line)', self::PUBLIC_REFERENCES_FILE, $index + 1, $problem);
            } else {
                $names[$name] = true;
            }
        }

        return ['names' => array_map(strval(...), array_keys($names)), 'problems' => $problems];
    }

    /** @return list<string> the valid names of vault/public-references */
    public function publicReferences(): array
    {
        return $this->publicReferenceFile()['names'];
    }

    public function gitignorePath(): string
    {
        return $this->directory.'/.gitignore';
    }

    /** @return list<string> required patterns missing from vault/.gitignore (all of them when the file does not exist) */
    public function missingGitignorePatterns(): array
    {
        $content = is_file($this->gitignorePath()) ? (string) file_get_contents($this->gitignorePath()) : '';
        $lines = array_map(trim(...), preg_split('/\R/', $content) ?: []);

        return array_values(array_diff(self::GITIGNORE_PATTERNS, $lines));
    }

    /** Creates vault/.gitignore or appends the missing patterns (user content is kept). Call before any private key is written. */
    public function ensureGitignore(): void
    {
        $missing = $this->missingGitignorePatterns();

        if ($missing === []) {
            return;
        }

        $path = $this->gitignorePath();
        $existing = is_file($path) ? (string) file_get_contents($path) : '';
        $block = ($existing === '' ? '' : (str_ends_with($existing, "\n") ? "\n" : "\n\n"))
            .'# Config vault: private keys and write leftovers never go to git (*.decrypt.key.age may)'."\n"
            .implode("\n", $missing)."\n";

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
            $paths[] = $this->layerPath($env, $variant);
        }

        return array_values(array_filter($paths, is_file(...)));
    }

    /** The file a value for this env/variant is written to (may not exist yet). */
    public function layerPath(string $env, ?string $variant): string
    {
        if ($variant === null || $variant === '') {
            return $this->path($env.'.env', $env);
        }

        return $this->path($env.'.'.$variant.'.env', $env, $variant);
    }

    public function publicKeyPath(string $env): string
    {
        return $this->path($env.'.public.key', $env);
    }

    /**
     * Every existing layer file of the environment (no default.env), base layer first.
     *
     * @return list<string>
     */
    public function environmentLayerPaths(string $env): array
    {
        $paths = [$this->layerPath($env, null)];
        $variants = glob($this->directory.'/'.$env.'.*.env') ?: [];
        sort($variants);

        return array_values(array_filter(array_unique([...$paths, ...$variants]), is_file(...)));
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

        foreach ($this->parse($path) as $entry) {
            $raw = $entry->getValue()->map(static fn ($value): string => $value->getChars())->getOrElse('');
            $encrypted = self::isEncrypted($raw);

            if ($encrypted && KeyPair::ciphertextKeyId($raw) === null) {
                throw VaultException::invalidFile(basename($path), sprintf('%s starts with "vault:" but is not in the vault:v1:<kid>:<fp>:<base64> format', $entry->getName()));
            }

            if ($encrypted && basename($path) === 'default.env') {
                throw VaultException::invalidFile('default.env', 'it belongs to all environments and must contain plain values only; move encrypted values to {env}.env');
            }

            $entries[$entry->getName()] = new VaultEntry($entry->getName(), $raw, $encrypted, basename($path), $entry);
        }

        return $entries;
    }

    /** @return list<Entry> */
    private function parse(string $path): array
    {
        $content = is_file($path) ? file_get_contents($path) : false;

        if ($content === false) {
            throw VaultException::invalidFile(basename($path), 'cannot read file');
        }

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

        if ($variant !== null && $variant !== '' && ! is_file($this->layerPath($env, $variant))) {
            throw VaultException::unknownVariant($env, $variant);
        }
    }

    /** An environment exists once it has a base layer or a key pair. */
    public function isKnownEnvironment(string $env): bool
    {
        return is_file($this->layerPath($env, null)) || is_file($this->publicKeyPath($env));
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
                ?? throw VaultException::missingKey($env, array_map(strval(...), array_keys($encrypted)), $keys->ignoredGenericKey($env));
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
     * itself or listed in vault/public-references or in $allowedReferences (the same lists the public export uses).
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

        $file = $this->publicReferenceFile();
        $allowedReferences = array_values(array_unique([...$file['names'], ...$allowedReferences]));

        $paths = glob($this->directory.'/*.env') ?: [];
        sort($paths);
        $problems = $file['problems'];

        if ($this->exists() && ($missing = $this->missingGitignorePatterns()) !== []) {
            $problems[] = sprintf('Vault: vault/.gitignore is missing or lacks %s; private keys could be committed (generating the keys of the environment creates it).', implode(', ', $missing));
        }
        $keyIds = [];
        $sets = []; // effective layer sets to lint: "env" or "env/variant" => [env, variant]

        foreach ($paths as $path) {
            $file = basename($path);

            $classified = $this->classifyLayerFile($file);

            if ($classified === null) {
                $problems[] = sprintf('Vault: %s is not a valid layer file name ({env}.env or {env}.{variant}.env).', $file);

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

            $counts = array_count_values(array_map(static fn (Entry $e): string => $e->getName(), $this->parse($path)));

            foreach (array_keys(array_filter($counts, static fn (int $n): bool => $n > 1)) as $name) {
                $problems[] = sprintf('Vault: %s is defined more than once in %s (the last one wins).', $name, $file);
            }

            foreach ($entries as $entry) {
                if ($entry->encrypted && self::isPublicName($entry->name)) {
                    $problems[] = sprintf('Vault: %s (in %s)', self::publicNameMessage($entry->name), $file);
                }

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

        return [...$problems, ...$this->publicChainProblems(array_values($sets), $allowedReferences)];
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
     * @param  list<string>  $allowedReferences
     * @return list<string>
     */
    private function publicChainProblems(array $sets, array $allowedReferences): array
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
            $public = array_values(array_filter(array_map(strval(...), array_keys($entries)), self::isPublicName(...)));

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

        foreach (glob($this->directory.'/*.env') ?: [] as $path) {
            $classified = $this->classifyLayerFile(basename($path));

            if ($classified !== null && $classified[0] !== null) {
                $names[$classified[0]] = true;
            }
        }

        foreach (glob($this->directory.'/*.public.key') ?: [] as $path) {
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

        foreach (glob($this->directory.'/'.$env.'.*.env') ?: [] as $path) {
            $classified = $this->classifyLayerFile(basename($path));

            if ($classified !== null && $classified[0] === $env && $classified[1] !== null) {
                $variants[] = $classified[1];
            }
        }

        sort($variants);

        return $variants;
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
        $content = is_file($path) ? file_get_contents($path) : false;

        if ($content === false || trim($content) === '') {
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
