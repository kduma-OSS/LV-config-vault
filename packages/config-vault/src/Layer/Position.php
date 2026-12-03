<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/** Where a new key is inserted. */
final readonly class Position
{
    private function __construct(
        public PositionKind $kind,
        public ?string $target = null,
        public ?string $subsection = null,
        public ?string $heading = null,
    ) {}

    /** The end of the file (in the last section, if there is one). */
    public static function end(): self
    {
        return new self(PositionKind::End);
    }

    /** Before the first entry (and the comments directly above it) or section header; an empty file just gets the line. */
    public static function start(): self
    {
        return new self(PositionKind::Start);
    }

    /** After the last entry of the section, or right after its header when it has none. */
    public static function inSection(string $name): self
    {
        return new self(PositionKind::InSection, $name);
    }

    /** Right after the line of the key (its last occurrence). */
    public static function after(string $key): self
    {
        return new self(PositionKind::After, $key);
    }

    /** Right after the header and note of a section (or of its subsection), before its first entry and that entry's description. */
    public static function startOfGroup(string $section, ?string $subsection = null): self
    {
        return new self(PositionKind::StartOfGroup, $section, $subsection);
    }

    /** Right after a heading of a group, its note and the blank line that ends the note, before the first entry of its run. */
    public static function afterHeading(string $section, ?string $subsection, string $heading): self
    {
        return new self(PositionKind::AfterHeading, $section, $subsection, $heading);
    }
}
