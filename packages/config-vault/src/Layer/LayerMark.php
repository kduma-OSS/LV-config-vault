<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

/**
 * A heading ("######### Title #########") or a separator (a lone line of "#") inside a group. The entries after it up to the
 * next heading, separator or the end of the group are its run.
 */
final readonly class LayerMark
{
    /**
     * @param  ?string  $name  the title of a heading, null for a separator
     * @param  list<int>  $noteLines  the comment lines directly under a heading that are ended by a blank line
     * @param  int  $before  how many blocks of the group come before the mark (the index of the first block of its run)
     */
    public function __construct(
        public LineKind $kind,
        public int $line,
        public ?string $name,
        public array $noteLines,
        public int $before,
    ) {}

    public function isHeading(): bool
    {
        return $this->kind === LineKind::Heading;
    }
}
