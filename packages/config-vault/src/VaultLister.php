<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Repository\RepositoryInterface;

/** The effective entries of an environment with layer, fingerprint and whether the real environment overrides them. */
final readonly class VaultLister
{
    public function __construct(
        private Vault $vault,
        private KeyResolver $keys,
    ) {}

    /**
     * @param  bool  $reveal  decrypt encrypted values (needs the private key); otherwise they are masked
     * @param  RepositoryInterface|null  $environment  real environment; a name defined there wins over the vault at runtime
     * @return list<ListedEntry>
     */
    public function list(string $env, ?string $variant, bool $reveal = false, ?RepositoryInterface $environment = null): array
    {
        $entries = $this->vault->entries($env, $variant);
        $values = $reveal ? $this->vault->decrypt($env, $entries, $this->keys) : [];

        return array_values(array_map(
            static fn (VaultEntry $entry): ListedEntry => new ListedEntry(
                $entry->name,
                $reveal ? $values[$entry->name] : ($entry->encrypted ? '******' : $entry->rawValue),
                $entry->encrypted ? (string) KeyPair::ciphertextFingerprint($entry->rawValue) : KeyPair::fingerprint($entry->rawValue),
                $entry->encrypted,
                $entry->layer,
                $environment?->has($entry->name) ?? false,
            ),
            $entries,
        ));
    }
}
