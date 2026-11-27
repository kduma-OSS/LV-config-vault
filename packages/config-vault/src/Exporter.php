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
     * @param  list<string>  $only  export only names starting with one of these prefixes (all when empty)
     * @param  'dotenv'|'json'  $format
     * @param  bool  $public  the output is meant for a public JS bundle: never decrypts, throws when a selected entry is
     *                        encrypted or references one (see {@see self::publicViolations()})
     * @return string the file content (dotenv is verified to load back to exactly these values)
     */
    public function render(string $env, ?string $variant, array $only = [], string $format = 'dotenv', bool $public = false): string
    {
        return implode('', $this->chunks($env, $variant, $only, $format, $public));
    }

    /**
     * Same as {@see self::render()}, split for streaming: one chunk per dotenv entry, a single chunk for json.
     *
     * @param  list<string>  $only
     * @param  'dotenv'|'json'  $format
     * @return list<string>
     */
    public function chunks(string $env, ?string $variant, array $only = [], string $format = 'dotenv', bool $public = false): array
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new VaultException('Unknown --format, expected dotenv or json.');
        }

        if ($public && ($violations = $this->publicViolations($env, $variant, $only)) !== []) {
            throw new VaultException(implode("\n", $violations));
        }

        // loaded like at boot (layers, decryption, ${VAR} interpolation) into a scratch repository
        $scratch = ArrayAdapter::create()->get();
        $builder = RepositoryBuilder::createWithNoAdapters();

        if ($this->environment instanceof RepositoryInterface) {
            $builder = $builder->addReader(new EnvironmentReader($this->environment)); // read first: the environment wins
        }

        $repository = $builder->addReader($scratch)->addWriter($scratch)->make();
        $matches = static fn (string $name): bool => $only === [] || array_any($only, static fn (string $prefix): bool => str_starts_with($name, $prefix));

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
        foreach ($entries as $name => $entry) {
            if ($this->environment?->has((string) $name) === true) {
                $names[] = (string) $name;
            }
        }

        foreach ($names as $name) {
            if (! $matches($name)) {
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
     * Public mode: the chains by which a secret would end up in the output. A selected entry is a violation when it is
     * encrypted, or reaches an encrypted vault entry through ${VAR} references (transitively through plain entries),
     * whether or not the environment overrides that entry: encrypted means classified secret. Names only, no values.
     *
     * @param  list<string>  $only
     * @return list<string> e.g. "VITE_DSN -> DB_PASSWORD (encrypted) would be public in the bundle"
     */
    public function publicViolations(string $env, ?string $variant, array $only = []): array
    {
        $violations = [];

        foreach ($this->walkPublic($env, $variant, $only) as [$chain, $kind]) {
            if ($kind === 'encrypted') {
                $violations[] = implode(' -> ', $chain).' (encrypted) would be public in the bundle';
            }
        }

        return $violations;
    }

    /**
     * Public mode: names of environment-provided values (not in the vault, or overriding a plain vault entry) that
     * selected entries reference, directly or through plain vault entries. Their values will be public. Names only.
     *
     * @param  list<string>  $only
     * @return list<string> e.g. "MIX_LABEL references CI_TOKEN from the environment; its value will be public"
     */
    public function publicWarnings(string $env, ?string $variant, array $only = []): array
    {
        $warnings = [];

        foreach ($this->walkPublic($env, $variant, $only) as [$chain, $kind]) {
            if ($kind === 'environment') {
                $selected = $chain[0];
                $name = $chain[count($chain) - 1];
                $via = count($chain) > 2 ? ' (via '.implode(' -> ', array_slice($chain, 1, -1)).')' : '';
                $warnings[] = sprintf('%s references %s%s from the environment; its value will be public', $selected, $name, $via);
            }
        }

        return $warnings;
    }

    /**
     * @param  list<string>  $only
     * @return list<array{0: non-empty-list<string>, 1: 'encrypted'|'environment'}> the chain from a selected name to the offending one
     */
    private function walkPublic(string $env, ?string $variant, array $only): array
    {
        $entries = $this->vault->entries($env, $variant);
        $overridden = fn (string $name): bool => $this->environment?->has($name) === true;
        $found = [];

        foreach ($entries as $selected => $entry) {
            $selected = (string) $selected;

            if ($only !== [] && ! array_any($only, static fn (string $prefix): bool => str_starts_with($selected, $prefix))) {
                continue;
            }

            if ($entry->encrypted) {
                $found[] = [[$selected], 'encrypted'];

                continue;
            }

            if ($overridden($selected)) {
                continue; // the environment value is exported, the vault value is not used
            }

            $seen = [$selected => true];
            $queue = [[$selected]];

            while ($queue !== []) {
                $chain = array_shift($queue);

                foreach ($entries[end($chain)]->references() as $reference) {
                    if (isset($seen[$reference])) {
                        continue;
                    }

                    $seen[$reference] = true;
                    $next = [...$chain, $reference];

                    if (! isset($entries[$reference])) {
                        if ($overridden($reference)) {
                            $found[] = [$next, 'environment'];
                        }
                    } elseif ($entries[$reference]->encrypted) {
                        $found[] = [$next, 'encrypted'];
                    } elseif ($overridden($reference)) {
                        $found[] = [$next, 'environment'];
                    } else {
                        $queue[] = $next;
                    }
                }
            }
        }

        return $found;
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
     *
     * @throws VaultException
     */
    public static function resolveOutputPath(string $output, array $forbiddenDirectories, ?string $workingDirectory = null): string
    {
        $path = str_starts_with($output, '/') ? $output : ($workingDirectory ?? (string) getcwd()).'/'.$output;
        $dir = realpath(dirname($path));

        if ($dir === false || ! is_dir($dir) || in_array(basename($path), ['.', '..'], true)) {
            throw new VaultException('The output directory does not exist (it is not created): '.dirname($output));
        }

        $resolved = $dir.'/'.basename($path);

        foreach ($forbiddenDirectories as $forbidden) {
            $root = realpath($forbidden) ?: rtrim($forbidden, '/');

            if (str_starts_with($resolved, $root.'/')) {
                throw new VaultException('Refusing to write decrypted secrets inside public/ or storage/app/public.');
            }
        }

        return $resolved;
    }
}
