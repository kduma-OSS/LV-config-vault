<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

final class AbsolutePath
{
    /**
     * Whether $path is absolute on $os (default: this machine). On Windows that is a drive (`C:\`, `C:/`), a UNC path (`\\server\share`) or
     * the root of the current drive (`\x`, `/x`); on POSIX only a leading slash, a backslash is a character of the name there.
     */
    public static function is(string $path, ?string $os = null): bool
    {
        if (($os ?? PHP_OS_FAMILY) === 'Windows') {
            return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;
        }

        return str_starts_with($path, '/');
    }
}
