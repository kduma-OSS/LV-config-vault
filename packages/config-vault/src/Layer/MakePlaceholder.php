<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** Turns the definition of a key (active, else "#~") of default.env into the placeholder "# KEY=" in place: the description above stays, the value and the layer note go. */
final readonly class MakePlaceholder implements LayerEdit
{
    public function __construct(
        public string $key,
    ) {}
}
