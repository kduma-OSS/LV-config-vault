<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Loader\Loader;
use Dotenv\Parser\Entry;
use Dotenv\Parser\Value;
use Dotenv\Repository\RepositoryInterface;

/**
 * Loads vault entries into a dotenv repository. Names already present in the repository always win.
 * Without a KeyResolver only plain entries are loaded (encrypted ones are skipped silently).
 */
final readonly class VaultLoader
{
    public function __construct(
        private Vault $vault,
        private RepositoryInterface $repository,
        private ?KeyResolver $keys = null,
    ) {}

    /**
     * @return list<string> names of the loaded entries
     */
    public function load(string $env, ?string $variant): array
    {
        $entries = array_filter(
            $this->vault->entries($env, $variant),
            fn (VaultEntry $entry): bool => ! $this->repository->has($entry->name),
        );

        $secrets = $this->keys === null ? [] : $this->vault->decrypt($env, array_filter($entries, static fn (VaultEntry $entry): bool => $entry->encrypted), $this->keys);
        $pending = [];

        foreach ($entries as $name => $entry) {
            if (! $entry->encrypted) {
                $pending[$name] = $entry->entry;
            } elseif (array_key_exists($name, $secrets)) { // decrypted values are literal, they never interpolate
                $pending[$name] = new Entry((string) $name, Value::blank()->append($secrets[$name], false));
            }
        }

        $loaded = [];
        $loader = new Loader;

        // An entry waits while a ${VAR} it references is still to be loaded from the vault (it may come from another layer).
        // Cycles make no progress: whatever is left is loaded as it is.
        while ($pending !== []) {
            $ready = array_filter($pending, fn (Entry $entry): bool => array_intersect_key(array_flip($this->references($entry)), $pending) === []);
            $ready = $ready === [] ? $pending : $ready;

            $loader->load($this->repository, array_values($ready));
            $pending = array_diff_key($pending, $ready);
            array_push($loaded, ...array_map(strval(...), array_keys($ready)));
        }

        return $loaded;
    }

    /**
     * Names of the variables the value references with ${NAME} (not counting itself), found the way phpdotenv's Resolver does.
     *
     * @return list<string>
     */
    private function references(Entry $entry): array
    {
        $value = $entry->getValue()->getOrElse(null);

        if (! $value instanceof Value) {
            return [];
        }

        $names = [];

        foreach ($value->getVars() as $position) {
            if (preg_match('/\A\$\{([a-zA-Z0-9_.]+)\}/', mb_substr($value->getChars(), $position, null, 'UTF-8'), $m) === 1 && $m[1] !== $entry->getName()) {
                $names[] = $m[1];
            }
        }

        return $names;
    }
}
