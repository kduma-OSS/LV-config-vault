<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use App\Editor\CellRevealer;
use App\Editor\KeyBusy;
use App\Editor\KeyTtl;
use App\Editor\KeyUnlock;
use App\Editor\PromptBroker;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;
use Symfony\Component\Process\Exception\ProcessSignaledException;

/**
 * Reveals one secret in the full-screen editor: TuiEditor's reveal closure is reveal(...). The request is checked first
 * (CellRevealer::locate(), no key touched). When the private key is not in memory and its source may prompt (a PIN or a touch),
 * there are two ways to get it:
 *
 *  - The age envelope (KeyResolver::promptsThrough() is 'envelope') when a prompt broker can be made: inside the editor. A KeyUnlock
 *    job runs in the background and App\Tui\UnlockView shows its questions (the PIN in a masked field), the touch state, the log and
 *    a failure with the PIN tries left; Esc cancels the job. Ctrl+T in the panel cancels it and takes the other way for this reveal.
 *  - A key command (gpg, op, pass…: it may ask on /dev/tty itself, which no broker sees), a system without a broker, or Ctrl+T: the
 *    editor hands the terminal over: suspend() to the normal screen, a hint, the command started and polled without reading the
 *    input (the child owns the terminal), and on a failure the message stays readable until Enter.
 *
 * Either way a failure offers Retry or Back (never an automatic retry); a success shows the value in a closable view. Closing it
 * repaints everything from scratch, so neither the screen nor the previous-frame buffer of the Tty keeps the plaintext.
 *
 * The private key is dropped after the TTL (checked on every tick of the Screen, so never while a key command runs: the tick skips
 * it while an unlock job runs, and the Screen does not pump while suspended; the open value view closes then) and by shutdown(),
 * which the command calls on every way out (it also stops a running job and removes its broker directory).
 *
 * Wiring: the CellRevealer must be built by the caller over the same KeyResolver with onReveal: $ttl->touch(...) (as
 * App\Editor\Editor does), so every use of the key restarts the TTL.
 *
 * @internal
 */
final class SecretReveal
{
    /** How often the running key command is polled (as KeyCommand::wait()). */
    private const int POLL_MICROSECONDS = 20_000;

    /** Ctrl+C arrived while the key command ran. */
    private bool $interrupted = false;

    /** The value view is open (the TTL closes it). */
    private bool $showing = false;

    /** The TTL dropped the key while the value view was open. */
    private bool $expired = false;

    private ?\Closure $detach;

    private readonly KeyUnlock $unlock;

    /** @var \Closure(): ?PromptBroker */
    private readonly \Closure $brokers;

    /** The broker made for the job begin() is about to start (KeyUnlock takes it through takeBroker()). */
    private ?PromptBroker $broker = null;

    /**
     * @param  CellRevealer  $revealer  over $keys, built with onReveal: $ttl->touch(...)
     * @param  int  $ttlSeconds  the key is forgotten this long after its last use
     * @param  \Closure(string): string  $hint  the line shown on the normal screen before a key command or the envelope runs there
     * @param  ?\Closure(): ?PromptBroker  $brokers  makes the prompt broker of an unlock job in the editor (default
     *                                               PromptBroker::create()); null from it: not possible here, the envelope runs on the normal screen as well
     */
    public function __construct(
        private readonly Screen $screen,
        private readonly CellRevealer $revealer,
        private readonly KeyResolver $keys,
        private readonly KeyTtl $ttl,
        private readonly int $ttlSeconds,
        private readonly \Closure $hint,
        ?\Closure $brokers = null,
    ) {
        $this->brokers = $brokers ?? static fn (): ?PromptBroker => PromptBroker::create();
        $this->unlock = new KeyUnlock($keys, $ttl->touch(...), $this->takeBroker(...), passStderr: false);
        $this->detach = $screen->onTick($this->tick(...));
    }

