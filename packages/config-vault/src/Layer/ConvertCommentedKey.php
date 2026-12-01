<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

final readonly class ConvertCommentedKey implements LayerEdit
{
    public function __construct(public string $key) {}
}
