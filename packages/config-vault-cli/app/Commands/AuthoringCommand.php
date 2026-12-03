<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\AccessManager;
use App\Keys\KeyManager;
use App\Keys\KeyTarget;
use App\Keys\RecipientsSignature;
use App\Keys\SigningKeyResolver;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\VaultException;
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
    protected function confirmRecipients(KeyTarget $target, Recipients $recipients, bool $force = false, bool $fromManifest = false, bool $canForce = true, ?string $problem = null, bool $problemOverridable = false, bool $replacingKey = false): bool
    {
        // The recipient list of the signing key is unauthenticated unless its signature verifies: --force never skips this question for it.
        $authenticity = null;

        if ($target->isSigning()) {
            if ($force) {
                $this->components->warn('--force is ignored for signing.key: the full recipient list is always shown and confirmed.');
            }

            $force = false;
            $canForce = false;
            $authenticity = $fromManifest ? $this->signingAuthenticity($target, $replacingKey) : null;
        }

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
            $this->line('vault/signing.key.recipients.json is not covered by any signature of the vault: this list, and vault/'.RecipientsSignature::FILE.' (made with the signing key), are its only safeguards.');
        }

        if ($authenticity !== null) {
            $this->components->error(OutputSafe::message('WARNING: '.$authenticity));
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
                : 'Cannot ask for confirmation (--no-interaction) and this command has no way to skip it'.($target->isSigning() ? ' (--force does not apply to signing.key)' : '').': run it interactively; nothing was written.');

            return false;
        }

        $question = $authenticity !== null
            ? sprintf('The recipient list is NOT authenticated. I reviewed every recipient above and want to re-wrap %s for exactly these %d recipient(s)?', $target->privateKeyName(), $recipients->count())
            : sprintf('Re-wrap %s for exactly these %d recipient(s)?', $target->privateKeyName(), $recipients->count());

        if (! $this->confirm($question, $authenticity === null)) {
            $this->components->warn('Aborted, nothing was written.');

            return false;
        }

        return true;
    }

    /** What is wrong with the authenticity of the signing key's recipient list (null: nothing); resolving the stored key may ask for a PIN or touch. */
    protected function signingAuthenticity(KeyTarget $target, bool $replacingKey = false): ?string
    {
        if (! is_file($target->recipientsPath()) || ! $target->exists()) {
            return null;
        }

        $this->noteStoredSigningKeyResolution();

        try {
            return $this->access()->recipientsWarning($target, $this->localAnchor());
        } catch (VaultException $e) {
            // Replacing a lost key must stay possible: it is exactly when the stored key cannot be read. Re-wraps still need it.
            if (! $replacingKey) {
                throw $e;
            }

            return 'the recipient list is NOT authenticated (the current signing key cannot be read here: '.strtok($e->getMessage(), "\n").'); review every recipient.';
        }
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

    /** The local trust anchor, or null when VAULT_SIGNING_PUBLIC_KEYS is not set (or unusable: then the prior status is unverified, too). */
    protected function localAnchor(): ?TrustedKeys
    {
        try {
            $trusted = $this->policy()->trusted();
        } catch (VaultException $e) {
            $this->components->warn(OutputSafe::message($e->getMessage().' The prior status is shown unverified.'));

            return null;
        }

        return $trusted->isEmpty() ? null : $trusted;
    }

    protected function signingResolver(): SigningKeyResolver
    {
        return $this->laravel->make(SigningKeyResolver::class);
    }

    /** One line before the key of the target may prompt for a PIN or a touch (the decryption key of an environment, or the signing key). */
    protected function noteTargetResolution(KeyTarget $target): void
    {
        if ($target->isSigning()) {
            $this->noteStoredSigningKeyResolution();
        } else {
            $this->noteKeyResolution($target->label);
        }
    }

    /** Before a signing key is re-wrapped: which key it is (its id; the key itself is never shown). */
    protected function announceSigningKey(KeyTarget $target): void
    {
        if ($target->isSigning()) {
            $this->line(sprintf('Re-wrapping the signing key with key id %s (read from vault/%s, never from VAULT_SIGNING_KEY).', $this->access()->signingKey()->keyId(), is_file($target->envelopePath()) ? $target->envelopeFile() : KeyTarget::SIGNING));
        }
    }

    /** The re-wrap commands read only the stored key (vault/signing.key.age), whatever VAULT_SIGNING_KEY says. */
    protected function noteStoredSigningKeyResolution(): void
    {
        if ($this->signingResolver()->needsStoredUnlock()) {
            $this->line(OutputSafe::message('Resolving the signing key from vault/signing.key.age… the terminal or YubiKey may ask for a PIN or touch.'));
        }
    }

    /**
     * The environment still names a signing key: it takes precedence over the stored one, so `sign` would not use the key on disk.
     *
     * @param  string|null  $storedKeyId  key id of the stored key when it is known
     */
    protected function warnSigningSourceOverrides(?string $storedKeyId, bool $afterGeneration): void
    {
        $resolver = $this->signingResolver();
        $variable = $resolver->overrideVariable();

        if ($variable === null) {
            return;
        }

        $envId = $resolver->overrideKeyId();

        if (! $afterGeneration && ($envId === null || $storedKeyId === null || $envId === $storedKeyId)) {
            return;
        }

        $this->components->warn(sprintf(
            'VAULT_SIGNING_KEY(_COMMAND) is set (%s) and takes precedence: `sign` would use that key%s, not %s%s; unset it or point it at %s before signing.',
            $variable,
            $envId !== null ? ' (kid '.$envId.')' : '',
            $afterGeneration ? 'the new one' : 'the stored one',
            $storedKeyId !== null ? ' (kid '.$storedKeyId.')' : '',
            $afterGeneration ? 'the new key' : 'the stored key',
        ));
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
