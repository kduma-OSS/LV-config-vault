<?php

declare(strict_types=1);

namespace Tests\Tui;

/**
 * Mouse reports as a terminal sends them in the SGR mode (ESC [ < b ; x ; y M/m), from 0-based frame cells; and where a text is on a
 * FakeTty screen, so a test clicks on what it sees instead of on computed coordinates.
 */
final class Sgr
{
    public static function press(int $x, int $y, int $button = 0): string
    {
        return sprintf("\e[<%d;%d;%dM", $button, $x + 1, $y + 1);
    }

    public static function release(int $x, int $y, int $button = 0): string
    {
        return sprintf("\e[<%d;%d;%dm", $button, $x + 1, $y + 1);
    }

    /** A left click: press and release in one read. */
    public static function click(int $x, int $y): string
    {
        return self::press($x, $y).self::release($x, $y);
    }

    /** A left click on where $text is on the screen ($dx columns into it). */
    public static function on(FakeTty $tty, string $text, int $dx = 0, int $nth = 0): string
    {
        [$x, $y] = self::find($tty->screen(), $text, $nth);

        return self::click($x + $dx, $y);
    }

    /** A script step: the next read is a click on where $text is on the screen at that moment. */
    public static function at(string $text, int $dx = 0, int $nth = 0): \Closure
    {
        return static function (FakeTty $tty) use ($text, $dx, $nth): void {
            $tty->next(self::on($tty, $text, $dx, $nth));
        };
    }

    /** The wheel at a cell: up, down, left (tilt), right (tilt); $shift adds the Shift bit. */
    public static function wheel(string $direction, int $x = 10, int $y = 5, bool $shift = false): string
    {
        $code = ['up' => 64, 'down' => 65, 'left' => 66, 'right' => 67][$direction] + ($shift ? 4 : 0);

        return sprintf("\e[<%d;%d;%dM", $code, $x + 1, $y + 1);
    }

    /**
     * The cell [x, y] where $text starts on the screen (display columns), the $nth occurrence counted from the top; fails loudly.
     *
     * @param  list<string>  $screen  FakeTty::screen()
     * @return array{0: int, 1: int}
     */
    public static function find(array $screen, string $text, int $nth = 0): array
    {
        foreach ($screen as $y => $line) {
            $offset = 0;

            while (($at = strpos($line, $text, $offset)) !== false) {
                if ($nth-- === 0) {
                    return [mb_strwidth(substr($line, 0, $at), 'UTF-8'), $y];
                }

                $offset = $at + 1;
            }
        }

        throw new \LogicException(sprintf("%s is not on the screen:\n%s", json_encode($text), implode("\n", $screen)));
    }
}
