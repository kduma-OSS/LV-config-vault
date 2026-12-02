<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** Adds the placeholder "# KEY=" to default.env at the position; nothing happens when the file has a line for the key already (a value, a "#~" definition or a placeholder). */
final readonly class AddPlaceholder implements LayerEdit
{
    public function __construct(
        public string $key,
        public ?Position $position = null,
    ) {}
}
