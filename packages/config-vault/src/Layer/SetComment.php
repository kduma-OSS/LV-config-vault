<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/**
 * Sets the comment of a defined key (the last line of it when it is repeated), the value is not touched. Null or empty removes it.
 * Style is kept: a comment that was only above the entry stays above it; otherwise one line goes inline ("KEY=value # text"),
 * several lines go above the entry. The same text is a no-op.
 */
final readonly class SetComment implements LayerEdit
{
    public function __construct(
        public string $key,
        public ?string $comment,
    ) {}
}
