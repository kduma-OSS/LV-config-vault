<?php

declare(strict_types=1);

namespace App\Tui;

use App\Commands\TuiCancelled;
use App\Editor\SignConflict;
use App\Editor\SigningKeyTarget;
use App\Editor\SigningSession;
use App\Keys\SigningKeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * Signs the environments in the full-screen editor (the V key, the footer button, and the offer after a save). It is a thin layer
 * over App\Editor\SigningSession, which holds the rules (the vault lock, `check` problems, the manifest hash the user saw):
 *
 *  - never while changes are pending: the signature would not cover what is saved ("save or discard first");
 *  - by default the environments this editor's own save made unsigned; the ones that are not validly signed for another reason
 *    (never signed, changed by a pull) are listed with a warning and signed only after an explicit confirmation, and without a local
 *    trust anchor (unverified) every sign asks that confirmation;
 *  - the manifest hashes that are signed are the ones cached when the matrix was (re)loaded, which is what the user looked at: the
 *    editor starts, a save, a conflict and a signature all reload. If the vault changed on disk since, SignConflict makes the editor
 *    reload and say so; nothing is signed on the strength of a PIN alone;
 *  - the key is forgotten right after (here and in SigningSession::sign()), it has no TTL.
 *
 * It also keeps the cached state the footer and the Sign button read (the states are computed from the files, so not on every draw);
 * refresh() recomputes it and the hashes, so call it only where the matrix is reloaded too.
 *
 * @internal
 */
final class SignAction
{
    /** @var array{session: list<string>, preexisting: list<string>, untrusted: list<string>} */
    private array $attention = ['session' => [], 'preexisting' => [], 'untrusted' => []];

    /** @var array<string, string> environment => manifest hash as of the last refresh() (what the grid showed) */
    private array $hashes = [];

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

    /** Recomputes what the footer and the offer read (not the hashes that are signed). */
    public function refreshState(): void
    {
        $this->inUse = $this->session->inUse();
        $this->attention = $this->session->attention();
    }

    /** The manifest hashes of a frozen vault: the editor builds the matrix from the same snapshot, so both describe the same bytes. @return array<string, string> */
    public function hashesOf(Vault $frozen): array
    {
        return $this->session->manifestHashes($frozen);
    }

