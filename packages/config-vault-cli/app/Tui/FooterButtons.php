<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * A view (the matrix) whose footer becomes a row of buttons while the mouse is on, instead of mouseHints(). Screen lays them out:
 * as many as fit left of the right part of the footer, chosen by priority (lowest first; the ones with the lowest priorities should
 * always fit, even at the minimum width) and drawn in the order given. A click on one sends its key to the view's handle(), as if it
 * was typed (see App\Tui\Buttons for which clicks count). With the mouse off the footer shows hints() as always.
 *
 * @internal
 */
interface FooterButtons extends MouseView
{
    /**
     * @return list<array{key: string, label: string, press: Key, priority: int}> in the order shown; "key" is what the button shows
     *                                                                            of its key ("Enter", "s"), "label" what it does
     */
    public function footerButtons(): array;
}