    /**
     * Reveals $name of $column (the closure TuiEditor gets). The environment of the key is the one locate() finds for the column;
     * the argument is only there to fit TuiEditor's closure. Errors end up in the status line or the Retry/Back picker.
     *
     * @throws InputClosed
     */
    public function reveal(string $column, string $name, ?string $env = null, bool $disabled = false): void
    {
        try {
            $env = $this->revealer->locate($column, $name, $disabled)['env'];
        } catch (VaultException $e) {
            $this->screen->status(OutputSafe::clean($e->getMessage()), Screen::ERROR);

            return;
        }

        if (! $this->unlock($env)) {
            return;
        }

        try {
            $value = $this->revealer->reveal($column, $name, $disabled);
        } catch (VaultException $e) {
            $this->screen->status(OutputSafe::clean($e->getMessage()), Screen::ERROR);

            return;
        }

        $this->display($column, $name, $value);
    }

    /**
     * Forgets every private key, stops the TTL check and a running unlock job (its broker directory is removed); the command calls
     * it on every way out of the editor.
     */
    public function shutdown(): void
    {
        if ($this->detach !== null) {
            ($this->detach)();
            $this->detach = null;
        }

        $this->unlock->shutdown();
        $this->keys->forget();
    }

    /**
     * Makes sure the key of $env is in memory when its source may prompt (the other sources are left to the reveal itself). The
     * message of a failure that is not retried ends up in the status line.
     *
     * @return bool true: go on with the reveal
     *
     * @throws InputClosed
     */
    private function unlock(string $env): bool
    {
        $terminal = false; // after a hand-over (and for a key command) a retry stays on the normal screen
        $tries = null;

        while (true) {
            if ($this->keys->isResolved($env) || ! $this->keys->mayPrompt($env)) {
                return true;
            }

            $outcome = $terminal || $this->keys->promptsThrough($env) !== 'envelope'
                ? UnlockView::TERMINAL
                : $this->unlockInEditor($env, $tries);

            if ($outcome === UnlockView::TERMINAL) {
                $terminal = true;
                $failure = $this->unlockInTerminal($env);

                if ($failure === null) {
                    return true;
                }

                if (! $this->retry($env, $failure)) {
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
    private function unlockInEditor(string $env, ?int &$tries): string
    {
        $this->broker = ($this->brokers)();

        if ($this->broker === null) {
            return UnlockView::TERMINAL;
        }

        try {
            $job = $this->unlock->begin($env);
        } catch (KeyBusy $e) {
            // one job at a time, and every job of this editor ends with its panel: not expected to happen
            $this->screen->status(OutputSafe::clean($e->getMessage()).' Try again when it is done.', Screen::ERROR);

            return UnlockView::BACK;
        } catch (VaultException $e) {
            return $this->failedToStart($env, ['message' => $e->getMessage(), 'detail' => $e->detail()]);
        } catch (\RuntimeException $e) {
            // not a VaultException: its message is not known to be free of key material, so only its kind is shown
            return $this->failedToStart($env, ['message' => sprintf('Vault: reading the private key for environment "%s" failed (%s).', $env, $e::class), 'detail' => []]);
        } finally {
            // begin() takes the broker only when it starts a job; otherwise it is closed here
            $this->closeBroker();
        }

        if ($job === null) {
            return UnlockView::DONE; // nothing to wait for: the key is in memory now, or nothing would prompt any more
        }

        $view = new UnlockView($this->unlock, $job['job'], $env, $tries);
        $outcome = $view->run($this->screen);
        $tries = $view->triesLeft();

        if ($outcome === UnlockView::BACK) {
            $failure = $view->failure();

            if ($failure === null) {
                $this->screen->status(sprintf('Reading the private key for environment "%s" was cancelled.', OutputSafe::clean($env)));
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
    private function failedToStart(string $env, array $failure): string
    {
        if ($this->retry($env, $failure)) {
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
    private function unlockInTerminal(string $env): ?array
    {
        $this->interrupted = false;

        return $this->screen->tty()->suspend(
            fn (): ?array => $this->runSuspended($env),
            function (): void {
                // from the SIGINT handler: only a flag, the poll loop stops the command
                $this->interrupted = true;
            },
        );
    }

    /** @return ?array{message: string, detail: list<string>} */
    private function runSuspended(string $env): ?array
    {
        $tty = $this->screen->tty();
        $tty->print(OutputSafe::clean(($this->hint)($env))."\n");
        $command = null;

        try {
            $command = $this->keys->startAsync($env);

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

            $this->keys->complete($env, $command);
            $this->ttl->touch(); // the key is memoised now: the TTL runs from here even if the reveal itself fails

            return null;
        } catch (VaultException $e) {
            $failure = ['message' => $e->getMessage(), 'detail' => $e->detail()];
        } catch (ProcessSignaledException $e) {
            $failure = ['message' => sprintf('Vault: the key command for environment "%s" was killed by signal %d.', $env, $e->getSignal()), 'detail' => []];
        } catch (InputClosed $e) {
            throw $e;
        } catch (\Exception $e) {
            // not a VaultException: its message is not known to be free of key material, so only its kind is shown
            $failure = ['message' => sprintf('Vault: the key command for environment "%s" failed (%s).', $env, $e::class), 'detail' => []];
        } finally {
            if ($command?->running() === true) {
                $command->stop();
            }
        }

        if ($this->interrupted) {
            $failure['message'] = sprintf('Vault: resolving the private key for environment "%s" was cancelled with Ctrl+C.', $env);
        }

        // a killed child (age) may have left echo off; the message and the Enter below need a sane terminal
        $tty->cooked();
        $tty->print("\n".OutputSafe::clean($failure['message'])."\nPress Enter to return to the editor.");
        $tty->readLine();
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
    private function retry(string $env, array $failure): bool
    {
        $note = [];

        foreach ([$failure['message'], ...$failure['detail']] as $line) {
            array_push($note, ...explode("\n", wordwrap(OutputSafe::clean($line, '?', false), 76)));
        }

        try {
            // no forget($env) first: complete() memoises only a key that worked, so startAsync() runs the command afresh
            return $this->screen->pick('Key for '.$env, ['retry' => 'Retry', 'back' => 'Back'], 'back', implode("\n", $note)) === 'retry';
        } catch (TuiCancelled) {
            return false;
        }
    }

    /** The value in a closable view; afterwards a full repaint and a best-effort wipe of the local copies. */
    private function display(string $column, string $name, #[\SensitiveParameter] string $value): void
    {
        $lines = array_map(static fn (string $line): string => OutputSafe::clean($line), explode("\n", $value));
        $styles = [];

        if (($replaced = OutputSafe::replaced($value)) > 0) {
            $styles[count($lines) + 1] = Style::YELLOW;
            array_push($lines, '', $replaced.' control character(s) are shown as ?; use export for the exact value.');
        }

        $label = OutputSafe::clean($name.' in '.$column);
        $this->showing = true;
        $this->expired = false;

        try {
            $this->screen->show($label, $lines, 'Enter/Esc: hide', $styles, ['Hide' => Key::ENTER]);
        } finally {
            $this->showing = false;
            self::wipe($value);

            foreach (array_keys($lines) as $i) {
                self::wipe($lines[$i]);
            }

            unset($value, $lines);
            // the next draw repaints the whole screen, and the Tty forgets the frame that held the value
            $this->screen->tty()->invalidate();
            $this->screen->redraw();
        }

        $this->screen->status($this->takeExpired()
            ? 'The key was dropped after '.self::duration($this->ttlSeconds).'; the value is hidden.'
            : $label.' was shown once and is hidden again.');
    }

    /**
     * Whether the TTL closed the value view (tick() sets the flag while Screen::show() runs).
     *
     * @phpstan-impure
     */
    private function takeExpired(): bool
    {
        [$expired, $this->expired] = [$this->expired, false];

        return $expired;
    }

    private function tick(Screen $screen): void
    {
        // not while an unlock job runs (as App\Editor\Editor does): the job touches the TTL when it is done
        if ($this->unlock->running() || ! $this->ttl->expired($this->ttlSeconds)) {
            return;
        }

        $this->keys->forget();

        if ($this->showing) {
            $this->expired = true;
            $screen->finish();
        }
    }

    /**
     * Overwrites the string's buffer where PHP lets it (sodium_memzero); copies made elsewhere (the frames already drawn, PHP's own
     * buffers) are not reached.
     */
    private static function wipe(?string &$text): void
    {
        if ($text !== null && $text !== '' && function_exists('sodium_memzero')) {
            sodium_memzero($text);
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
