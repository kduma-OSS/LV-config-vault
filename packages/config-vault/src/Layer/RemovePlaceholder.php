<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** Removes the placeholder "# KEY=" of default.env with the description above it (the variable disappears). */
final readonly class RemovePlaceholder implements LayerEdit
{
    public function __construct(
        public string $key,
    ) {}
}
