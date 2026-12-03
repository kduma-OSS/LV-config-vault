<?php

declare(strict_types=1);

namespace App\Editor;

use KDuma\ConfigVault\KeyCommand;
use KDuma\ConfigVault\KeyResolver;

/** The decryption key of one environment, resolved by a KeyResolver. */
final readonly class EnvKeyTarget implements UnlockTarget
{
    public function __construct(private KeyResolver $keys, private string $env) {}

    #[\Override]
    public function label(): string
    {
        return $this->env;
    }

    #[\Override]
    public function displayName(): string
    {
        return sprintf('environment "%s"', $this->env);
    }

    #[\Override]
    public function isResolved(): bool
    {
        return $this->keys->isResolved($this->env);
    }

    #[\Override]
    public function needsUnlock(): bool
    {
        return $this->keys->needsUnlock($this->env);
    }

    #[\Override]
    public function mayPrompt(): bool
    {
        return $this->keys->mayPrompt($this->env);
    }

    #[\Override]
    public function promptsThrough(): ?string
    {
        return $this->keys->promptsThrough($this->env);
    }

    #[\Override]
    public function start(array $environment = [], bool $passStderr = true): ?KeyCommand
    {
        return $this->keys->startAsync($this->env, $environment, $passStderr);
    }

    #[\Override]
    public function complete(KeyCommand $command): void
    {
        $this->keys->complete($this->env, $command);
    }

    #[\Override]
    public function forget(): void
    {
        $this->keys->forget($this->env);
    }
}
