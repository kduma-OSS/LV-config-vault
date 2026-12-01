<?php

declare(strict_types=1);

namespace App\Commands;

use App\Editor\CellRevealer;
use App\Editor\ChangeSet;
use App\Editor\KeyTtl;
use App\Editor\SavePlan;
use App\Tui\PosixTty;
use App\Tui\Screen;
use App\Tui\SecretReveal;
use App\Tui\Tty;
use App\Tui\TuiEditor;
use KDuma\ConfigVault\Vault;
use KDuma\LaravelConfigVault\Commands\OutputSafe;
use KDuma\LaravelConfigVault\Commands\VaultCommand;

/**
 * The full-screen terminal editor (App\Tui\TuiEditor) on the same model as the web editor: the matrix of names x layers, a queue
 * of changes, review with diffs, save. This command only wires it up: it checks the preconditions, builds the terminal, the
 * editor and (with --reveal) the secret reveal, restores the terminal on every way out and prints the end messages after that.
 * Secrets typed in live only in the in-memory queue until they are saved or discarded; plaintext secrets are never shown,
 * except one revealed value at a time with --reveal. A private key is looked up only when a value is revealed.
 */
class TuiCommand extends VaultCommand
{
    /** The line on the normal screen before a key command (or the age envelope, when it cannot ask in the editor) may prompt; the same sentence as VaultCommand::noteKeyResolution() prints (that one prints instead of returning it). */
    private const string KEY_HINT = 'Resolving the private key for %s… the terminal or YubiKey may ask for a PIN or touch.';

    /** Shown once at start while the mouse is on: mouse reporting takes over the terminal's own selection. */
    private const string MOUSE_HINT = 'Mouse on: hold Shift (Option on macOS) to select text, M turns it off.';

    #[\Override]
    protected $signature = 'tui {--reveal : Allow revealing single secrets (needs the private key)} {--key-ttl=5 : Minutes a private key stays in memory after its last use (with --reveal)} {--no-mouse : Start without mouse support (the terminal\'s own text selection then works without Shift)}';

    #[\Override]
    protected $description = 'Edit the config vault in a terminal UI';

    /** Whether there is a terminal to draw on; tests override it. */
    protected function interactive(): bool
    {
        return $this->input->isInteractive() && stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    /** Whether this is Windows, where the terminal UI does not run; tests override it. */
    protected function windows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /** Whether this system can drive the terminal (POSIX with a working stty); tests override it. */
    protected function terminalSupported(): bool
    {
        return PosixTty::supported();
    }

    /** The terminal the editor runs on; tests return a scripted one. */
    protected function tty(): Tty
    {
        return new PosixTty;
    }

    #[\Override]
    protected function perform(): int
    {
        if ($this->windows()) {
            $this->components->error('The terminal UI is not supported on Windows; use `config-vault edit`.');

            return self::FAILURE;
        }

        if (! $this->interactive()) {
            $this->components->error('The terminal UI needs an interactive terminal (TTY).');

            return self::FAILURE;
        }

        $vault = $this->vault();

        if (! $vault->exists()) {
            $this->components->error(sprintf('No vault in %s; create keys first.', OutputSafe::message($vault->directory())));

            return self::FAILURE;
        }

        $minutes = filter_var($this->option('key-ttl'), FILTER_VALIDATE_INT);

        if ($minutes === false || $minutes < 1 || $minutes > 1440) {
            $this->components->error('--key-ttl must be a whole number of minutes between 1 and 1440.');

            return self::FAILURE;
        }

        if (! $this->terminalSupported()) {
            $this->components->error('The terminal UI needs a POSIX terminal with stty. Use `config-vault edit` (the editor in the browser) instead.');

            return self::FAILURE;
        }

        $tty = $this->tty();
        $screen = new Screen($tty);
        $reveal = $this->option('reveal') ? $this->secretReveal($screen, $vault, $minutes * 60) : null;

        $editor = new TuiEditor($screen, $vault, $this->persist(...), $reveal === null ? null : $reveal->reveal(...));

        if (! $this->option('no-mouse')) {
            $screen->setMouse(true);
            $screen->status(self::MOUSE_HINT);
        }

        $tty->start();

        try {
            $exit = $editor->run();
        } finally {
            // before anything is printed, also the error text of handle(): the terminal is back to normal and the key is gone
            $tty->stop();
            $reveal?->shutdown();
        }

        foreach ($editor->messages() as $message) {
            $text = OutputSafe::message($message['text']);

            match ($message['level']) {
                Screen::ERROR => $this->components->error($text),
                Screen::WARNING => $this->components->warn($text),
                default => $this->components->info($text),
            };
        }

        return $exit;
    }

    /**
     * Builds the key-using actions of the session; only --reveal creates any today. An action that needs a key shares one KeyAccess
     * (one unlock job at a time for every key) and gets its own shutdown() in the finally of perform().
     */
    private function secretReveal(Screen $screen, Vault $vault, int $ttlSeconds): SecretReveal
    {
        $keys = $this->resolver();
        $ttl = new KeyTtl;

        return new SecretReveal($screen, new CellRevealer($vault, $keys, $ttl->touch(...)), $keys, $ttl, $ttlSeconds, static fn (string $env): string => sprintf(self::KEY_HINT, $env));
    }

    /**
     * Writes the plan; tests override it to act between the review and the write.
     *
     * @param  array<string, ?string>  $etags
     * @return list<string> the files written
     */
    protected function persist(SavePlan $plan, array $etags, ChangeSet $set): array
    {
        return $plan->save($etags, $set)->saved;
    }
}
