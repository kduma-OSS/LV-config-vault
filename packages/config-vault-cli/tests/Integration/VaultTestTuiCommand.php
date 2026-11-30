<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Commands\TuiCommand;
use App\Editor\ChangeSet;
use App\Editor\SavePlan;
use App\Tui\Tty;
use Tests\Tui\FakeTty;

/** tui on a scripted terminal, with controllable "is this Windows", "is there a terminal" and "can this system drive one" answers and a hook before the write. */
class VaultTestTuiCommand extends TuiCommand
{
    public static bool $tty = true;

    public static bool $supported = true;

    /** The terminal the command runs on; null makes tty() fail loudly (a test that must never reach it). */
    public static ?FakeTty $fake = null;

    public static ?\Closure $beforeSave = null;

    public static bool $windows = false;

    public static function reset(): void
    {
        self::$tty = true;
        self::$supported = true;
        self::$fake = null;
        self::$beforeSave = null;
        self::$windows = false;
    }

    #[\Override]
    protected function interactive(): bool
    {
        return self::$tty;
    }

    #[\Override]
    protected function windows(): bool
    {
        return self::$windows;
    }

    #[\Override]
    protected function terminalSupported(): bool
    {
        return self::$supported;
    }

    #[\Override]
    protected function tty(): Tty
    {
        return self::$fake ?? throw new \LogicException('The command asked for a terminal this test did not provide.');
    }

    #[\Override]
    protected function persist(SavePlan $plan, array $etags, ChangeSet $set): array
    {
        if (self::$beforeSave !== null) {
            (self::$beforeSave)();
        }

        return parent::persist($plan, $etags, $set);
    }
}
