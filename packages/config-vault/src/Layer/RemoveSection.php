<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** Removes the header of a section without entries (and one blank line directly above it). */
final readonly class RemoveSection implements LayerEdit
{
    public function __construct(public string $name) {}
}
