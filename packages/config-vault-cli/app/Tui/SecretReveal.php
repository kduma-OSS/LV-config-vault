<?php

declare(strict_types=1);

namespace App\Tui;

use App\Editor\CellRevealer;
use App\Editor\EnvKeyTarget;
use App\Editor\KeyTtl;
use App\Editor\PromptBroker;
use App\Editor\UnlockTarget;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * Reveals one secret in the full-screen editor: TuiEditor's reveal closure is reveal(...). The request is checked first
 * (CellRevealer::locate(), no key touched). When the private key is not in memory and its source may prompt (a PIN or a touch),
 * App\Tui\KeyAccess gets it (in the editor through the age envelope, or on the normal screen; Retry or Back after a failure, never
 * an automatic retry); a success shows the value in a closable view. Closing it repaints everything from scratch, so neither the
 * screen nor the previous-frame buffer of the Tty keeps the plaintext.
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
    /** The value view is open (the TTL closes it). */
    private bool $showing = false;

    /** The TTL dropped the key while the value view was open. */
    private bool $expired = false;

    private ?\Closure $detach;

    private readonly KeyAccess $access;

    /**
     * @param  CellRevealer  $revealer  over $keys, built with onReveal: $ttl->touch(...)
     * @param  int  $ttlSeconds  the key is forgotten this long after its last use
     * @param  \Closure(string): string  $hint  the line shown on the normal screen before a key command or the envelope runs there (gets the environment)
     * @param  ?\Closure(): ?PromptBroker  $brokers  see KeyAccess (ignored when $access is given)
     * @param  ?KeyAccess  $access  shared with another action that unlocks keys (one job slot for all); made here when omitted
     */
    public function __construct(
        private readonly Screen $screen,
        private readonly CellRevealer $revealer,
        private readonly KeyResolver $keys,
        private readonly KeyTtl $ttl,
        private readonly int $ttlSeconds,
        \Closure $hint,
        ?\Closure $brokers = null,
        ?KeyAccess $access = null,
    ) {
        $this->access = $access ?? new KeyAccess($screen, static fn (UnlockTarget $target): string => $hint($target->label()), $ttl->touch(...), $brokers);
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

        if (! $this->access->acquire(new EnvKeyTarget($this->keys, $env))) {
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

        $this->access->shutdown();
        $this->keys->forget();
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
        if ($this->access->running() || ! $this->ttl->expired($this->ttlSeconds)) {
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
