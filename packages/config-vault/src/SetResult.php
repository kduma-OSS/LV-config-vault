<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/** Outcome of {@see VaultWriter::set()}. */
final readonly class SetResult
{
    /**
     * @param  list<array{kind: 'overrides'|'shadowed', file: string}>  $overlaps
     */
    public function __construct(
        public string $path,
        public bool $plain,
        public array $overlaps,
    ) {}
}
