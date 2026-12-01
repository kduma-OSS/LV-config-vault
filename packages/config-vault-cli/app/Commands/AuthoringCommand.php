<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\AccessManager;
use App\Keys\KeyManager;
use App\Keys\KeyTarget;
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
        return new AccessManager($this->vault(), $this->keyManager(), $this->resolver());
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
        $env = $target->label;
        $changes = $this->access()->changesFromCommitted($target, $recipients);

        $this->newLine();
        $this->line(sprintf('Recipients that will be able to read the private key of "%s" (%d):', $env, $recipients->count()));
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

        if ($fromManifest) {
            $this->line(sprintf('The list comes from vault/%s.recipients.json as it is in the working tree; review its git diff like a permission change.', $env));
        }

        $this->newLine();

        if ($problem !== null) {
            $this->components->error(OutputSafe::message($problem));

            if (! $problemOverridable) {
                $this->components->error(sprintf('Refusing to re-wrap while vault/%s.recipients.json and %s.decrypt.key.age disagree: the list above may contain someone you did not add. Review vault/%s.recipients.json (git diff, git log -p) first; only an interactive `sync` can re-wrap an environment in this state. Nothing was written.', $env, $env, $env));

                return false;
            }

            if ($force || ! $this->input->isInteractive()) {
                $this->components->error('--force and --no-interaction do not apply while the problem above exists: run `sync` interactively after reviewing the list. Nothing was written.');

                return false;
            }

            if (! $this->confirm(sprintf('The problem above exists. I reviewed vault/%s.recipients.json and want to re-wrap the private key of "%s" for exactly these %d recipient(s) anyway?', $env, $env, $recipients->count()), false)) {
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

        if (! $this->confirm(sprintf('Re-wrap the private key of "%s" for exactly these %d recipient(s)?', $env, $recipients->count()))) {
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
}
