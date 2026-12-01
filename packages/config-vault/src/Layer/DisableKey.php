<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

final readonly class DisableKey implements LayerEdit
{
    public function __construct(public string $key) {}
}
