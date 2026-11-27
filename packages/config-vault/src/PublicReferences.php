<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Repository\RepositoryInterface;

/**
 * The one rule set for what may reach a public JS bundle through ${VAR} references, shared by the export
 * (public mode) and the vault check. Decisions are made on names, never on whether the environment currently
 * defines a value, so a build and a check always agree.
 *
 * A selected entry that is itself a key (APP_KEY, ...) is a violation, whatever prefix selected it.
 * Per selected entry S, every name R it references (transitively) must be: a key never; an encrypted vault
 * entry never; another selected entry (walked on its own); or explicitly allowed (an allowed plain vault entry
 * is walked on, what it references has to pass too). Anything else is a violation.
 *
 * @internal
 */
final class PublicReferences
{
    private const array APP_KEYS = ['APP_KEY', 'APP_PREVIOUS_KEYS'];

    /** Names that hold or point to a key: never public, not even when listed. */
    public static function isKeyName(string $name): bool
    {
        return in_array($name, self::APP_KEYS, true) || KeyResolver::isKeyVariable($name);
    }

    /**
     * @param  list<string>  $allowed
     *
     * @throws VaultException
     */
    public static function assertAllowList(array $allowed): void
    {
        foreach ($allowed as $name) {
            if (($problem = self::allowProblem($name)) !== null) {
                throw new VaultException(sprintf('--allow-ref=%s: %s', $name, $problem));
            }
        }
    }

    /** Why the name cannot be on an allow list, null when it can. */
    public static function allowProblem(string $name): ?string
    {
        return match (true) {
            str_contains($name, '*') => 'wildcards are not supported, list exact names',
            ! Vault::isValidVariableName($name) => 'not a valid variable name',
            self::isKeyName($name) => 'a key can never be public',
            default => null,
        };
    }

    /**
     * @param  array<string, VaultEntry>  $entries  merged entries of one env/variant set
     * @param  list<string>  $selected  names that end up in the bundle
     * @param  list<string>  $allowed  names that may be referenced without being exported
     * @param  RepositoryInterface|null  $environment  the environment that overrides the vault (export only)
     * @param  bool  $reportEncryptedSelected  false when the caller reports encrypted selected entries itself
     * @return array{violations: list<string>, overrides: list<string>} violation messages (names only) and selected
     *                                                                  names whose value comes from the environment
     */
    public static function inspect(array $entries, array $selected, array $allowed, ?RepositoryInterface $environment = null, bool $reportEncryptedSelected = true): array
    {
        $overridden = static fn (string $name): bool => $environment?->has($name) === true;
        $exported = array_fill_keys($selected, true);
        $allowedSet = array_fill_keys($allowed, true);
        $violations = [];
        $overrides = [];

        foreach ($selected as $start) {
            $entry = $entries[$start] ?? null;

            if (! $entry instanceof VaultEntry) {
                continue;
            }

            if (self::isKeyName($start)) {
                $violations[] = $start.' is a key and can never be public';

                continue;
            }

            if ($entry->encrypted) {
                if ($reportEncryptedSelected) {
                    $violations[] = $start.' (encrypted) would be public in the bundle';
                }

                continue;
            }

            if ($overridden($start)) {
                $overrides[] = $start; // the environment value is exported, the vault value is not used

                continue;
            }

            $seen = [$start => true];
            $queue = [[$start]];

            while ($queue !== []) {
                $chain = array_shift($queue);

                foreach ($entries[end($chain)]->references() as $reference) {
                    if (isset($seen[$reference])) {
                        continue;
                    }

                    $seen[$reference] = true;
                    $path = implode(' -> ', [...$chain, $reference]);
                    $target = $entries[$reference] ?? null;

                    if (self::isKeyName($reference)) {
                        $violations[] = $path.' is a key and can never be public';
                    } elseif ($target?->encrypted === true) {
                        $violations[] = $path.' (encrypted) would be public in the bundle';
                    } elseif (isset($exported[$reference])) {
                        continue;
                    } elseif (isset($allowedSet[$reference])) {
                        if ($target instanceof VaultEntry && ! $overridden($reference)) {
                            $queue[] = [...$chain, $reference];
                        }
                    } else {
                        $violations[] = sprintf('%s is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=%s (or add %s to public.references in vault/config.json) if it is meant to be public', $path, $reference, $reference);
                    }
                }
            }
        }

        return ['violations' => $violations, 'overrides' => $overrides];
    }
}
