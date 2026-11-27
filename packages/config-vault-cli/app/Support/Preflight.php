<?php

declare(strict_types=1);

namespace App\Support;

final class Preflight
{
    /** The error to print when the CLI cannot run in this PHP, null when everything it needs is there. */
    public static function problem(?callable $extensionLoaded = null): ?string
    {
        $extensionLoaded ??= extension_loaded(...);

        return $extensionLoaded('sodium') ? null : 'config-vault: the PHP extension sodium is required';
    }
}
