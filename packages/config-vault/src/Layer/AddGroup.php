<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/**
 * Adds the header of a section (or of one of its subsections) as a banner, with its note, to a layer file: right after the
 * group $afterSection / $afterSubsection (after its last line), or before the first header when $afterSection is null (at the
 * end when the file has no header). The group must not exist yet; a subsection needs its section to exist.
 */
final readonly class AddGroup implements LayerEdit
{
    public function __construct(
        public string $section,
        public ?string $subsection = null,
        public ?string $note = null,
        public ?string $afterSection = null,
        public ?string $afterSubsection = null,
    ) {}
}
