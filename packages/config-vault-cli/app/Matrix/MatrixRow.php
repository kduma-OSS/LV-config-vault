<?php

declare(strict_types=1);

namespace App\Matrix;

final readonly class MatrixRow
{
    /**
     * @param  ?string  $section  section of the first layer that defines the name (null = none)
     * @param  list<string>  $comments
     */
    public function __construct(
        public string $name,
        public ?string $section,
        public array $comments,
        public bool $disabledOnly = false,
    ) {}
}
