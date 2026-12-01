<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * Returned by View::handle() to end the view's Screen::run() with $value. A plain return value cannot do this: null is a valid result
 * (show() returns nothing) and "keep running" must stay distinguishable from it.
 *
 * @internal
 */
final readonly class Done
{
    public function __construct(
        public mixed $value = null,
    ) {}
}
