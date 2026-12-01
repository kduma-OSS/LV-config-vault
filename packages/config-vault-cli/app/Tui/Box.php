<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * The frame of a modal: a bordered, cleared rectangle centred over the views below, with a title in the top border and an optional
 * note in the bottom border. Shared so every modal looks the same and none of them computes placement on its own.
 *
 * @internal
 */
final class Box
{
    /**
     * @return array{0: int, 1: int, 2: int, 3: int} [top row, left column, width, height] of the inner area
     */
    public static function draw(Frame $frame, int $rows, int $width, int $height, string $title, string $note = ''): array
    {
        $width = max(8, min($width, $frame->width - 2));
        $height = max(3, min($height, $rows));
        $top = max(0, intdiv($rows - $height, 2));
        $left = max(0, intdiv($frame->width - $width, 2));

        $frame->put($top, $left, '┌'.str_repeat('─', $width - 2).'┐', Style::CYAN);

        for ($r = 1; $r < $height - 1; $r++) {
            $frame->put($top + $r, $left, '│', Style::CYAN);
            $frame->put($top + $r, $left + 1, str_repeat(' ', $width - 2));
            $frame->put($top + $r, $left + $width - 1, '│', Style::CYAN);
        }

        $frame->put($top + $height - 1, $left, '└'.str_repeat('─', $width - 2).'┘', Style::CYAN);

        if ($title !== '') {
            $frame->put($top, $left + 2, ' '.Text::clip($title, $width - 6).' ', Style::BOLD);
        }

        if ($note !== '') {
            $note = ' '.Text::clip($note, $width - 6).' ';
            $frame->put($top + $height - 1, $left + $width - 2 - Text::width($note), $note, Style::DIM);
        }

        return [$top + 1, $left + 2, $width - 4, $height - 2];
    }

    /**
     * The note lines that fit above $reserved rows of content (and the blank row after the note) inside a box of at most $rows rows
     * (Box::draw() clamps the height to that, so an unclipped tall note would push the content over the border). A clipped note ends
     * with a line "…"; with no room at all it is dropped.
     *
     * @param  list<string>  $note
     * @return list<string>
     */
    public static function clipNote(array $note, int $rows, int $reserved): array
    {
        $room = max(1, $rows - 2) - $reserved - 1;

        if (count($note) <= $room) {
            return $note;
        }

        return $room < 1 ? [] : [...array_slice($note, 0, $room - 1), '…'];
    }

    /**
     * Lines of text as they would be shown: split at line breaks (a modal never wraps).
     *
     * @return list<string>
     */
    public static function lines(string $text): array
    {
        return $text === '' ? [] : explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
    }
}
