<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * One mouse report (SGR mode), carried by a Key named Key::MOUSE. $x and $y are 0-based frame cells: column and row of the screen,
 * which is also the drawing area of every view (views draw from row 0 at full width; a modal hit-tests against the box it drew).
 * $double is set by Screen: a left press on the same cell as the previous one within Screen::DOUBLE_CLICK seconds, read in a later
 * read() than that one. $read is stamped by Screen too: the number of the read the report came from, so a view can tell two clicks that
 * arrived together (a paste) from two that were made one after the other. $lone is set by Screen on a left press that was the only input
 * of its read (besides mouse releases): no key, no paste, no wheel, no second press came with it. Only such a press works a button
 * (App\Tui\Buttons), so a pasted escape sequence that "clicks" together with anything else never acts.
 *
 * @internal
 */
final readonly class Mouse
{
    public const string PRESS = 'press';

    public const string RELEASE = 'release';

    public const string WHEEL_UP = 'wheel-up';

    public const string WHEEL_DOWN = 'wheel-down';

    public const string WHEEL_LEFT = 'wheel-left';

    public const string WHEEL_RIGHT = 'wheel-right';

    public const int LEFT = 0;

    public const int MIDDLE = 1;

    public const int RIGHT = 2;

    /** Modifier bits as the terminal reports them (Shift + click is usually kept by the terminal for its own selection). */
    public const int SHIFT = 4;

    public const int ALT = 8;

    public const int CTRL = 16;

    public function __construct(
        public string $kind,
        public int $x,
        public int $y,
        /** For PRESS and RELEASE: LEFT, MIDDLE, RIGHT, or 8..11 for extra buttons; -1 for the wheel. */
        public int $button = self::LEFT,
        public int $modifiers = 0,
        public bool $double = false,
        public int $read = 0,
        public bool $lone = false,
    ) {}

    /** A press of the left button (the only button the UI reacts to). */
    public function click(): bool
    {
        return $this->kind === self::PRESS && $this->button === self::LEFT;
    }

    /** -1 for the wheel turned up, 1 for down, 0 otherwise; Shift + wheel counts as sideways (see sideways()). */
    public function vertical(): int
    {
        if ($this->modifiers & self::SHIFT) {
            return 0;
        }

        return match ($this->kind) {
            self::WHEEL_UP => -1,
            self::WHEEL_DOWN => 1,
            default => 0,
        };
    }

    /** -1 for the wheel tilted left (or Shift + wheel up), 1 for right (or Shift + wheel down), 0 otherwise. */
    public function sideways(): int
    {
        $shift = ($this->modifiers & self::SHIFT) !== 0;

        return match (true) {
            $this->kind === self::WHEEL_LEFT, $shift && $this->kind === self::WHEEL_UP => -1,
            $this->kind === self::WHEEL_RIGHT, $shift && $this->kind === self::WHEEL_DOWN => 1,
            default => 0,
        };
    }

    public function wheel(): bool
    {
        return in_array($this->kind, [self::WHEEL_UP, self::WHEEL_DOWN, self::WHEEL_LEFT, self::WHEEL_RIGHT], true);
    }

    public function doubled(): self
    {
        return new self($this->kind, $this->x, $this->y, $this->button, $this->modifiers, true, $this->read, $this->lone);
    }

    /** The same event, marked as the only input of its read (see $lone). */
    public function alone(): self
    {
        return new self($this->kind, $this->x, $this->y, $this->button, $this->modifiers, $this->double, $this->read, true);
    }

    /** The same event, stamped with the number of the read it came from. */
    public function readIn(int $read): self
    {
        return new self($this->kind, $this->x, $this->y, $this->button, $this->modifiers, $this->double, $read, $this->lone);
    }

    /** Whether the event lies in the rectangle [$top, $left, $width, $height] (as Box::draw() returns it). */
    public function in(int $top, int $left, int $width, int $height): bool
    {
        return $this->y >= $top && $this->y < $top + $height && $this->x >= $left && $this->x < $left + $width;
    }
}
