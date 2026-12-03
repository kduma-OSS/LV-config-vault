<?php

declare(strict_types=1);

namespace App\Editor;

use KDuma\ConfigVault\KeyCommand;
use KDuma\ConfigVault\VaultException;

/**
 * Runs the key command (or the age envelope) of one key (an UnlockTarget) in the background (at most one job, whatever the key), so the editor keeps serving while a person types a PIN or
 * touches a device. The finished job stays queryable until the next begin(). Nothing here ever holds or returns the key: on success it is
 * memoized by the target and the next reveal comes from there.
 */
final class KeyUnlock
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    private ?string $id = null;

    private ?UnlockTarget $target = null;

    private ?KeyCommand $command = null;

    private string $state = self::DONE;

    /** @var ?array{message: string, detail: list<string>} */
    private ?array $error = null;

    /** @var array{elapsed: int, timeout: int, log: list<string>}|null frozen when the job ends */
    private ?array $final = null;

    private ?PromptBroker $broker = null;

    /** @var ?float when the outstanding prompt appeared (the key command clock is paused meanwhile) */
    private ?float $promptSince = null;

    /** @var array<string, string> error texts reported by the plugin (bare text => labelled), kept after the broker is closed */
    private array $pluginErrors = [];

    /** @var int how many broker events were taken over already */
    private int $eventsSeen = 0;

    /** @var \Closure(): ?PromptBroker */
    private readonly \Closure $brokerFactory;

    /**
     * @param  ?\Closure(UnlockTarget): void  $onUnlocked  called with the target when a key was unlocked (the editor resets the TTL that belongs to that key; extra arguments are ignored by closures that take none)
     * @param  ?\Closure(): ?PromptBroker  $brokerFactory  creates the broker of a job (null result: no browser prompts); default PromptBroker::create()
     * @param  int  $promptSeconds  how long one prompt may wait for an answer before it is failed
     * @param  bool  $passStderr  false for a caller that shows the job's output itself (the terminal editor): the child's stderr is only
     *                            collected and cleaned, never copied raw to the terminal; the web editor keeps the pass-through
     */
    public function __construct(
        private readonly ?\Closure $onUnlocked = null,
        ?\Closure $brokerFactory = null,
        private readonly int $promptSeconds = 120,
        private readonly bool $passStderr = true,
    ) {
        $this->brokerFactory = $brokerFactory ?? static fn (): ?PromptBroker => PromptBroker::create();
    }

    /**
     * Starts (or attaches to) the job of $target. Null when no background work is needed (key already known or nothing would prompt).
     *
     * @return array{job: string, env: string}|null env is the label of the target
     *
     * @throws KeyBusy when another key is being unlocked
     * @throws VaultException when the command cannot even be started (e.g. the age binary is missing)
     * @throws \RuntimeException when the process cannot be started
     */
    public function begin(UnlockTarget $target): ?array
    {
        $this->pump();

        if ($this->state === self::RUNNING && $this->target !== null) {
            if ($this->target->label() !== $target->label()) {
                if (! $target->needsUnlock()) {
                    return null; // nothing to wait for: the reveal can proceed while the other job runs
                }

                throw new KeyBusy($this->target->label(), $this->target->displayName());
            }

            return ['job' => (string) $this->id, 'env' => $target->label()];
        }

        if ($target->isResolved() || ! $target->mayPrompt()) {
            return null;
        }

        $broker = ($this->brokerFactory)();

        try {
            $command = $target->start($broker?->environment() ?? [], $this->passStderr);
        } catch (\Throwable $e) {
            $broker?->close();

            throw $e;
        }

        if ($command === null) {
            $broker?->close();

            return null;
        }

        $this->broker = $broker;
        $this->promptSince = null;
        $this->pluginErrors = [];
        $this->eventsSeen = 0;

        $this->id = bin2hex(random_bytes(8));
        $this->target = $target;
        $this->command = $command;
        $this->state = self::RUNNING;
        $this->error = null;
        $this->final = null;

        return ['job' => $this->id, 'env' => $target->label()];
    }

    public function running(): bool
    {
        return $this->state === self::RUNNING;
    }

    /** The label of the key that the running job unlocks (null when nothing runs). */
    public function runningLabel(): ?string
    {
        return $this->state === self::RUNNING ? $this->target?->label() : null;
    }

    /** Non-blocking: finishes the job when its command is done. */
    public function pump(): void
    {
        if ($this->state !== self::RUNNING || $this->command === null || $this->target === null) {
            return;
        }

        $command = $this->command;
        $this->broker?->pump();
        $this->collectEvents($command);
        $this->watchPrompt($command);

        if ($command->running()) {
            return;
        }

        $this->broker?->pump(); // what the helpers sent just before the command ended
        $this->collectEvents($command);

        try {
            $this->target->complete($command);
            $this->finish(self::DONE);

            if ($this->onUnlocked !== null) {
                ($this->onUnlocked)($this->target);
            }
        } catch (VaultException $e) {
            $this->error = ['message' => $e->getMessage(), 'detail' => $this->withPluginErrors($e->detail())];
            $this->finish(self::FAILED);
        }
    }

    /** Stops the key command clock while a person is asked (the answer may take long) and fails a prompt nobody answers in time. */
    private function watchPrompt(KeyCommand $command): void
    {
        $prompt = $this->broker?->prompt();

        if ($prompt === null) {
            if ($this->promptSince !== null) {
                $this->promptSince = null;
                $command->resumeClock();
            }

            return;
        }

        if ($this->promptSince === null) {
            $this->promptSince = microtime(true);
            $command->pauseClock();
        } elseif (microtime(true) - $this->promptSince > $this->promptSeconds) {
            $this->broker?->answer($prompt['id'], ['fail' => true]);
            $this->promptSince = null; // a plugin that asks again gets its own full time window
            $command->resumeClock();
        }
    }

    /** Takes over what the plugin said: messages go to the log (age discards them), errors are kept for the failure detail. */
    private function collectEvents(KeyCommand $command): void
    {
        $events = $this->broker?->events() ?? [];

        foreach (array_slice($events, $this->eventsSeen) as $event) {
            $text = $command->clean($event['text']);

            if ($text === '') {
                continue;
            }

            if ($event['type'] === 'message') {
                $command->note($this->label($event['source'], $command).$text);
            } elseif ($event['type'] === 'error') {
                $this->pluginErrors[$text] = $this->label($event['source'], $command).$text;
            }
        }

        $this->eventsSeen = count($events);
    }

    private function label(string $source, KeyCommand $command): string
    {
        $source = $command->clean($source);

        return $source === '' ? '' : 'age-plugin-'.$source.': ';
    }

    /**
     * Plugin errors first, unless the stderr lines say it already (the helper copies them there).
     *
     * @param  list<string>  $detail
     * @return list<string>
     */
    private function withPluginErrors(array $detail): array
    {
        $extra = [];

        foreach ($this->pluginErrors as $text => $labelled) {
            foreach ($detail as $line) {
                if (str_contains($line, (string) $text)) {
                    continue 2;
                }
            }

            $extra[] = $labelled;
        }

        return [...$extra, ...$detail];
    }

    /**
     * Gives the outstanding prompt its answer: ['value' => string] | ['confirm' => bool] | ['dismiss' => true] | ['fail' => true].
     *
     * @param  array<string, mixed>  $reply
     * @return bool|null null for an unknown job, false when $prompt is not the outstanding prompt (stale), true when delivered
     */
    public function answer(string $job, int $prompt, #[\SensitiveParameter] array $reply): ?bool
    {
        if ($job !== $this->id || $this->target === null) {
            return null;
        }

        $this->pump();

        if ($this->state !== self::RUNNING || $this->broker === null || ($this->broker->prompt()['id'] ?? null) !== $prompt) {
            return false;
        }

        if (isset($reply['value']) && is_string($reply['value'])) {
            $this->command?->redact($reply['value']);
        }

        if (! $this->broker->answer($prompt, $reply)) {
            return false;
        }

        if ($this->promptSince !== null) {
            $this->promptSince = null;
            $this->command?->resumeClock();
        }

        return true;
    }

    /** @return array<string, mixed>|null null for an unknown job */
    public function status(string $job): ?array
    {
        if ($job !== $this->id || $this->target === null) {
            return null;
        }

        $this->pump();

        return $this->describe();
    }

    /** The label of the key that $job unlocks (null for an unknown job). */
    public function targetLabel(string $job): ?string
    {
        return $job === $this->id ? $this->target?->label() : null;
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

    /**
     * Takes back the key of a job that finished successfully (the person cancelled in the very moment it ended): "cancelled" must
     * mean that nothing was unlocked. Any other state is left alone.
     */
    public function discard(string $job): void
    {
        if ($job === $this->id && $this->state === self::DONE && $this->target !== null) {
            $this->target->forget();
        }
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

        $this->broker?->close();
        $this->broker = null;
        $this->promptSince = null;
        $this->state = $state;
        $this->command = null;
    }

    /** The one place that builds the status document: extend it here. @return array<string, mixed> */
    private function describe(): array
    {
        $now = $this->final ?? ['elapsed' => $this->command?->elapsed() ?? 0, 'timeout' => $this->command?->timeout() ?? 0, 'log' => $this->command?->stderrLines() ?? []];

        $status = [
            'job' => $this->id,
            'env' => $this->target?->label(),
            'state' => $this->state,
            'elapsed' => $now['elapsed'],
            'timeout' => $now['timeout'],
            'log' => $now['log'],
        ];

        if ($this->state === self::RUNNING && $this->command !== null && $this->broker !== null) {
            $prompt = $this->broker->prompt();

            if ($prompt !== null) {
                $status['prompt'] = $this->describePrompt($prompt, $this->command);
            } elseif ($this->broker->waiting()) {
                $status['status'] = 'waiting-device';
            }
        }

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

    /**
     * @param  array{id: int, kind: string, source: string, text: string, yes?: string, no?: string}  $prompt
     * @return array<string, mixed>
     */
    private function describePrompt(array $prompt, KeyCommand $command): array
    {
        $data = ['id' => $prompt['id'], 'kind' => $prompt['kind'], 'source' => $command->clean($prompt['source']), 'text' => $command->clean($prompt['text'])];

        foreach (['yes', 'no'] as $label) {
            if (isset($prompt[$label])) {
                $data[$label] = $command->clean($prompt[$label]);
            }
        }

        return $data;
    }
}
