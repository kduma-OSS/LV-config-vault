<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Entry;
use Dotenv\Parser\Parser;

/**
 * The trailing "# comment" of an entry line. dotenv decides what is a comment, so every "#" of the line is tried and the
 * one that leaves the parsed entry unchanged when cut off wins (a "#" in a value, quoted or glued to it, never does).
 */
final class InlineComment
{
    /**
     * @param  string  $body  one entry line without its line ending
     * @return array{0: string, 1: ?string} the line without the comment, the comment with the whitespace before its "#" (null: no comment)
     */
    public static function split(#[\SensitiveParameter] string $body): array
    {
        if (! str_contains($body, '#')) {
            return [$body, null];
        }

        $whole = self::signature($body);

        if ($whole === null) {
            return [$body, null];
        }

        $prefix = strlen(preg_match('/^\s*(export\s+)?/', $body, $m) === 1 ? $m[0] : '');
        $offset = 0;

        // every "#" is a candidate (also one glued to a closing quote, A="x"#c); the parse check rejects one inside the value
        while (($at = strpos($body, '#', $offset)) !== false) {
            $offset = $at + 1;

            if (self::signature(substr($body, 0, $at)) === $whole) {
                $start = $at;

                while ($start > 0 && ctype_space($body[$start - 1]) && $start > $prefix) { // all whitespace before the "#"
                    $start--;
                }

                return [substr($body, 0, $start), substr($body, $start)];
            }
        }

        return [$body, null];
    }

    /** The text of a suffix returned by split(): without whitespace, the "#" and one optional space. */
    public static function text(string $suffix): string
    {
        $text = substr(ltrim($suffix), 1);

        return rtrim(str_starts_with($text, ' ') ? substr($text, 1) : $text);
    }

    /** @return ?array{0: string, 1: string, 2: list<int>} name, characters, interpolation positions of a text that holds exactly one entry */
    public static function signature(#[\SensitiveParameter] string $text): ?array
    {
        $parsed = self::signatures($text);

        return $parsed !== null && count($parsed) === 1 ? $parsed[0] : null;
    }

    /**
     * @return ?list<array{0: string, 1: string, 2: list<int>}> [name, characters, interpolation positions] of every entry, null when it does not parse
     */
    public static function signatures(#[\SensitiveParameter] string $content): ?array
    {
        try {
            $entries = (new Parser)->parse($content);
        } catch (InvalidFileException) {
            return null;
        }

        return array_map(static fn (Entry $entry): array => [
            $entry->getName(),
            $entry->getValue()->map(static fn ($v): string => $v->getChars())->getOrElse(''),
            $entry->getValue()->map(static fn ($v): array => array_values($v->getVars()))->getOrElse([]),
        ], $entries);
    }
}
