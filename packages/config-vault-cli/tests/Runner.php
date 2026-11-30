<?php

declare(strict_types=1);

namespace Tests;

/** How to start the CLI under test: a script or PHAR runs with PHP, a native binary (static-php-cli micro) runs by itself. */
final class Runner
{
    /** Whether $binary is a compiled executable (ELF, Mach-O, PE), not a PHP script or a PHAR with a shebang. */
    public static function isNative(string $binary): bool
    {
        $head = (string) @file_get_contents($binary, false, null, 0, 2);

        return $head !== '#!' && $head !== '<?';
    }

    /** @return list<string> */
    public static function command(string $binary): array
    {
        return self::isNative($binary) ? [$binary] : [PHP_BINARY, '-d', 'error_reporting=-1', $binary];
    }
}
