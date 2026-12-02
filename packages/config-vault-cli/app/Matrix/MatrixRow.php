<?php

declare(strict_types=1);

namespace App\Matrix;

final readonly class MatrixRow
{
    /**
     * @param  ?string  $section  section of the key in the merged structure (null = Unassigned)
     * @param  ?string  $subsection  null outside a subsection
     * @param  ?string  $description  the shared description (the comment above the key, may span lines), the same in every layer
     * @param  bool  $disabledOnly  no layer defines it, it is only parked (#~) somewhere
     * @param  ?string  $heading  the heading of its group the key is under (null before the first heading and after a separator)
     */
    public function __construct(
        public string $name,
        public ?string $section,
        public ?string $subsection = null,
        public ?string $description = null,
        public bool $disabledOnly = false,
        public ?string $heading = null,
    ) {}
}
