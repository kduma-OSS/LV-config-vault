<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** Adds a "# == Name ==" header at the end of the file, or right before the header of the section $before. */
final readonly class AddSection implements LayerEdit
{
    public function __construct(
        public string $name,
        public ?string $before = null,
    ) {}
}
