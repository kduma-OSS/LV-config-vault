<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/**
 * Sets the shared description of a defined key: the comment lines directly above the entry (several lines allowed). The
 * value and the layer note (trailing comment) are not touched. Null or empty removes it; the same text is a no-op.
 */
final readonly class SetDescription implements LayerEdit
{
    public function __construct(
        public string $key,
        public ?string $description,
    ) {}
}
