<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

use KDuma\ConfigVault\KeyCommand;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\VaultException;

/**
 * Runs the key command (or the age envelope) of one environment in the background (at most one job), so the editor keeps serving while a person types a PIN or
 * touches a device. The finished job stays queryable until the next begin(). Nothing here ever holds or returns the key: on success it is
 * memoized in the KeyResolver and the next reveal comes from there.
 */
final class KeyUnlock
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    private ?string $id = null;

    private ?string $env = null;

    private ?KeyCommand $command = null;

    private string $state = self::DONE;

    /** @var ?array{message: string, detail: list<string>} */
    private ?array $error = null;

    /** @var array{elapsed: int, timeout: int, log: list<string>}|null frozen when the job ends */
    private ?array $final = null;

    /** @param  ?\Closure(): void  $onUnlocked  called when a key was unlocked (resets the key TTL) */
    public function __construct(
        private readonly KeyResolver $keys,
        private readonly ?\Closure $onUnlocked = null,
    ) {}

    /**
     * Starts (or attaches to) the job of $env. Null when no background work is needed (key already known or nothing would prompt).
     *
     * @return array{job: string, env: string}|null
     *
     * @throws KeyBusy when another environment is being unlocked
     */
    public function begin(string $env): ?array
    {
        $this->pump();

        if ($this->state === self::RUNNING) {
            if ($this->env !== $env) {
                if (! $this->keys->needsUnlock($env)) {
                    return null; // nothing to wait for: the reveal can proceed while the other job runs
                }

                throw new KeyBusy((string) $this->env);
            }

            return ['job' => (string) $this->id, 'env' => $env];
        }

        $command = $this->keys->startAsync($env);

        if ($command === null) {
            return null;
        }

        $this->id = bin2hex(random_bytes(8));
        $this->env = $env;
        $this->command = $command;
        $this->state = self::RUNNING;
        $this->error = null;
        $this->final = null;

        return ['job' => $this->id, 'env' => $env];
    }

    public function running(): bool
    {
        return $this->state === self::RUNNING;
    }

    /** Non-blocking: finishes the job when its command is done. */
    public function pump(): void
    {
        if ($this->state !== self::RUNNING || $this->command === null || $this->env === null || $this->command->running()) {
            return;
        }

        $command = $this->command;

        try {
            $this->keys->complete($this->env, $command);
            $this->finish(self::DONE);

            if ($this->onUnlocked !== null) {
                ($this->onUnlocked)();
            }
        } catch (VaultException $e) {
            $this->error = ['message' => $e->getMessage(), 'detail' => $e->detail()];
            $this->finish(self::FAILED);
        }
    }

    /** @return array<string, mixed>|null null for an unknown job */
    public function status(string $job): ?array
    {
        if ($job !== $this->id || $this->env === null) {
            return null;
        }

        $this->pump();

        return $this->describe();
    }

    /** True when $job is known (a finished job counts: cancelling it changes nothing). */
    public function cancel(string $job): bool
    {
        if ($job !== $this->id) {
            return false;
        }

        if ($this->state === self::RUNNING) {
            $this->command?->stop();
            $this->finish(self::CANCELLED);
        }

        return true;
    }

    /** Stops a running command (the editor is going down). */
    public function shutdown(): void
    {
        if ($this->state === self::RUNNING) {
            $this->command?->stop();
            $this->finish(self::CANCELLED);
        }
    }

    private function finish(string $state): void
    {
        if ($this->command !== null) {
            $this->final = ['elapsed' => $this->command->elapsed(), 'timeout' => $this->command->timeout(), 'log' => $this->command->stderrLines()];
        }

        $this->state = $state;
        $this->command = null;
    }

    /** The one place that builds the status document: extend it here. @return array<string, mixed> */
    private function describe(): array
    {
        $now = $this->final ?? ['elapsed' => $this->command?->elapsed() ?? 0, 'timeout' => $this->command?->timeout() ?? 0, 'log' => $this->command?->stderrLines() ?? []];

        $status = [
            'job' => $this->id,
            'env' => $this->env,
            'state' => $this->state,
            'elapsed' => $now['elapsed'],
            'timeout' => $now['timeout'],
            'log' => $now['log'],
        ];

        if ($this->state === self::FAILED && $this->error !== null) {
            $error = $this->error;
            $triesLeft = null;
            $locked = false;

            foreach ($error['detail'] as $line) {
                if (preg_match('/(\d+) tr(?:y|ies) remaining/', $line, $m)) {
                    $triesLeft = (int) $m[1];

                    if ($triesLeft === 0) {
                        $locked = true;
                    }
                }

                if (preg_match('/PIN (?:is )?(?:locked|blocked)/i', $line)) {
                    $locked = true;
                }
            }

            if ($triesLeft !== null) {
                $error['triesLeft'] = $triesLeft;
            }

            if ($locked) {
                $error['locked'] = true;
            }

            $status['error'] = $error;
        }

        return $status;
    }
}
