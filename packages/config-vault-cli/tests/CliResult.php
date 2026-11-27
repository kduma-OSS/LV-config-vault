<?php

declare(strict_types=1);

namespace Tests;

final class CliResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $output,
        public readonly string $errorOutput,
    ) {}

    /** Everything the user would see. */
    public function text(): string
    {
        return $this->output.$this->errorOutput;
    }
}
