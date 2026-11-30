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
     * `php -n script.php`, every argument goes to the application. An empty PHP_BINARY alone is no proof: a plain PHP whose argv[0]
     * cannot be resolved has one too, so it counts only together with micro ($micro, default: micro's own function exists).
     */
    public static function binary(?string $phar = null, ?string $php = null, ?bool $micro = null): ?string
    {
        $phar ??= \Phar::running(false);
        $php ??= PHP_BINARY;
        $micro ??= function_exists('micro_get_self_filename');

        $real = $phar === '' ? false : realpath($phar);

        if ($real === false) {
            return null;
        }

        return ($php === '' && $micro) || $real === realpath($php) ? $real : null;
    }
}
