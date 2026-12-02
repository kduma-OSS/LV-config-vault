<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** An entry line (active or "#~" disabled) with the comment lines that belong to it. Line numbers are 0-based indexes. */
final readonly class LayerBlock
{
    /**
     * @param  list<int>  $descriptionLines  the comment run directly above the entry, after the last commented candidate
     * @param  list<list<int>>  $free  runs of free comment lines in front of the description (each run is a list of line indexes)
     */
    public function __construct(
        public string $key,
        public bool $active,
        public int $line,
        public array $descriptionLines,
        public array $free,
    ) {}
}
