<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\InitMode;
use App\Keys\KeyTarget;
use App\Keys\RecipientsEditor;
use App\Keys\RecipientsSignature;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

class AccessCommand extends AuthoringCommand
{
    use ReportsKeys;

    #[\Override]
    protected $signature = 'access {action : list, add, remove, init or sync} {env : Environment name, or signing.key for the signing key} {args?* : add: <name> <recipient>; remove: <name>; init: <name=recipient>...} {--force : Re-wrap an environment without asking for confirmation (ignored for signing.key: its recipient list is always shown and confirmed)}';

    #[\Override]
    protected $description = 'Manage the named age recipients that can read the private key of an environment (vault/{env}.recipients.json); signing.key stands for the signing key (vault/signing.key.recipients.json, authenticated by vault/signing.key.recipients.signature; --force does not skip its confirmation)';

    #[\Override]
    protected function perform(): int
    {
        $action = (string) $this->argument('action');
        $target = $this->keyTargetArgument();
        $args = array_map(strval(...), (array) $this->argument('args'));
        $before = $target->isSigning() ? [] : $this->signatureHints([$target->label]); // the manifest and the envelope are part of what an environment signature covers

        $result = match ($action) {
            'list' => $this->expect($args, 0, 'list <env>') ?? $this->list($target),
            'add' => $this->expect($args, 2, 'add <env> <name> <recipient>') ?? $this->add($target, $args[0], $args[1]),
            'remove' => $this->expect($args, 1, 'remove <env> <name>') ?? $this->remove($target, $args[0]),
            'init' => $this->init($target, $args),
            'sync' => $this->expect($args, 0, 'sync <env>') ?? $this->sync($target),
            default => $this->refuse(sprintf('Unknown action "%s"; use list, add, remove, init or sync.', $action)),
        };

        if ($result === self::SUCCESS && ! $target->isSigning() && $action !== 'list') {
            $this->noteStaleSignatures([$target->label], $before);
        }

        return $result;
    }

    /** @param  list<string>  $args */
    private function expect(array $args, int $count, string $usage): ?int
    {
        return count($args) === $count ? null : $this->refuse('Usage: config-vault access '.$usage);
    }

    private function refuse(string $message): int
    {
        $this->components->error($message);

        return self::FAILURE;
    }

    private function list(KeyTarget $target): int
    {
        $access = $this->access();
        $recipients = $access->current($target);
        $width = max(array_map(strlen(...), array_map(strval(...), array_keys($recipients->all()))));

        foreach ($recipients->all() as $name => $recipient) {
            $this->line(OutputSafe::message(str_pad((string) $name, $width).'  '.$recipient));
        }

        if (($problem = $access->problem($target)) !== null) {
            $this->components->warn(OutputSafe::message($problem));
        }

        if ($target->isSigning() && ($anchor = $this->localAnchor()) !== null && ($problem = RecipientsSignature::anchorProblem($target, $anchor)) !== null) {
            $this->components->warn(OutputSafe::message($problem));
        }

        return self::SUCCESS;
    }

    private function add(KeyTarget $target, string $name, string $recipient): int
    {
        $current = $this->access()->current($target);

        return $this->rewrap($target, RecipientsEditor::with($current, $name, $recipient), sprintf('Added "%s".', $name), $current->fileSha256(), fromManifest: true, problem: $this->manifestProblem($target));
    }

    private function remove(KeyTarget $target, string $name): int
    {
        $current = $this->access()->current($target);
        $new = RecipientsEditor::without($current, $name);

        if ($new->count() === 1) {
            $this->components->warn('Only one recipient is left: if that identity (token) is lost, nobody can read the private key. Keep a backup recipient.');
        }

        $result = $this->rewrap($target, $new, sprintf('Removed "%s".', $name), $current->fileSha256(), fromManifest: true, problem: $this->manifestProblem($target));

        if ($result === self::SUCCESS) {
            $this->warnNoRevocation($target);
        }

        return $result;
    }

    private function sync(KeyTarget $target): int
    {
        $current = $this->access()->current($target);

        return $this->rewrap($target, $current, 'Synchronised the envelope with the manifest.', $current->fileSha256(), fromManifest: true, problem: $this->manifestProblem($target), problemOverridable: true);
    }