    /**
     * Recomputes the cached state, and takes the manifest hashes the grid showed. Call it exactly when the editor's matrix is (re)loaded.
     *
     * @param  ?array<string, string>  $hashes  the hashes of the snapshot the matrix was built from (see TuiEditor::load()); null: read now
     */
    public function refresh(?array $hashes = null): void
    {
        $this->hashes = $hashes ?? $this->session->manifestHashes();
        $this->refreshState();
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
        $untrusted = $this->inUse ? $this->attention['untrusted'] : [];

        if ($unsigned === [] && $untrusted === []) {
            return null;
        }

        return implode(' · ', array_filter([
            $unsigned === [] ? null : 'unsigned: '.implode(', ', $unsigned).($this->session->verified() ? '' : ' (unverified)'),
            $untrusted === [] ? null : 'untrusted key: '.implode(', ', $untrusted),
        ]));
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
     * @return bool true when the vault changed on disk since the matrix was loaded: the caller reloads the matrix and calls refresh()
     *
     * @throws InputClosed
     */
    public function run(Screen $screen, bool $pending): bool
    {
        if ($pending) {
            $screen->status('Save or discard your pending changes first.', Screen::WARNING);

            return false;
        }

        if (($reason = $this->session->cannotSignReason()) !== null) {
            $screen->status(OutputSafe::clean($reason), Screen::ERROR);

            return false;
        }

        // the state may have moved since the grid was loaded (a pull, another process): read it again, but sign only what the grid showed
        $this->refreshState();
        $candidates = [...$this->attention['session'], ...$this->attention['preexisting'], ...$this->attention['untrusted']];
        $current = $this->session->manifestHashes();

        foreach ($candidates as $env) {
            if (($this->hashes[$env] ?? null) !== ($current[$env] ?? null)) {
                // changed since the grid showed it, or not shown at all (a new environment): never reviewed, so a reload comes first
                $screen->status('The vault changed on disk since you last looked; review and press V again.', Screen::ERROR);

                return true;
            }
        }

        if ($candidates === []) {
            $screen->status($this->session->verified() ? 'Everything is signed.' : 'All environments are in step with their signatures (unverified: set VAULT_SIGNING_PUBLIC_KEYS to check them).');

            return false;
        }

        $untrusted = $this->attention['untrusted'];
        $required = $this->session->reviewRequired($candidates);
        $confirmed = false;

        if ($required !== []) {
            try {
                $confirmed = $this->confirmReview($screen, $required);
            } catch (TuiCancelled) {
            }

            if (! $confirmed) {
                $candidates = array_values(array_diff($candidates, $required)); // what needs a review and did not get one is not signed
            }
        }

        $envs = $candidates;

        if ($envs === []) {
            $screen->status($this->untrustedNote(array_intersect($required, $untrusted)) ?? 'Nothing was signed.', Screen::WARNING);

            return false;
        }

        // the hashes the user saw: cached when the matrix was loaded, not read now (an external change since is a conflict, not a PIN away from being signed)
        $expected = array_intersect_key($this->hashes, array_flip($envs));

        try {
            if (! $this->access->acquire(new SigningKeyTarget($this->keys))) {
                $screen->status('Nothing was signed: the signing key was not unlocked.', Screen::WARNING); // the reason was shown by the unlock itself

                return false;
            }

            return $this->sign($screen, $envs, $expected, $confirmed);
        } finally {
            $this->keys->forget();
            $this->refreshState(); // the hashes stay: the matrix was not reloaded, so they are still what the user looked at
        }
    }

    /**
     * @param  list<string>  $envs
     * @param  array<string, string>  $expected
     */
    private function sign(Screen $screen, array $envs, array $expected, bool $confirmed): bool
    {
        try {
            $result = $this->session->sign($envs, $expected, confirmReview: $confirmed);
        } catch (SignConflict $e) {
            if ($e->signed !== []) {
                // the change was found half way: these are signed, and the user has to know to commit them (too long for the status line)
                $screen->show('Partly signed', [
                    'The vault changed on disk while signing; already signed: '.OutputSafe::clean(implode(', ', $e->signed)).'.',
                    $this->session->commitHint($e->signed).'.',
                    '',
                    'Review the changes and press V again for the rest.',
                ], null, [Style::YELLOW], ['Close' => Key::ENTER]);
            }

            $screen->status('The vault changed on disk since you last looked; review and press V again.'.($e->signed === [] ? '' : sprintf(' Already signed: %s — %s', implode(', ', $e->signed), $this->session->commitHint($e->signed))), Screen::ERROR);

            return true;
        } catch (VaultException $e) {
            $message = $e->getMessage();

            if (str_contains($message, 'refusing to sign while check reports problems')) {
                $lines = array_map(static fn (string $line): string => OutputSafe::clean($line), explode("\n", $message));
                $screen->show('Not signed', $lines, null, array_fill(0, count($lines), Style::RED));
                $screen->status('Nothing was signed: `check` reports problems.', Screen::ERROR);
            } else {
                $screen->status(OutputSafe::clean($message), Screen::ERROR);
            }

            return false;
        }

        $names = array_map(static fn (array $signed): string => (string) $signed['env'], $result['signed']);
        if ($result['warning'] !== null) {
            // too long for the status line, and not to be missed
            $screen->show('Signed with an untrusted key', [OutputSafe::clean($result['warning']), '', 'The signatures were written; commit them only after adding the key to VAULT_SIGNING_PUBLIC_KEYS.'], null, [Style::YELLOW], ['Close' => Key::ENTER]);
        }

        $screen->status(sprintf('Signed %s as %s — %s', implode(', ', $names), substr((string) $result['kid'], 0, 8), $this->session->commitHint($names)), $result['warning'] !== null ? Screen::WARNING : Screen::INFO);

        return false;
    }

    /**
     * "dev is signed by a key outside VAULT_SIGNING_PUBLIC_KEYS (ab12cd34); add the key to the anchor or sign again after review.", null when none of $envs is that.
     *
     * @param  array<int|string, string>  $envs
     */
    private function untrustedNote(array $envs): ?string
    {
        $keys = array_intersect_key($this->session->untrustedKeys(), array_flip($envs));

        if ($keys === []) {
            return null;
        }

        $parts = [];
        foreach ($keys as $env => $kid) {
            $parts[] = sprintf('%s is signed by a key outside VAULT_SIGNING_PUBLIC_KEYS (%s)', $env, substr($kid, 0, 8));
        }

        return OutputSafe::clean(implode('; ', $parts)).'; add the key to the anchor or sign again after review.';
    }

    /**
     * Asks for the review that {@see SigningSession::reviewRequired()} names: the environments that this editor's save did not make
     * unsigned (changed some other way) and, without a local trust anchor, every environment.
     *
     * @param  list<string>  $envs
     *
     * @throws TuiCancelled
     */
    private function confirmReview(Screen $screen, array $envs): bool
    {
        $list = implode(', ', $envs);
        $lines = $this->session->verified()
            ? [
                $list.(count($envs) === 1 ? ' was' : ' were').' not validly signed and not changed by a save of this editor (never signed, or changed on disk);',
                'review `git diff vault/` first.',
                '',
                'Signing vouches for what is in the files now, not only for your changes.',
            ]
            : [
                'Unverified: VAULT_SIGNING_PUBLIC_KEYS is not set here, so nothing proves what changed in '.$list.';',
                'review `git diff vault/` first.',
                '',
                'Signing vouches for what is in the files now, not only for your changes.',
            ];

        if (! $screen->show($this->session->verified() ? 'Not signed by this session' : 'Unverified: review first', $lines, 'Enter: go on  Esc: back', array_fill(0, 2, Style::YELLOW), ['Go on' => Key::ENTER, 'Back' => Key::ESC])) {
            return false;
        }

        return $screen->confirm(sprintf('I reviewed it: sign %s?', $list));
    }
}
