<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * Clickable buttons: drawn text with a rectangle that, when clicked, stands for a key. The owner of the buttons (a modal, the footer
 * of the Screen) sends that key through its normal key handling, so a button does exactly what its key does (Esc still throws
 * TuiCancelled) and the two can never drift apart. Buttons exist only while the mouse is on (a modal draws them when Frame::$mouse
 * is set).
 *
 * The rectangles are the ones of the last draw (row() and add() are called while drawing), so a click lands on what the user saw. Only
 * a left press that was the only input of its read works a button (Mouse::$lone): a read that also holds a key, a paste, the wheel or
 * a second press does not, so a pasted escape sequence cannot press one as part of anything else.
 *
 * @internal
 */
final class Buttons
{
    /** Columns between two buttons of a row. */
    private const int GAP = 2;

    /** @var list<array{0: int, 1: int, 2: int, 3: Key}> [row, left column, width, key] as drawn */
    private array $drawn = [];

    /** Forgets every button (a draw without them; call before add()). */
    public function clear(): void
    {
        $this->drawn = [];
    }

    /**
     * Draws a row of buttons "[ Label ]" from ($row, $left) to the right, in order, as many as fit into $width columns (the others are
     * dropped, a button is never cut or wrapped), and remembers them in place of the previous ones. $frame->mouse false: nothing is
     * drawn and no button is left.
     *
     * @param  array<string, string>  $buttons  label => the Key name it stands for (Key::ENTER, Key::ESC, Key::ctrl('s'), …)
     * @return int the columns used (0: none)
     */
    public function row(Frame $frame, int $row, int $left, int $width, array $buttons): int
    {
        $this->clear();

        if (! $frame->mouse) {
            return 0;
        }

        $x = $left;

        foreach ($buttons as $label => $key) {
            $text = '[ '.$label.' ]';
            $w = Text::width($text);

            if ($x + $w > $left + $width) {
                break;
            }

            $frame->put($row, $x, $text, Style::BOLD);
            $this->add($row, $x, $w, new Key($key));
            $x += $w + self::GAP;
        }

        return max(0, $x - self::GAP - $left);
    }

    /** Remembers one button drawn by the caller: $width cells of $row from $left stand for $key. */
    public function add(int $row, int $left, int $width, Key $key): void
    {
        $this->drawn[] = [$row, $left, $width, $key];
    }

    /** The key of the button a lone left press hit; null for anything else (also every other mouse event). */
    public function hit(Mouse $event): ?Key
    {
        if (! $event->click() || ! $event->lone) {
            return null;
        }

        foreach ($this->drawn as [$row, $left, $width, $key]) {
            if ($event->in($row, $left, $width, 1)) {
                return $key;
            }
        }

        return null;
    }
}
