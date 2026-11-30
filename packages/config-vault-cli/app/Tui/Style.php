<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * Cell styles as int flags, combined with "|": at most one foreground colour, any attributes (Style::BOLD | Style::RED).
 * An int keeps a frame cell comparable with === and costs nothing per cell.
 *
 * @internal
 */
final class Style
{
    public const int PLAIN = 0;

    public const int BOLD = 1;

    public const int DIM = 2;

    public const int UNDERLINE = 4;

    public const int REVERSE = 8;

    public const int RED = 1 << 4;

    public const int GREEN = 2 << 4;

    public const int YELLOW = 3 << 4;

    public const int BLUE = 4 << 4;

    public const int MAGENTA = 5 << 4;

    public const int CYAN = 6 << 4;

    private const int COLOURS = 7 << 4;

    /** The SGR sequence that sets exactly this style (always starting from a reset, so no attribute leaks from a previous cell). */
    public static function sgr(int $style): string
    {
        $codes = ['0'];

        foreach ([self::BOLD => '1', self::DIM => '2', self::UNDERLINE => '4', self::REVERSE => '7'] as $flag => $code) {
            if (($style & $flag) !== 0) {
                $codes[] = $code;
            }
        }

        $colour = ($style & self::COLOURS) >> 4;

        if ($colour !== 0) {
            $codes[] = (string) (30 + $colour);
        }

        return "\e[".implode(';', $codes).'m';
    }
}
