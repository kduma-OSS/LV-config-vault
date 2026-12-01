<?php

declare(strict_types=1);

namespace App\Tui;

use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * The single choke point for text reaching the screen: invalid UTF-8, control and bidi characters never get through, and widths are
 * display columns. Built only on mb_ functions that symfony/polyfill-mbstring provides.
 *
 * @internal
 */
final class Text
{
    /** Exactly $width display columns: cleaned, cut with an ellipsis when too long, padded with spaces when too short. */
    public static function cell(string $text, int $width): string
    {
        $clipped = self::clip($text, $width);

        return $clipped.str_repeat(' ', max(0, $width - mb_strwidth($clipped, 'UTF-8')));
    }

    /** At most $width display columns, cleaned, cut with an ellipsis when too long; never padded. */
    public static function clip(string $text, int $width): string
    {
        return $width <= 0 ? '' : OutputSafe::truncate(self::safe($text), $width);
    }

    /** Display columns of the text as cell() and clip() would show it. */
    public static function width(string $text): int
    {
        return mb_strwidth(self::safe($text), 'UTF-8');
    }

    /** Invalid UTF-8 becomes "?", every control character (tab and newline included) a space. */
    private static function safe(string $text): string
    {
        return OutputSafe::clean(mb_scrub($text, 'UTF-8'), ' ', false);
    }
}
