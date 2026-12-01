<?php

declare(strict_types=1);

namespace Tests\Tui;

use App\Editor\UnlockTarget;
use KDuma\ConfigVault\KeyCommand;
use KDuma\ConfigVault\VaultException;

/** An UnlockTarget whose "key command" is a shell string; the key is whatever it prints, memoized in $key when it ends well. */
final class FakeUnlockTarget implements UnlockTarget
{
    public ?string $key = null;

    public int $starts = 0;

    public int $completes = 0;

    public int $forgets = 0;

    /** @var list<array<string, string>> */
    public array $environments = [];

    /** @param  'command'|'envelope'|null  $through */
    public function __construct(
        private readonly string $label,
        private readonly string $command,
        private readonly ?string $through = 'command',
        private readonly string $name = 'the fake key',
    ) {}

    public function label(): string
    {
        return $this->label;
    }

    public function displayName(): string
    {
        return $this->name;
    }

    public function isResolved(): bool
    {
        return $this->key !== null;
    }

    public function needsUnlock(): bool
    {
        return $this->key === null && $this->through !== null;
    }

    public function mayPrompt(): bool
    {
        return $this->through !== null;
    }

    public function promptsThrough(): ?string
    {
        return $this->through;
    }

    public function start(array $environment = [], bool $passStderr = true): ?KeyCommand
    {
        if ($this->key !== null) {
            return null;
        }

        $this->starts++;
        $this->environments[] = $environment;
        $name = $this->name;

        return KeyCommand::start($this->label, $this->command, 'fake', sys_get_temp_dir(), 30, $environment, $passStderr, static fn (?int $code, ?string $reason): VaultException => new VaultException(sprintf('Vault: the fake command for %s failed (%s).', $name, $code ?? $reason)));
    }

    public function complete(KeyCommand $command): void
    {
        $this->key = $command->output(withDetail: true);
        $this->completes++;
    }

    public function forget(): void
    {
        $this->key = null;
        $this->forgets++;
    }
}