    /** @param  list<string>  $pairs  name=recipient */
    private function init(KeyTarget $target, array $pairs): int
    {
        $env = $target->label;

        if ($pairs === []) {
            return $this->refuse('Usage: config-vault access init <env> <name=recipient>...');
        }

        $map = [];

        foreach ($pairs as $pair) {
            if (! str_contains($pair, '=')) {
                return $this->refuse(sprintf('"%s" is not <name>=<recipient>.', OutputSafe::message($pair)));
            }

            [$name, $recipient] = explode('=', $pair, 2);

            if (array_key_exists($name, $map)) {
                throw new VaultException(sprintf('Vault: a recipient named "%s" is given twice.', $name));
            }

            $map[$name] = $recipient;
        }

        $recipients = Recipients::fromMap($map);
        $access = $this->access();
        $mode = $access->initMode($target);

        if (! $this->confirmRecipients($target, $recipients, (bool) $this->option('force'))) {
            return self::FAILURE;
        }

        if ($mode === InitMode::Rewrap) {
            $plainKey = is_file($target->plainKeyPath());
            $result = $this->rewrap($target, $recipients, sprintf('%s is now managed through vault/%s.', $target->isSigning() ? 'The signing key' : '"'.$env.'"', $target->recipientsFile()), null, confirmed: true);

            if ($result === self::SUCCESS && $plainKey) {
                $this->warnPlainKeyRemains($env);
            }

            return $result;
        }

        if ($target->isSigning()) {
            $key = $this->keyManager()->generateSigning([], false, null, $recipients);

            $this->components->info('Generated the signing key, written to '.$this->vault()->directory().'/signing.key.age.');
            $this->printSigningInstructions($key ?? throw new VaultException('Vault: the signing key was not generated.'), true);
            $this->line(sprintf('vault/signing.key.recipients.json lists the %d recipient(s) the key is wrapped for; commit it together with vault/signing.key.age and vault/%s.', $recipients->count(), RecipientsSignature::FILE));

            return self::SUCCESS;
        }

        $result = $this->keyManager()->generate($env, false, false, [], null, $recipients) ?? throw new VaultException('Vault: the key pair was not generated.');

        $this->components->info(sprintf('Generated key pair for "%s" written to %s.', $env, $this->vault()->directory()));
        $this->printKeyInstructions($env, $result->pair, true, false, false, 0);
        $this->line(sprintf('vault/%s.recipients.json lists the %d recipient(s) the key is wrapped for; commit it together with vault/%s.decrypt.key.age and vault/%s.public.key.', $env, $recipients->count(), $env, $env));

        return self::SUCCESS;
    }

    /** Confirms (unless done), re-wraps the current key for the set and writes the envelope, then the manifest. */
    private function rewrap(KeyTarget $target, Recipients $new, string $done, ?string $plannedFileSha256, bool $confirmed = false, bool $fromManifest = false, ?string $problem = null, bool $problemOverridable = false): int
    {
        if (! $confirmed && ! $this->confirmRecipients($target, $new, (bool) $this->option('force'), $fromManifest, true, $problem, $problemOverridable)) {
            return self::FAILURE;
        }

        $this->noteTargetResolution($target);
        $this->announceSigningKey($target);
        $this->access()->apply($target, $new, $plannedFileSha256, $problem);

        $this->components->info(sprintf(
            '%s %s is wrapped for %d recipient(s) in vault/%s; vault/%s is updated%s. %s',
            $done,
            ucfirst($target->privateKeyName()),
            $new->count(),
            $target->envelopeFile(),
            $target->recipientsFile(),
            $target->isSigning() ? '' : ' (commit both)',
            $target->isSigning() ? 'The signing key and its public key are unchanged.' : 'The key pair, the secrets and the servers\' VAULT_DECRYPTION_KEY are unchanged.',
        ));

        if ($target->isSigning()) {
            $this->line(sprintf('Commit vault/%s, vault/%s and vault/%s together: the signature belongs to the new list.', $target->envelopeFile(), $target->recipientsFile(), RecipientsSignature::FILE));
        }

        return self::SUCCESS;
    }
}
