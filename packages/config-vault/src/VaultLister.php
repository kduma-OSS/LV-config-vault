<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Repository\RepositoryInterface;
use KDuma\ConfigVault\Layer\LayerDocument;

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
        $documents = []; // file name => LayerDocument

        return array_values(array_map(
            function (VaultEntry $entry) use ($environment, $reveal, $values, &$documents): ListedEntry {
                $documents[$entry->layer] ??= LayerDocument::read($this->vault->directory().'/'.$entry->layer);

                return new ListedEntry(
                    $entry->name,
                    $reveal ? $values[$entry->name] : ($entry->encrypted ? '******' : $entry->rawValue),
                    $entry->encrypted ? (string) KeyPair::ciphertextFingerprint($entry->rawValue) : KeyPair::fingerprint($entry->rawValue),
                    $entry->encrypted,
                    $entry->layer,
                    $environment?->has($entry->name) ?? false,
                    $documents[$entry->layer]->entry($entry->name)?->comment(),
                );
            },
            $entries,
        ));
    }
}
