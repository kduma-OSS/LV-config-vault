<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault;

use Dotenv\Parser\Entry;

final readonly class VaultEntry
{
    public function __construct(
        public string $name,
        public string $rawValue,
        public bool $encrypted,
        public string $layer,
        public Entry $entry,
    ) {}
}
