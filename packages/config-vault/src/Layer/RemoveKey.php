<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** Removes every line of the key; with $withComments also the comment lines directly above each (else they stay). */
final readonly class RemoveKey implements LayerEdit
{
    public function __construct(
        public string $key,
        public bool $withComments = false,
    ) {}
}
