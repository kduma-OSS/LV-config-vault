<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** Removes every line of the key; comments above it stay. */
final readonly class RemoveKey implements LayerEdit
{
    public function __construct(public string $key) {}
}
