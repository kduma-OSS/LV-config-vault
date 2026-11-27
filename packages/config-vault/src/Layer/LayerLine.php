<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** One physical line of a layer file, with its line ending. */
final readonly class LayerLine
{
    /**
     * @param  ?string  $name  section name (Section lines) or key name (Entry lines)
     * @param  ?string  $section  the section in effect at this line (a section header belongs to its own section)
     */
    public function __construct(
        #[\SensitiveParameter] public string $text,
        public LineKind $kind,
        public ?string $name,
        public ?string $section,
    ) {}
}
