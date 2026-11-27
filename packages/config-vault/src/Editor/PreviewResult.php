<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

final readonly class PreviewResult
{
    /**
     * @param  list<array{file: string, diff: string}>  $files  changed files with their unified diff
     * @param  list<string>  $problems  Vault::check() of the result
     * @param  list<string>  $newProblems  the ones the vault has not got now (they block saving)
     */
    public function __construct(
        public array $files,
        public array $problems,
        public array $newProblems = [],
    ) {}
}
