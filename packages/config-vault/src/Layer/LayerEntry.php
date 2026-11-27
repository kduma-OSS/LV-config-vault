<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

final readonly class LayerEntry
{
    /**
     * @param  string  $value  characters as the dotenv parser returns them (a ciphertext as written)
     * @param  bool  $expression  the value references other variables with ${VAR}
     * @param  ?string  $section  null before the first section header
     * @param  list<string>  $comments  comment lines directly above the entry (no blank line between), without line endings
     * @param  int  $line  0-based line index
     */
    public function __construct(
        public string $name,
        #[\SensitiveParameter] public string $value,
        public bool $expression,
        public ?string $section,
        public array $comments,
        public int $line,
    ) {}
}
