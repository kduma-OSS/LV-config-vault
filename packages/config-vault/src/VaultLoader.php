<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Loader\Loader;
use Dotenv\Parser\Entry;
use Dotenv\Parser\Value;
use Dotenv\Repository\RepositoryInterface;

/**
 * Loads vault entries into a dotenv repository. Names already present in the repository always win, and reserved names
 * ({@see Vault::isReservedName()}: the signature mode and trust anchor, the signing and decryption keys, the loaded marker) are never loaded:
 * a pusher must not plant them into the environment that child processes inherit.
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
            fn (VaultEntry $entry): bool => ! $this->repository->has($entry->name) && ! Vault::isReservedName($entry->name),
        );

        $secrets = $this->keys === null ? [] : $this->vault->decrypt($env, array_filter($entries, static fn (VaultEntry $entry): bool => $entry->encrypted), $this->keys);
        $pending = [];
        $references = []; // decrypted values are literal: no references

        foreach ($entries as $name => $entry) {
            if (! $entry->encrypted) {
                $pending[$name] = $entry->entry;
                $references[$name] = $entry->references();
            } elseif (array_key_exists($name, $secrets)) { // decrypted values are literal, they never interpolate
                $pending[$name] = new Entry((string) $name, Value::blank()->append($secrets[$name], false));
            }
        }

        $loaded = [];
        $loader = new Loader;
        // ${VAR} is interpolated against a view that reads reserved names (key variables, trust settings) as unset,
        // so no entry can copy key material into another variable: ${VAULT_DECRYPTION_KEY} stays literal text.
        $target = new ReservedHidingRepository($this->repository);

        // An entry waits while a ${VAR} it references is still to be loaded from the vault (it may come from another layer).
        // Cycles make no progress: whatever is left is loaded as it is.
        while ($pending !== []) {
            $ready = array_filter($pending, fn (Entry $entry): bool => array_intersect_key(array_flip($references[$entry->getName()] ?? []), $pending) === []);

            if ($ready === []) {
                // a cycle: what is left is loaded as it is, in name order, so the result does not depend on the order of the lines in the layer files
                ksort($pending, SORT_STRING);
                $ready = $pending;
            }

            $loader->load($target, array_values($ready));
            $pending = array_diff_key($pending, $ready);
            array_push($loaded, ...array_map(strval(...), array_keys($ready)));
        }

        return $loaded;
    }
}
