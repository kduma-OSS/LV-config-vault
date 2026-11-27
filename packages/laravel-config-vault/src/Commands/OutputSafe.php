<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use Symfony\Component\Console\Formatter\OutputFormatter;

/** Makes text that came from the vault (values, file names, messages built from them) safe to print on a terminal. */
final class OutputSafe
{
    /** C0 (keeping nothing but optionally tab and newline), DEL, C1 and bidi override/isolate controls, as UTF-8 byte sequences. */
    private const string DANGEROUS = '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/';

    private const string DANGEROUS_WITH_WHITESPACE = '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/';

    /** Replaces control characters; $keepLayout leaves tab and newline alone. */
    public static function clean(string $text, string $replacement = '?', bool $keepLayout = true): string
    {
        if (! self::isUtf8($text)) {
            // Not UTF-8: a lone 0x80-0x9F byte can be a C1 control on an 8-bit terminal.
            $text = preg_replace('/[\x80-\x9F]/', $replacement, $text) ?? '';
        }

        return preg_replace($keepLayout ? self::DANGEROUS : self::DANGEROUS_WITH_WHITESPACE, $replacement, $text) ?? '';
    }

    /** For messages passed to a console formatter: no control characters and no console tags. */
    public static function message(string $text): string
    {
        return OutputFormatter::escape(self::clean($text));
    }

    /** Whether the text would not survive being rendered by a console formatter (controls or a "<"). */
    public static function isUnsafe(string $text): bool
    {
        return $text !== self::clean($text, '?', false) || str_contains($text, '<') || ! self::isUtf8($text);
    }

    /** How many characters clean() would replace in the text. */
    public static function replaced(string $text): int
    {
        // NUL is replaced itself, so the NULs in the result are exactly the replacements (no double counting of byte pairs)
        return substr_count(self::clean($text, "\0"), "\0");
    }

    private static function isUtf8(string $text): bool
    {
        return function_exists('mb_check_encoding') ? mb_check_encoding($text, 'UTF-8') : preg_match('//u', $text) === 1;
    }
}
