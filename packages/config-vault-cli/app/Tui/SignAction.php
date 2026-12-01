<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use App\Editor\SigningKeyTarget;
use App\Editor\SigningSession;
use App\Keys\SigningKeyResolver;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * Signs the environments in the full-screen editor (the V key, the footer button, and the offer after a save). It is a thin layer
 * over App\Editor\SigningSession, which holds the rules (the vault lock, `check` problems, the manifest hash the user saw):
 *
 *  - never while changes are pending: the signature would not cover what is saved ("save or discard first");
 *  - by default the environments this session's save made unsigned; the ones that were not validly signed before the editor opened
 *    are listed with a warning and signed only after an explicit confirmation;
 *  - the manifest hashes are read BEFORE the key is unlocked (KeyAccess: the PIN panel, or the terminal handed over), so a change in
 *    between is caught as "the vault changed";
 *  - the key is forgotten right after (SigningSession::sign() does it), it has no TTL.
 *
 * It also keeps the cached state the footer and the Sign button read (the states are computed from the files, so not on every draw);
 * refresh() recomputes it after a save, a conflict or a signature.
 *
 * @internal
 */
final class SignAction
{
    /** @var array{session: list<string>, preexisting: list<string>} */
    private array $attention = ['session' => [], 'preexisting' => []];

    /** Whether the vault uses signing (SigningSession::inUse()); without it there is no footer, no offer and no quit prompt, only the V key. */
    private bool $inUse = false;

    public function __construct(
        private readonly SigningSession $session,
        private readonly KeyAccess $access,
        private readonly SigningKeyResolver $keys,
    ) {
        $this->refresh();
    }

    public function session(): SigningSession
    {
        return $this->session;
    }

    /** Recomputes the cached state from the files. */
    public function refresh(): void
    {
        $this->inUse = $this->session->inUse();
        $this->attention = $this->session->attention();
    }

    /** @return list<string> the environments this session's save made unsigned (cached, see refresh()) */
    public function sessionUnsigned(): array
    {
        return $this->inUse ? $this->attention['session'] : [];
    }

    /** @return list<string> every environment that is not validly signed, this session's first (cached) */
    public function unsigned(): array
    {
        return $this->inUse ? [...$this->attention['session'], ...$this->attention['preexisting']] : [];
    }

    /** The footer text ("unsigned: dev, prod", plus "(unverified)" without a local trust anchor), null when nothing needs signing. */
    public function footer(): ?string
    {
        $unsigned = $this->unsigned();

        if ($unsigned === []) {
            return null;
        }

        return 'unsigned: '.implode(', ', $unsigned).($this->session->verified() ? '' : ' (unverified)');
    }

    /** Whether the offer after a save makes sense: this session made something unsigned, and a key source exists. */
    public function canOffer(): bool
    {
        return $this->inUse && $this->attention['session'] !== [] && $this->session->canSign();
    }

    /** The question of the offer after a save, e.g. "dev, prod are now unsigned. Sign now?". */
    public function offerQuestion(): string
    {
        $envs = $this->attention['session'];

        return implode(', ', $envs).(count($envs) === 1 ? ' is' : ' are').' now unsigned. Sign now?';
    }

    /**
     * Runs the whole flow; every outcome ends up in the status line (or a closable view for several problems).
     *
     * @param  bool  $pending  there are queued changes
     *
     * @throws InputClosed
     */
    public function run(Screen $screen, bool $pending): void
    {
        $this->refresh();

        if ($pending) {
            $screen->status('Save or discard your pending changes first.', Screen::WARNING);

            return;
        }

        if (($reason = $this->session->cannotSignReason()) !== null) {
            $screen->status(OutputSafe::clean($reason), Screen::ERROR);

            return;
        }

        $envs = $this->attention['session'];
        $preexisting = $this->attention['preexisting'];

        if ($envs === [] && $preexisting === []) {
            $screen->status('Everything is signed.'.($this->session->verified() ? '' : ' (unverified: set VAULT_SIGNING_PUBLIC_KEYS to check the signatures)'));

            return;
        }

        try {
            if ($preexisting !== [] && $this->confirmPreexisting($screen, $preexisting)) {
                $envs = [...$envs, ...$preexisting];
            }
        } catch (TuiCancelled) {
        }

        if ($envs === []) {
            $screen->status('Nothing was signed.');

            return;
        }

        // the hashes the user saw, read before the key is unlocked: a change during the PIN prompt is caught by sign()
        $expected = [];

        foreach ($this->session->states() as $env => $state) {
            if (in_array($env, $envs, true) && $state['sha256'] !== null) {
                $expected[$env] = $state['sha256'];
            }
        }

        try {
            if (! $this->access->acquire(new SigningKeyTarget($this->keys))) {
                return;
            }

            $this->sign($screen, $envs, $expected);
        } finally {
            $this->keys->forget();
            $this->refresh();
        }
    }

    /**
     * @param  list<string>  $envs
     * @param  array<string, string>  $expected
     */
    private function sign(Screen $screen, array $envs, array $expected): void
    {
        try {
            $result = $this->session->sign($envs, $expected);
        } catch (VaultException $e) {
            $message = $e->getMessage();

            if (str_contains($message, 'changed since it was reviewed')) {
                $screen->status('The vault changed; review and sign again.', Screen::ERROR);
            } elseif (str_contains($message, 'refusing to sign while check reports problems')) {
                $lines = array_map(static fn (string $line): string => OutputSafe::clean($line), explode("\n", $message));
                $screen->show('Not signed', $lines, null, array_fill(0, count($lines), Style::RED));
                $screen->status('Nothing was signed: `check` reports problems.', Screen::ERROR);
            } else {
                $screen->status(OutputSafe::clean($message), Screen::ERROR);
            }

            return;
        }

        $names = array_map(static fn (array $signed): string => $signed['env'], $result['signed']);
        $screen->status(sprintf(
            'Signed %s as %s — %s',
            implode(', ', $names),
            substr((string) $result['kid'], 0, 8),
            $this->session->commitHint($names),
        ));
    }

    /**
     * Lists the environments that were already unsigned when the editor opened and asks whether to sign them too.
     *
     * @param  list<string>  $envs
     *
     * @throws TuiCancelled
     */
    private function confirmPreexisting(Screen $screen, array $envs): bool
    {
        $list = implode(', ', $envs);
        $lines = [
            $list.(count($envs) === 1 ? ' was' : ' were').' not validly signed before you opened the editor;',
            'review `git diff vault/` first.',
            '',
            'Signing vouches for what is in the files now, not only for your changes.',
        ];

        if (! $screen->show('Not signed before this session', $lines, 'Enter: go on  Esc: back', array_fill(0, 2, Style::YELLOW), ['Go on' => Key::ENTER, 'Back' => Key::ESC])) {
            return false;
        }

        return $screen->confirm(sprintf('Sign %s as well?', $list));
    }
}
