<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Tests\Integration;

use KDuma\ConfigVault\YubikeyPlugin;
use KDuma\LaravelConfigVault\Commands\YubikeyCommand;
use Symfony\Component\Console\Input\InputInterface;

/** vault:yubikey whose plugin wizard and multiselect are scripted (there is no terminal in the tests). */
class VaultTestYubikeyCommand extends YubikeyCommand
{
    /** @var (callable(): void)|null */
    public static $wizard = null;

    /** @var (callable(array<string, string>, list<string>): list<string>)|null null runs the real prompt */
    public static $choose = null;

    public static int $wizardRuns = 0;

    /** Keep Laravel from replacing the faked prompts (Prompt::fake) with its console fallbacks. */
    public static bool $realPrompts = true;

    #[\Override]
    protected function configurePrompts(InputInterface $input): void
    {
        if (! self::$realPrompts) {
            parent::configurePrompts($input);
        }
    }

    #[\Override]
    protected function runWizard(YubikeyPlugin $plugin): void
    {
        self::$wizardRuns++;

        if (self::$wizard !== null) {
            (self::$wizard)();
        }
    }

    #[\Override]
    protected function chooseIdentities(array $options, array $defaults): array
    {
        return self::$choose !== null ? (self::$choose)($options, $defaults) : parent::chooseIdentities($options, $defaults);
    }
}
