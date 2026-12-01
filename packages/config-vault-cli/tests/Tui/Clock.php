<?php

declare(strict_types=1);

namespace Tests\Tui;

/** A controlled clock for Screen (double clicks): time stands still until a test moves it. */
final class Clock
{
    public function __construct(
        public float $now = 1000.0,
    ) {}

    public function __invoke(): float
    {
        return $this->now;
    }

    /** A script step that moves the clock on by $seconds. */
    public function after(float $seconds): \Closure
    {
        return function () use ($seconds): void {
            $this->now += $seconds;
        };
    }
}
