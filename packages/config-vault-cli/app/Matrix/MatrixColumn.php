<?php

declare(strict_types=1);

namespace App\Matrix;

final readonly class MatrixColumn
{
    /**
     * @param  string  $id  "default", "{env}" or "{env}.{variant}"
     * @param  string  $file  base name of the layer file
     * @param  ?string  $etag  null when the file does not exist
     * @param  ?string  $reason  why the column cannot be edited (never contains values)
     * @param  list<array{name: string, entries: int, keys: list<string>}>  $sections  sections declared in this column's file with the number of entries and their names (empty when it is missing, unreadable or a symlink)
     * @param  list<string>  $commentedCandidates  unambiguous commented definitions available for conversion
     */
    public function __construct(
        public string $id,
        public ?string $env,
        public ?string $variant,
        public string $file,
        public bool $exists,
        public ?string $etag,
        public bool $editable,
        public ?string $reason,
        public array $sections = [],
        public array $commentedCandidates = [],
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
