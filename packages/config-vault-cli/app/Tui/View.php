<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;

/**
 * One layer of the screen: the matrix at the bottom, modals (pickers, fields, scroll views) above it. Screen draws the whole stack
 * bottom to top into one Frame on every repaint, so a view draws all of itself every time and keeps only its own state.
 *
 * @internal
 */
interface View
{
    /**
     * Draws into rows 0 .. $rows-1 of the frame (full width); the two rows below belong to the status line and the footer.
     * A modal draws a box over whatever the views below drew.
     */
    public function draw(Frame $frame, int $rows): void;

    /**
     * One key while this view is on top. Return a Done to end its Screen::run() with that value, null to keep going;
     * throw TuiCancelled to step back (Esc, Ctrl+C). Nested modals are fine: call $screen->pick() and friends from here.
     *
     * @throws TuiCancelled
     */
    public function handle(Key $key, Screen $screen): ?Done;

    /** Key hints for the left part of the footer while this view is on top. */
    public function hints(): string;

    /** Typed text belongs to this view: pastes and multi-character bursts reach it instead of being dropped as possible hotkeys. */
    public function takesText(): bool;
}
