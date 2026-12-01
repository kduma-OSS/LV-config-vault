<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;

/**
 * A view that reacts to the mouse. Screen hands it only what the UI uses: left presses (with Mouse::$double set for a double click)
 * and the wheel; releases, other buttons, reports while the mouse is off and reports over the status line or the footer never arrive,
 * and a view that does not implement this interface gets no mouse events at all.
 *
 * Coordinates are frame cells, the same ones the view drew with in its last draw() (rows 0 .. $rows-1, full width). The view hit-tests
 * against the geometry it stored at that draw (a modal: the inner area Box::draw() returned), never against a recomputation, so a
 * click lands on what the user saw. A click that hits nothing, a modal's border or anything outside its box does nothing.
 *
 * @internal
 */
interface MouseView extends View
{
    /**
     * One mouse event while this view is on top; the same contract as View::handle().
     *
     * @throws TuiCancelled
     */
    public function mouse(Mouse $event, Screen $screen): ?Done;

    /** Key hints for the footer while the mouse is on (instead of hints()). */
    public function mouseHints(): string;
}
