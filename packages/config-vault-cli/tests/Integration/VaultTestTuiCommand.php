<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Commands\TuiCommand;
use App\Editor\ChangeSet;
use App\Editor\SavePlan;
use Symfony\Component\Console\Input\InputInterface;

/** tui with a controllable "is there a terminal" answer and a hook between the review and the write. */
class VaultTestTuiCommand extends TuiCommand
{
    public static bool $tty = true;

    public static ?\Closure $beforeSave = null;

    public static bool $windows = false;

    /** Keep Laravel from replacing the faked prompts (Prompt::fake) with its console fallbacks. */
    public static bool $realPrompts = false;

    #[\Override]
    protected function configurePrompts(InputInterface $input): void
    {
        if (! self::$realPrompts) {
            parent::configurePrompts($input);
        }
    }

    /** Decides "the input is gone"; null = open. */
    public static ?\Closure $closed = null;

    #[\Override]
    protected function inputClosed(): bool
    {
        return self::$closed !== null && (self::$closed)();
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
    protected function persist(SavePlan $plan, array $etags, ChangeSet $set): array
    {
        if (self::$beforeSave !== null) {
            (self::$beforeSave)();
        }

        return parent::persist($plan, $etags, $set);
    }
}
