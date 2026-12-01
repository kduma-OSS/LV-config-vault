<?php

declare(strict_types=1);

namespace App\Editor;

use App\Keys\KeyTarget;
use App\Keys\SigningKeyResolver;
use KDuma\ConfigVault\KeyCommand;

/** The signing key (one for all environments), resolved by a SigningKeyResolver, as a key the editors can unlock. */
final readonly class SigningKeyTarget implements UnlockTarget
{
    public function __construct(private SigningKeyResolver $keys) {}

    #[\Override]
    public function label(): string
    {
        return KeyTarget::SIGNING;
    }

    #[\Override]
    public function displayName(): string
    {
        return 'the signing key';
    }

    #[\Override]
    public function isResolved(): bool
    {
        return $this->keys->isResolved();
    }

    #[\Override]
    public function needsUnlock(): bool
    {
        return $this->keys->needsUnlock();
    }

    #[\Override]
    public function mayPrompt(): bool
    {
        return $this->keys->mayPrompt();
    }

    #[\Override]
    public function promptsThrough(): ?string
    {
        return $this->keys->promptsThrough();
    }

    #[\Override]
    public function start(array $environment = [], bool $passStderr = true): ?KeyCommand
    {
        return $this->keys->startAsync($environment, $passStderr);
    }

    #[\Override]
    public function complete(KeyCommand $command): void
    {
        $this->keys->complete($command);
    }

    #[\Override]
    public function forget(): void
    {
        $this->keys->forget();
    }
}
