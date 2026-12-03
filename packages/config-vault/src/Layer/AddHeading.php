<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/**
 * Adds the heading of a group (with its note) to a layer file at a position ({@see Position::after()} or
 * {@see Position::afterHeading()}), or at the start of the group (after its header and note) when $at is null. The group must
 * exist and must not have the heading yet.
 * Where a new key goes under the heading: {@see Position::afterHeading()}.
 */
final readonly class AddHeading implements LayerEdit
{
    public function __construct(
        public string $section,
        public ?string $subsection,
        public string $heading,
        public ?string $note = null,
        public ?Position $at = null,
    ) {}
}
