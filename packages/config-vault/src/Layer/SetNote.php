<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/**
 * Sets the layer note of a defined key: the trailing "# note" of its line (one line). The value and the description above
 * the entry are not touched. Null or empty removes it; the same text is a no-op.
 */
final readonly class SetNote implements LayerEdit
{
    public function __construct(
        public string $key,
        public ?string $note,
    ) {}
}
