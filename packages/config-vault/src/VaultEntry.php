<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Parser\Entry;
use Dotenv\Parser\Value;

final readonly class VaultEntry
{
    public function __construct(
        public string $name,
        public string $rawValue,
        public bool $encrypted,
        public string $layer,
        public Entry $entry,
    ) {}

    /**
     * Names of the variables the value references with ${NAME} (not counting itself), found the way phpdotenv's Resolver does.
     *
     * @return list<string>
     */
    public function references(): array
    {
        $value = $this->entry->getValue()->getOrElse(null);

        if (! $value instanceof Value) {
            return [];
        }

        $names = [];

        foreach ($value->getVars() as $position) {
            if (preg_match('/\A\$\{([a-zA-Z0-9_.]+)\}/', mb_substr($value->getChars(), $position, null, 'UTF-8'), $m) === 1 && $m[1] !== $this->name) {
                $names[] = $m[1];
            }
        }

        return $names;
    }
}
