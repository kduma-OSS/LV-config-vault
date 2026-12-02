<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** One physical line of a layer file, with its line ending. */
final readonly class LayerLine
{
    public const string ROLE_PREAMBLE = 'preamble';

    public const string ROLE_NOTE = 'note';

    public const string ROLE_DESCRIPTION = 'description';

    public const string ROLE_FREE = 'free';

    /**
     * @param  ?string  $name  section or subsection name (header lines, every line of a banner) or key name (Entry and Disabled lines)
     * @param  ?string  $section  the section in effect at this line (a header belongs to its own section)
     * @param  ?string  $subsection  the subsection in effect at this line (a section header has none)
     * @param  ?int  $header  index of the first line of the header block (header lines only)
     * @param  ?string  $role  what a Comment line is: preamble, note (under a header), description (of the entry below) or free
     */
    public function __construct(
        #[\SensitiveParameter] public string $text,
        public LineKind $kind,
        public ?string $name,
        public ?string $section,
        public ?string $subsection = null,
        public ?int $header = null,
        public ?string $role = null,
    ) {}

    public function isHeader(): bool
    {
        return $this->kind === LineKind::Section || $this->kind === LineKind::Subsection;
    }
}
