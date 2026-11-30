<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use App\Editor\CellRevealer;
use App\Editor\KeyTtl;
use KDuma\ConfigVault\KeyCommand;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;
use Symfony\Component\Process\Exception\ProcessSignaledException;

/**
 * Reveals one secret in the full-screen editor: TuiEditor's reveal closure is reveal(...). The request is checked first
 * (CellRevealer::locate(), no key touched). When the private key would come from a key command or the age envelope (a PIN or a
 * touch may be asked), the editor hands the terminal over: suspend() to the normal screen, a hint, the command started and polled
 * without reading the input (the child owns the terminal), and on a failure the message stays readable until Enter. Back in the
 * editor a failure offers Retry or Back (never an automatic retry); a success shows the value in a closable view. Closing it
 * repaints everything from scratch, so neither the screen nor the previous-frame buffer of the Tty keeps the plaintext.
 *
 * The private key is dropped after the TTL (checked on every tick of the Screen, so never while a key command runs: the Screen does
 * not pump while suspended; the open value view closes then) and by shutdown(), which the command calls on every way out.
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

    /**
     * @param  CellRevealer  $revealer  over $keys, built with onReveal: $ttl->touch(...)
     * @param  int  $ttlSeconds  the key is forgotten this long after its last use
     * @param  \Closure(string): string  $hint  the line shown before a key command or the envelope runs for an environment
     */
    public function __construct(
        private readonly Screen $screen,
        private readonly CellRevealer $revealer,
        private readonly KeyResolver $keys,
        private readonly KeyTtl $ttl,
        private readonly int $ttlSeconds,
        private readonly \Closure $hint,
    ) {
        $this->detach = $screen->onTick($this->tick(...));
    }

    /**
     * Reveals $name of $column (the closure TuiEditor gets). The environment of the key is the one locate() finds for the column;
     * the argument is only there to fit TuiEditor's closure. Errors end up in the status line or the Retry/Back picker.
     *
     * @throws InputClosed
     */
    public function reveal(string $column, string $name, ?string $env = null): void
    {
        try {
            $env = $this->revealer->locate($column, $name)['env'];
        } catch (VaultException $e) {
            $this->screen->status(OutputSafe::clean($e->getMessage()), Screen::ERROR);

            return;
        }

        while (($failure = $this->unlock($env)) !== null) {
            if (! $this->retry($env, $failure)) {
                $this->screen->status(OutputSafe::clean($failure['message']), Screen::ERROR);

                return;
            }
        }

        try {
            $value = $this->revealer->reveal($column, $name);
        } catch (VaultException $e) {
            $this->screen->status(OutputSafe::clean($e->getMessage()), Screen::ERROR);

            return;
        }

        $this->display($column, $name, $value);
    }

    /** Forgets every private key and stops the TTL check; the command calls it on every way out of the editor. */
    public function shutdown(): void
    {
        if ($this->detach !== null) {
            ($this->detach)();
            $this->detach = null;
        }

        $this->keys->forget();
    }

    /**
     * Runs the key command (or the envelope) on the normal screen when the key of $env is not memoised and may prompt.
     *
     * @return ?array{message: string, detail: list<string>} null: the key is there now (or comes from a source that does not prompt)
     */
    private function unlock(string $env): ?array
    {
        if ($this->keys->isResolved($env) || ! $this->keys->mayPrompt($env)) {
            return null;
        }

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
            $this->screen->show($label, $lines, 'Enter/Esc: hide', $styles);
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
        if (! $this->ttl->expired($this->ttlSeconds)) {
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
