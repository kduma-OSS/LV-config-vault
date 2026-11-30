<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/**
 * An extra key source for interactive tools (the standalone CLI enables the age envelope with it): it reads the
 * private key of an environment from somewhere that may ask for a PIN or a touch. The application boot never sets one.
 */
interface KeyEnvelope
{
    /** True when the envelope of $env exists and can be tried here. */
    public function usable(string $env): bool;

    /** What to do when the envelope of $env exists but cannot be used here (a sentence starting with a space, appended to the "no key" message). */
    public function setupHint(string $env): string;

    /**
     * @return string the (trimmed) private key
     *
     * @throws VaultException when it cannot be read
     */
    public function decrypt(string $env): string;

    /**
     * Starts reading the key without waiting for it (finish with the returned command's wait()/running() and output()).
     *
     * @param  array<string, string|false>  $environment  added to the environment of the child process (false unsets)
     * @param  bool  $passStderr  false: the child's stderr is only collected (KeyCommand::stderrLines()), never copied to this process's STDERR
     *
     * @throws VaultException when it cannot even be started
     */
    public function start(string $env, array $environment = [], bool $passStderr = true): KeyCommand;
}
