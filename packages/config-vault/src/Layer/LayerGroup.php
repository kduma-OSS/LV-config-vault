<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** A header (section or subsection) of a layer file with its note, its entries and the free comments at its end. */
final readonly class LayerGroup
{
    /**
     * @param  ?string  $section  null for the part before the first header (Unassigned)
     * @param  list<int>  $noteLines
     * @param  list<LayerBlock>  $blocks
     * @param  list<list<int>>  $trailingFree  free comment runs after the last entry
     * @param  list<LayerMark>  $marks  the headings and separators inside the group, in file order
     */
    public function __construct(
        public ?string $section,
        public ?string $subsection,
        public ?int $headerStart,
        public ?int $headerEnd,
        public array $noteLines,
        public array $blocks,
        public array $trailingFree,
        public array $marks = [],
    ) {}

    public function isUnassigned(): bool
    {
        return $this->headerStart === null;
    }

    public function name(): ?string
    {
        return $this->subsection ?? $this->section;
    }
}
