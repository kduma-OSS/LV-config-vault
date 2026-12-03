<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use App\Editor\KeyBusy;
use App\Editor\KeyUnlock;
use App\Editor\PromptBroker;
use App\Editor\UnlockTarget;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;
use Symfony\Component\Process\Exception\ProcessSignaledException;

/**
 * Gets one key (an App\Editor\UnlockTarget) into memory in the full-screen editor when its source may prompt (a PIN or a touch); the
 * other sources are left to the caller's own lookup. There are two ways:
 *
 *  - The age envelope (UnlockTarget::promptsThrough() is 'envelope') when a prompt broker can be made: inside the editor. A KeyUnlock
 *    job runs in the background and App\Tui\UnlockView shows its questions (the PIN in a masked field), the touch state, the log and
 *    a failure with the PIN tries left; Esc cancels the job. Ctrl+T in the panel cancels it and takes the other way for this call.
 *  - A key command (gpg, op, pass...: it may ask on /dev/tty itself, which no broker sees), a system without a broker, or Ctrl+T: the
 *    editor hands the terminal over: suspend() to the normal screen, a hint, the command started and polled without reading the
 *    input (the child owns the terminal), and on a failure the message stays readable until Enter.
 *
 * Either way a failure offers Retry or Back (never an automatic retry). One instance has one job slot, shared by every target.
 *
 * @internal
 */
final class KeyAccess
{
    /** How often the running key command is polled (as KeyCommand::wait()). */
    private const int POLL_MICROSECONDS = 20_000;

    /** Ctrl+C arrived while the key command ran. */
    private bool $interrupted = false;

    private readonly KeyUnlock $unlock;

    /** @var \Closure(): ?PromptBroker */
    private readonly \Closure $brokers;

    /** The broker made for the job begin() is about to start (KeyUnlock takes it through takeBroker()). */
    private ?PromptBroker $broker = null;

    /**
     * @param  \Closure(UnlockTarget): string  $hint  the line shown on the normal screen before a key command or the envelope runs there
     * @param  ?\Closure(UnlockTarget): void  $onUnlocked  called with the target when a key was unlocked (resets the TTL of that key; a signing unlock must not touch the reveal TTL)
     * @param  ?\Closure(): ?PromptBroker  $brokers  makes the prompt broker of an unlock job in the editor (default
     *                                               PromptBroker::create()); null from it: not possible here, the envelope runs on the normal screen as well
     */
    public function __construct(
        private readonly Screen $screen,
        private readonly \Closure $hint,
        private readonly ?\Closure $onUnlocked = null,
        ?\Closure $brokers = null,
    ) {
        $this->brokers = $brokers ?? static fn (): ?PromptBroker => PromptBroker::create();
        $this->unlock = new KeyUnlock($onUnlocked, $this->takeBroker(...), passStderr: false);
    }

    /** An unlock job is running in the editor (the TTL check waits for it). */
    public function running(): bool
    {
        return $this->unlock->running();
    }

    /** Stops a running unlock job (its broker directory is removed). */
    public function shutdown(): void
    {
        $this->unlock->shutdown();
    }

    /**
     * Makes sure the key of $target is in memory when its source may prompt (the other sources are left to the caller). The message
     * of a failure that is not retried ends up in the status line.
     *
     * @return bool true: go on (the key is there, or comes from a source that does not prompt)
     *
     * @throws InputClosed
     */
    public function acquire(UnlockTarget $target): bool
    {
        $terminal = false; // after a hand-over (and for a key command) a retry stays on the normal screen
        $tries = null;

        while (true) {
            if ($target->isResolved() || ! $target->mayPrompt()) {
                return true;
            }

            $outcome = $terminal || $target->promptsThrough() !== 'envelope'
                ? UnlockView::TERMINAL
                : $this->unlockInEditor($target, $tries);

            if ($outcome === UnlockView::TERMINAL) {
                $terminal = true;
                $failure = $this->unlockInTerminal($target);

                if ($failure === null) {
                    return true;
                }

                if (! $this->retry($target, $failure)) {
                    $this->screen->status(OutputSafe::clean($failure['message']), Screen::ERROR);

                    return false;
                }

                continue;
            }

            if ($outcome !== UnlockView::RETRY) {
                return $outcome === UnlockView::DONE;
            }
        }
    }

    /**
     * The envelope as a background job, its questions answered in the editor (UnlockView).
     *
     * @return string an UnlockView outcome; TERMINAL also when no broker can be made here
     *
     * @throws InputClosed
     */
    private function unlockInEditor(UnlockTarget $target, ?int &$tries): string
    {
        $this->broker = ($this->brokers)();

        if ($this->broker === null) {
            return UnlockView::TERMINAL;
        }

        try {
            $job = $this->unlock->begin($target);
        } catch (KeyBusy $e) {
            // one job at a time, and every job of this editor ends with its panel: not expected to happen
            $this->screen->status(OutputSafe::clean($e->getMessage()).' Try again when it is done.', Screen::ERROR);

            return UnlockView::BACK;
        } catch (VaultException $e) {
            return $this->failedToStart($target, ['message' => $e->getMessage(), 'detail' => $e->detail()]);
        } catch (\RuntimeException $e) {
            // not a VaultException: its message is not known to be free of key material, so only its kind is shown
            return $this->failedToStart($target, ['message' => sprintf('Vault: reading the private key for %s failed (%s).', $target->displayName(), $e::class), 'detail' => []]);
        } finally {
            // begin() takes the broker only when it starts a job; otherwise it is closed here
            $this->closeBroker();
        }

        if ($job === null) {
            return UnlockView::DONE; // nothing to wait for: the key is in memory now, or nothing would prompt any more
        }

        $view = new UnlockView($this->unlock, $job['job'], $target, $tries);
        $outcome = $view->run($this->screen);
        $tries = $view->triesLeft();

        if ($outcome === UnlockView::BACK) {
            $failure = $view->failure();

            if ($failure === null) {
                $this->screen->status(sprintf('Reading the private key for %s was cancelled.', OutputSafe::clean($target->displayName())));
            } else {
                $this->screen->status(OutputSafe::clean($failure['message']), Screen::ERROR);
            }
        }

        return $outcome;
    }

