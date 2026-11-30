<?php

declare(strict_types=1);

namespace App\Keys;

/** A written {env}.decrypt.key.age: its path and content (the manifest hash is computed from it). */
final readonly class WrappedKey
{
    public function __construct(
        public string $path,
        public string $content,
    ) {}
}
