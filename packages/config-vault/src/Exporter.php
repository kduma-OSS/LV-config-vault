<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;

/**
 * Renders the vault as the application sees it: layers merged, decrypted, ${VAR} interpolated, as literal values.
 *
 * With an $environment (the real environment / .env the application boots with) it behaves like the boot:
 * values defined there win over the vault, also for the vault names themselves, and ${VAR} may reference them.
 * Only names of the vault entries are exported, never the rest of the environment.
 * Names in $loadedFromVault (set in the environment only because a vault was loaded into it at boot) are not
 * overrides: they are ignored entirely, they neither win over the vault nor are visible to ${VAR}.
 */
final readonly class Exporter
{
    public const array FORMATS = ['dotenv', 'json'];

    /** The environment without the names that only came from a vault. */
    private ?RepositoryInterface $environment;

    /** @param  list<string>  $loadedFromVault  names the environment holds only because a vault was loaded into it */
    public function __construct(
        private Vault $vault,
        private KeyResolver $keys,
        private VaultFileEditor $editor = new VaultFileEditor,
        ?RepositoryInterface $environment = null,
        array $loadedFromVault = [],
    ) {
        $this->environment = $environment instanceof RepositoryInterface
            ? RepositoryBuilder::createWithNoAdapters()->addReader(new EnvironmentReader($environment, $loadedFromVault))->make()
            : null;
    }

    /**
     * @param  list<string>  $only  export only names starting with one of these prefixes (all when empty; in public mode empty means
     *                              the vault's public prefixes and each one has to start with one of them)
     * @param  'dotenv'|'json'  $format
     * @param  bool  $public  the output is meant for a public JS bundle: never decrypts, throws when a selected entry is
     *                        encrypted or references something neither exported nor allowed (see {@see self::publicViolations()})
     * @param  list<string>  $allowedReferences  public mode: names a selected entry may reference without exporting them
     * @return string the file content (dotenv is verified to load back to exactly these values)
     */
    public function render(string $env, ?string $variant, array $only = [], string $format = 'dotenv', bool $public = false, array $allowedReferences = []): string
    {
        return implode('', $this->chunks($env, $variant, $only, $format, $public, $allowedReferences));
    }

    /**
     * Same as {@see self::render()}, split for streaming: one chunk per dotenv entry, a single chunk for json.
     *
     * @param  list<string>  $only
     * @param  'dotenv'|'json'  $format
     * @param  list<string>  $allowedReferences
     * @return list<string>
     */
    public function chunks(string $env, ?string $variant, array $only = [], string $format = 'dotenv', bool $public = false, array $allowedReferences = []): array
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new VaultException('Unknown --format, expected dotenv or json.');
        }

        if (! $public && $allowedReferences !== []) {
            throw new VaultException('Allowed references are only valid in public mode.');
        }

        // public mode: the effective prefixes are decided once and feed both what is checked and what is written
        $prefixes = $only;

        if ($public) {
            $config = $this->publicConfig($only);
            $prefixes = $only === [] ? $config->prefixes : $only;

            if (($violations = $this->inspectPublic($env, $variant, $prefixes, $config, $allowedReferences)['violations']) !== []) {
                throw new VaultException(implode("\n", $violations));
            }
        }

        // loaded like at boot (layers, decryption, ${VAR} interpolation) into a scratch repository
        $scratch = ArrayAdapter::create()->get();
        $builder = RepositoryBuilder::createWithNoAdapters();

        if ($this->environment instanceof RepositoryInterface) {
            $builder = $builder->addReader(new EnvironmentReader($this->environment)); // read first: the environment wins
        }

        $repository = $builder->addReader($scratch)->addWriter($scratch)->make();
        // public mode never falls back to "everything": no prefix selects nothing (only a non-public export may mean all)
        $matches = static fn (string $name): bool => (! $public && $prefixes === []) || array_any($prefixes, static fn (string $prefix): bool => str_starts_with($name, $prefix));

        // The private key is needed only when an encrypted entry is reachable from a selected one, directly or
        // through ${VAR} references. Encrypted values never interpolate, so only plain entries are followed;
        // names the environment overrides or the vault lacks end the walk.
        $entries = $this->vault->entries($env, $variant);
        $overridden = fn (VaultEntry $entry): bool => $this->environment?->has($entry->name) === true;
        $queue = array_filter($entries, fn (VaultEntry $entry): bool => $matches($entry->name) && ! $overridden($entry));
        $seen = [];
        $needsKey = false;

        while ($queue !== [] && ! $needsKey) {
            $entry = array_shift($queue);
            $seen[$entry->name] = true;

            if ($entry->encrypted) {
                $needsKey = true;

                continue;
            }

            foreach ($entry->references() as $reference) {
                if (isset($entries[$reference]) && ! isset($seen[$reference]) && ! $overridden($entries[$reference])) {
                    $queue[$reference] = $entries[$reference];
                }
            }
        }

        $lines = [];
        $expected = [];
        $values = [];

        $names = (new VaultLoader($this->vault, $repository, $needsKey && ! $public ? $this->keys : null))->load($env, $variant);

        // names the environment already defines are not loaded, the application sees the environment value
        // (never a reserved name: a layer declaring VAULT_SIGNING_KEY must not make the real seed printable)
        foreach ($entries as $name => $entry) {
            if ($this->environment?->has((string) $name) === true && ! Vault::isReservedName((string) $name)) {
                $names[] = (string) $name;
            }
        }

        foreach ($names as $name) {
            if (! $matches($name) || Vault::isReservedName($name)) {
                continue;
            }

            $value = (string) $repository->get($name);
            $values[$name] = $value;
            $lines[] = $name.'='.$this->editor->format($value)."\n";
            $expected[$name] = [$value, []];
        }

        if ($format === 'json') {
            return [json_encode((object) $values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n"];
        }

        // the same round trip check as setting a value: what we print must load to exactly these values
        $this->editor->assertEntries('export', implode('', $lines), $expected);

        return $lines;
    }

    /**
     * Public mode: why the output may not go public. A selected entry is a violation when it is encrypted; every name
     * it references through ${VAR} (transitively through plain entries) must be itself exported or listed in
     * $allowedReferences, must not be a key (APP_KEY, VAULT_DECRYPTION_KEY*, never allowed) and must not be an
     * encrypted vault entry (also when listed, also when the environment overrides it). Decided on names, not on
     * whether the environment defines a value. Names only, no values.
     *
     * @param  list<string>  $only
     * @param  list<string>  $allowedReferences  exact names that may be referenced without being exported
     * @return list<string> e.g. "VITE_DSN -> DB_PASSWORD (encrypted) would be public in the bundle"
     *
     * @throws VaultException on an invalid allow list
     */
    public function publicViolations(string $env, ?string $variant, array $only = [], array $allowedReferences = []): array
    {
        $config = $this->publicConfig($only);

        return $this->inspectPublic($env, $variant, $only === [] ? $config->prefixes : $only, $config, $allowedReferences)['violations'];
    }

    /**
     * Public mode: selected names whose exported value comes from the environment instead of the vault; that value
     * will be public. Names only.
     *
     * @param  list<string>  $only
     * @return list<string>
     */
    public function publicOverrides(string $env, ?string $variant, array $only = []): array
    {
        $config = $this->publicConfig($only);

        return $this->inspectPublic($env, $variant, $only === [] ? $config->prefixes : $only, $config, [])['overrides'];
    }

    /**
     * The vault's config for a public export; fails closed when it has a problem that decides what goes public, and
     * when an $only prefix is not one of the vault's public prefixes.
     *
     * @param  list<string>  $only
     *
     * @throws VaultException
     */
    private function publicConfig(array $only): VaultConfig
    {
        $config = $this->vault->config();

        if ($config->exportProblems !== []) {
            throw new VaultException(implode("\n", $config->exportProblems));
        }

        foreach ($only as $prefix) {
            if (! array_any($config->prefixes, static fn (string $public): bool => str_starts_with($prefix, $public))) {
                throw new VaultException(sprintf('--only=%s is not a public prefix of the vault; add it to public.prefixes in vault/config.json', $prefix));
            }
        }

        return $config;
    }

    /**
     * @param  list<string>  $prefixes  the effective public prefixes: what is selected
     * @param  list<string>  $allowedReferences
     * @return array{violations: list<string>, overrides: list<string>}
     */
    private function inspectPublic(string $env, ?string $variant, array $prefixes, VaultConfig $config, array $allowedReferences): array
    {
        PublicReferences::assertAllowList($allowedReferences);

        $allowedReferences = array_values(array_unique([...$config->references, ...$allowedReferences]));
        $entries = $this->vault->entries($env, $variant);
        $selected = array_values(array_filter(
            array_map(strval(...), array_keys($entries)),
            static fn (string $name): bool => array_any($prefixes, static fn (string $prefix): bool => str_starts_with($name, $prefix)),
        ));

        return PublicReferences::inspect($entries, $selected, $allowedReferences, $this->environment);
    }

    /** Writes the export (mode 0600, atomically). */
    public function write(string $path, #[\SensitiveParameter] string $content): void
    {
        AtomicFile::write($path, $content, 0600);
    }

    /**
     * Absolute path of the output file: the directory has to exist (nothing is created) and must not be
     * inside any of the forbidden directories (e.g. a web root).
     *
     * @param  list<string>  $forbiddenDirectories
     * @param  string|null  $workingDirectory  base of a relative $output (default: getcwd())
     * @param  string|null  $os  decides what an absolute path looks like (default: this machine)
     *
     * @throws VaultException
     */
    public static function resolveOutputPath(string $output, array $forbiddenDirectories, ?string $workingDirectory = null, ?string $os = null): string
    {
        $path = AbsolutePath::is($output, $os) ? $output : ($workingDirectory ?? (string) getcwd()).'/'.$output;
        $dir = realpath(dirname($path));

        if ($dir === false || ! is_dir($dir) || in_array(basename($path), ['.', '..'], true)) {
            throw new VaultException('The output directory does not exist (it is not created): '.dirname($output));
        }

        $resolved = $dir.'/'.basename($path);

        foreach ($forbiddenDirectories as $forbidden) {
            $root = realpath($forbidden) ?: $forbidden;

            if (self::isInside($resolved, $root, $os)) {
                throw new VaultException('Refusing to write decrypted secrets inside public/ or storage/app/public.');
            }
        }

        return $resolved;
    }

    /**
     * Whether $path lies below the directory $root. On Windows realpath() answers with backslashes and the file system ignores case,
     * so both sides are compared with `/` separators, case-insensitively; `public-assets` is no part of `public`.
     */
    public static function isInside(string $path, string $root, ?string $os = null): bool
    {
        if (($os ?? PHP_OS_FAMILY) === 'Windows') {
            $path = strtolower(str_replace('\\', '/', $path));
            $root = strtolower(str_replace('\\', '/', $root));
        }

        return str_starts_with($path, rtrim($root, '/').'/');
    }
}
