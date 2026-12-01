<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\AccessManager;
use App\Keys\KeyManager;
use App\Keys\KeyTarget;
use App\Keys\SigningKeyResolver;
use KDuma\ConfigVault\Recipients;
use KDuma\LaravelConfigVault\Commands\OutputSafe;
use KDuma\LaravelConfigVault\Commands\VaultCommand;

/** Base of the CLI-only commands that write keys: they own the key manager and the recipients confirmation. */
abstract class AuthoringCommand extends VaultCommand
{
    protected function keyManager(): KeyManager
    {
        return new KeyManager($this->vault(), $this->resolver(), $this->editor());
    }

    protected function access(): AccessManager
    {
        return new AccessManager($this->vault(), $this->keyManager(), $this->resolver(), $this->laravel->make(SigningKeyResolver::class));
    }

    /**
     * Prints the COMPLETE list of recipients a re-wrap would produce and asks before it happens: the recipients manifest is
     * an unauthenticated repository file, this list is the safeguard. Entries that differ from the manifest committed in git
     * HEAD are marked (new, changed under an existing name, removed). Returns false (nothing may be written) when declined,
     * or when it cannot ask (--no-interaction) and $force is not given.
     *
     * A $problem ({@see AccessManager::problem()}: the manifest was edited without a re-wrap, or the envelope changed) is
     * never skipped: --force and --no-interaction do not apply, and unless $problemOverridable (only a `sync`, the repair
     * path) the re-wrap is refused outright. Otherwise the question names the problem and defaults to no.
     */
    protected function confirmRecipients(KeyTarget $target, Recipients $recipients, bool $force = false, bool $fromManifest = false, bool $canForce = true, ?string $problem = null, bool $problemOverridable = false): bool
    {
        $changes = $this->access()->changesFromCommitted($target, $recipients);

        $this->newLine();
        $this->line(sprintf('Recipients that will be able to read %s (%d):', $target->privateKeyName(), $recipients->count()));
        $width = max(array_map(strlen(...), array_map(strval(...), array_keys($recipients->all()))));

        foreach ($recipients->all() as $name => $recipient) {
            $change = $changes[$name] ?? null;
            $mark = match ($change['status'] ?? null) {
                'new' => '  <- NEW since the committed manifest',
                'changed' => '  <- CHANGED since the committed manifest (was '.$change['was'].')',
                default => '',
            };
            $this->line('  '.OutputSafe::message(str_pad((string) $name, $width).'  '.$recipient.$mark));
        }

        foreach ($changes as $name => $change) {
            if ($change['status'] === 'removed') {
                $this->line('  '.OutputSafe::message(sprintf('%s  %s  <- REMOVED since the committed manifest', str_pad((string) $name, $width), $change['was'])));
            }
        }

        if ($target->isSigning()) {
            $this->line('vault/signing.key.recipients.json is not covered by any signature: this list is its only safeguard.');
        }

        if ($fromManifest) {
            $this->line(sprintf('The list comes from vault/%s as it is in the working tree; review its git diff like a permission change.', $target->recipientsFile()));
        }

        $this->newLine();

        if ($problem !== null) {
            $this->components->error(OutputSafe::message($problem));

            if (! $problemOverridable) {
                $this->components->error(sprintf('Refusing to re-wrap while vault/%s and %s disagree: the list above may contain someone you did not add. Review vault/%s (git diff, git log -p) first; only an interactive `sync` can re-wrap %s in this state. Nothing was written.', $target->recipientsFile(), $target->envelopeFile(), $target->recipientsFile(), $target->isSigning() ? 'the signing key' : 'an environment'));

                return false;
            }

            if ($force || ! $this->input->isInteractive()) {
                $this->components->error('--force and --no-interaction do not apply while the problem above exists: run `sync` interactively after reviewing the list. Nothing was written.');

                return false;
            }

            if (! $this->confirm(sprintf('The problem above exists. I reviewed vault/%s and want to re-wrap %s for exactly these %d recipient(s) anyway?', $target->recipientsFile(), $target->privateKeyName(), $recipients->count()), false)) {
                $this->components->warn('Aborted, nothing was written.');

                return false;
            }

            return true;
        }

        if ($force) {
            return true;
        }

        if (! $this->input->isInteractive()) {
            $this->components->error($canForce
                ? 'Cannot ask for confirmation (--no-interaction). Review the list above and pass --force to re-wrap; nothing was written.'
                : 'Cannot ask for confirmation (--no-interaction) and this command has no way to skip it: run it interactively; nothing was written.');

            return false;
        }

        if (! $this->confirm(sprintf('Re-wrap %s for exactly these %d recipient(s)?', $target->privateKeyName(), $recipients->count()))) {
            $this->components->warn('Aborted, nothing was written.');

            return false;
        }

        return true;
    }

    /** The problem of an existing manifest of the environment (null: none, or no manifest). */
    protected function manifestProblem(KeyTarget $target): ?string
    {
        return $this->access()->problem($target);
    }

    /** `keys` and `access` take an environment or the pseudo-target signing.key (checked before the environment name rules). */
    protected function keyTargetArgument(): KeyTarget
    {
        if ((string) $this->argument('env') === KeyTarget::SIGNING) {
            return KeyTarget::signing($this->vault());
        }

        return KeyTarget::env($this->vault(), $this->envArgument(mustExist: false));
    }

    protected function signingResolver(): SigningKeyResolver
    {
        return $this->laravel->make(SigningKeyResolver::class);
    }

    /** One line before the key of the target may prompt for a PIN or a touch (the decryption key of an environment, or the signing key). */
    protected function noteTargetResolution(KeyTarget $target): void
    {
        if ($target->isSigning()) {
            $this->noteSigningKeyResolution();
        } else {
            $this->noteKeyResolution($target->label);
        }
    }

    protected function noteSigningKeyResolution(bool $toStderr = false): void
    {
        $resolver = $this->signingResolver();

        if (! $resolver->isResolved() && $resolver->mayPrompt()) {
            $line = OutputSafe::message('Resolving the signing key… the terminal or YubiKey may ask for a PIN or touch.');
            $toStderr ? $this->output->getErrorStyle()->writeln($line) : $this->line($line);
        }
    }
}
