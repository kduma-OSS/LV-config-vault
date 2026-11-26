<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/** A row of {@see VaultLister::list()}. */
final readonly class ListedEntry
{
    public function __construct(
        public string $name,
        #[\SensitiveParameter] public string $value,
        public string $fingerprint,
        public bool $encrypted,
        public string $layer,
        public bool $overriddenByEnvironment,
    ) {}
}
