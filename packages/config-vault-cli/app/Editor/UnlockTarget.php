<?php

declare(strict_types=1);

namespace App\Editor;

use KDuma\ConfigVault\KeyCommand;
use KDuma\ConfigVault\VaultException;

/**
 * One key that may need an interactive unlock (a PIN, a touch, a key command): the per-environment decryption key, later the signing
 * key. KeyUnlock (web editor) and App\Tui\KeyAccess (terminal editor) drive it without knowing which key it is. An instance is cheap
 * and holds no key material itself: a found key is memoized by whatever the target wraps.
 */
interface UnlockTarget
{
    /** Short name used in titles and the job status ("dev"); two targets with the same label are the same key. */
    public function label(): string;

    /** How messages call the key: `environment "dev"`. */
    public function displayName(): string;

    /** The key is in memory already. */
    public function isResolved(): bool;

    /** start() would run a command: the key is not in memory and its source prompts. */
    public function needsUnlock(): bool;

    /** Resolving the key would run a key command or read an age envelope (a PIN or touch may be asked). */
    public function mayPrompt(): bool;

    /** @return 'command'|'envelope'|null */
    public function promptsThrough(): ?string;

    /**
     * Starts the key command without waiting; null when nothing needs to run.
     *
     * @param  array<string, string>  $environment  extra variables for the child (the prompt broker's)
     * @param  bool  $passStderr  false: the child's stderr is only collected, never copied raw to the terminal
     *
     * @throws VaultException
     */
    public function start(array $environment = [], bool $passStderr = true): ?KeyCommand;

    /**
     * Takes the finished command's output and memoizes the key.
     *
     * @throws VaultException with detail() when the command failed
     */
    public function complete(KeyCommand $command): void;

    /** Drops the memoized key. */
    public function forget(): void;
}
