<?php

declare(strict_types=1);

namespace App\Support;

final class Standalone
{
    /**
     * The path of the running native binary, null when this is a plain PHP (script or `php config-vault.phar`).
     *
     * The native build is static-php-cli's micro.sfx with the PHAR appended: the running PHAR is the binary itself and PHP_BINARY is
     * empty (micro has no PHP binary of its own; some builds report the binary instead). Such a binary cannot be run as
     * `php -n script.php`, every argument goes to the application.
     */
    public static function binary(?string $phar = null, ?string $php = null): ?string
    {
        $phar ??= \Phar::running(false);
        $php ??= PHP_BINARY;

        $real = $phar === '' ? false : realpath($phar);

        if ($real === false) {
            return null;
        }

        return $php === '' || $real === realpath($php) ? $real : null;
    }
}