    /**
     * begin() could not start the job (e.g. age is not installed): Retry or Back as after a failed run.
     *
     * @param  array{message: string, detail: list<string>}  $failure
     *
     * @throws InputClosed
     */
    private function failedToStart(UnlockTarget $target, array $failure): string
    {
        if ($this->retry($target, $failure)) {
            return UnlockView::RETRY;
        }

        $this->screen->status(OutputSafe::clean($failure['message']), Screen::ERROR);

        return UnlockView::BACK;
    }

    private function closeBroker(): void
    {
        $this->broker?->close();
        $this->broker = null;
    }

    /** For KeyUnlock::begin(): the broker made for this job, once. */
    private function takeBroker(): ?PromptBroker
    {
        [$broker, $this->broker] = [$this->broker, null];

        return $broker;
    }

    /**
     * Runs the key command (or the envelope) on the normal screen.
     *
     * @return ?array{message: string, detail: list<string>} null: the key is there now (or comes from a source that does not prompt)
     */
    private function unlockInTerminal(UnlockTarget $target): ?array
    {
        $this->interrupted = false;

        return $this->screen->tty()->suspend(
            fn (): ?array => $this->runSuspended($target),
            function (): void {
                // from the SIGINT handler: only a flag, the poll loop stops the command
                $this->interrupted = true;
            },
        );
    }

    /** @return ?array{message: string, detail: list<string>} */
    private function runSuspended(UnlockTarget $target): ?array
    {
        $tty = $this->screen->tty();
        $tty->print(OutputSafe::clean(($this->hint)($target))."\n");
        $command = null;

        try {
            $command = $target->start();

            if ($command === null) {
                return null;
            }

            $tty->print($this->limit($command->timeout())."\n");

            while ($command->running()) {
                if ($this->interrupted) {
                    $command->stop();

                    break;
                }

                // SIGTERM / SIGHUP / end of input: nobody is left to answer, and no key may be memoised from this run
                if ($tty->closed()) {
                    $command->stop();

                    throw new InputClosed;
                }

                usleep(self::POLL_MICROSECONDS);
            }

            $target->complete($command);
            // the key is memoised now: the TTL runs from here even if what follows fails
            if ($this->onUnlocked !== null) {
                ($this->onUnlocked)($target);
            }

            return null;
        } catch (VaultException $e) {
            $failure = ['message' => $e->getMessage(), 'detail' => $e->detail()];
        } catch (ProcessSignaledException $e) {
            $failure = ['message' => sprintf('Vault: the key command for %s was killed by signal %d.', $target->displayName(), $e->getSignal()), 'detail' => []];
        } catch (InputClosed $e) {
            throw $e;
        } catch (\Exception $e) {
            // not a VaultException: its message is not known to be free of key material, so only its kind is shown
            $failure = ['message' => sprintf('Vault: the key command for %s failed (%s).', $target->displayName(), $e::class), 'detail' => []];
        } finally {
            if ($command?->running() === true) {
                $command->stop();
            }
        }

        if ($this->interrupted) {
            $failure['message'] = sprintf('Vault: resolving the private key for %s was cancelled with Ctrl+C.', $target->displayName());
        }

        // a killed child (age) may have left echo off; the message and the Enter below need a sane terminal
        $tty->cooked();
        $tty->readLine("\n".OutputSafe::clean($failure['message'])."\nPress Enter to return to the editor.");
        $tty->print("\n");

        return $failure;
    }

    /** The line under the hint: how long the command may take and what Ctrl+C does. */
    private function limit(int $timeout): string
    {
        $limit = $timeout > 0 ? 'This can take up to '.self::duration($timeout) : 'There is no time limit';

        return $this->screen->tty()->interruptible()
            ? $limit.'; press Ctrl+C to cancel.'
            : $limit.'. Ctrl+C closes the editor and discards the pending changes.';
    }

    /**
     * Back in the editor after a failure: Retry or Back (the default; Esc too).
     *
     * @param  array{message: string, detail: list<string>}  $failure
     *
     * @throws InputClosed
     */
    private function retry(UnlockTarget $target, array $failure): bool
    {
        $note = [];

        foreach ([$failure['message'], ...$failure['detail']] as $line) {
            array_push($note, ...explode("\n", wordwrap(OutputSafe::clean($line, '?', false), 76)));
        }

        try {
            // no forget() first: complete() memoises only a key that worked, so startAsync() runs the command afresh
            return $this->screen->pick('Key for '.$target->label(), ['retry' => 'Retry', 'back' => 'Back'], 'back', implode("\n", $note)) === 'retry';
        } catch (TuiCancelled) {
            return false;
        }
    }

    private static function duration(int $seconds): string
    {
        if ($seconds > 0 && $seconds % 60 === 0) {
            $minutes = intdiv($seconds, 60);

            return $minutes.($minutes === 1 ? ' minute' : ' minutes');
        }

        return $seconds.($seconds === 1 ? ' second' : ' seconds');
    }
}
