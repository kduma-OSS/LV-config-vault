<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\KeyTarget;
use App\Keys\RecipientsSignature;
use App\Keys\SigningKeyResolver;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;
use Symfony\Component\Console\Output\OutputInterface;

class KeysCommand extends AuthoringCommand
{
    use ReportsKeys;

    #[\Override]
    protected $signature = 'keys {env : Environment name, or signing.key for the signing key} {--rotate : Re-encrypt every layer of the env with a new key pair} {--force : Overwrite an existing key pair without rotating (existing ciphertexts become unreadable)} {--wrap-age=* : age recipient(s); the private key is stored only as {env}.decrypt.key.age (and printed once)} {--show : Print the private key (always printed with --wrap-age)} {--rewrap : Re-encrypt the current private key for the given --wrap-age recipients (add/remove a YubiKey) without rotating} {--public : signing.key only: print only the base64 public key (for VAULT_SIGNING_PUBLIC_KEYS)}';

    #[\Override]
    protected $description = 'Generate (or rotate) the key pair of a config vault environment, or generate the signing key (signing.key)';

    #[\Override]
    protected function perform(): int
    {
        $target = $this->keyTargetArgument();
        $rotate = (bool) $this->option('rotate');
        $recipients = array_map(strval(...), (array) $this->option('wrap-age'));

        // `--wrap-age=` (an unset shell variable) must not silently produce a plain private key
        if (($recipients === [] && $this->input->hasParameterOption('--wrap-age')) || array_filter($recipients, static fn (string $r): bool => trim($r) === '') !== []) {
            $this->components->error('--wrap-age needs an age recipient (age1…); is the variable empty?');

            return self::FAILURE;
        }

        if ($this->option('public') && ! $target->isSigning()) {
            $this->components->error('--public is only for signing.key (it prints the public key of the signing key).');

            return self::FAILURE;
        }

        if ($target->isSigning()) {
            return $this->signingKey($target, $recipients);
        }

        // Writes can make the signature of the environment stale: take its state first
        $before = $this->signatureHints([$target->label]);
        $result = $this->environmentKeys($target, $recipients, $rotate);

        if ($result === self::SUCCESS) {
            $this->noteStaleSignatures([$target->label], $before);
        }

        return $result;
    }

    /** @param  list<string>  $recipients */
    private function environmentKeys(KeyTarget $target, array $recipients, bool $rotate): int
    {
        $env = $target->label;

        // An environment with a recipients manifest takes its recipients from it; --wrap-age may only repeat that set.
        $managed = $this->access()->find($target);

        if ($managed !== null && $recipients !== [] && ! $managed->sameSet($recipients)) {
            $this->components->error(sprintf('The --wrap-age recipients differ from vault/%s.recipients.json.', $env));
            $this->components->error(sprintf('Change who has access with `config-vault access add|remove %s <name> ...` (repair with `config-vault access sync %s`), then rotate or re-wrap without --wrap-age.', $env, $env));

            return self::FAILURE;
        }

        if ($this->option('rewrap')) {
            return $this->rewrap($target, $recipients, $managed);
        }

        $wrapsManaged = $managed !== null && ($rotate || $this->option('force') || ! is_file($this->vault()->publicKeyPath($env)));

        // A manifest that disagrees with its envelope is not replaced by a new key pair; only `sync` / --rewrap repairs it.
        // (Without a key pair there is no envelope to disagree with.)
        $problem = $managed !== null && is_file($this->vault()->publicKeyPath($env)) ? $this->manifestProblem($target) : null;

        if ($managed !== null && $wrapsManaged && ! $this->confirmRecipients($target, $managed, false, true, false, $problem)) {
            return self::FAILURE;
        }

        if ($rotate) {
            $this->noteKeyResolution($env); // re-encrypting reads the current key
        }

        $result = $this->keyManager()->generate(
            $env,
            $rotate,
            (bool) $this->option('force'),
            $recipients,
            fn (): bool => $this->confirm('Overwriting the key pair makes every existing encrypted value of this environment unreadable. Continue?'),
            $managed,
        );

        if ($result === null) {
            $this->components->warn('Aborted.');

            return self::FAILURE;
        }

        if ($result->removedStaleKey) {
            $this->components->warn($env.'.decrypt.key belonged to the old key pair and was removed.');
        }

        $this->components->info(sprintf('%s key pair for "%s" written to %s.', $rotate ? 'New' : 'Generated', $env, $this->vault()->directory()));
        $this->printKeyInstructions($env, $result->pair, $result->wrapped, (bool) $this->option('show'), $rotate, $result->reencryptedFiles);

        if ($managed !== null) {
            $this->line(sprintf('vault/%s.recipients.json was updated for the new envelope (%d recipient(s)); commit it together with vault/%s.decrypt.key.age.', $env, $managed->count(), $env));
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $recipients
     */
    private function rewrap(KeyTarget $target, array $recipients, ?Recipients $managed): int
    {
        $env = $target->label;

        foreach (['rotate', 'force', 'show'] as $option) {
            if ($this->option($option)) {
                $this->components->error('--rewrap cannot be combined with --'.$option.'.');

                return self::FAILURE;
            }
        }

        if ($managed !== null) {
            return $this->rewrapManaged($target, $managed);
        }

        if ($recipients === []) {
            $this->components->error('--rewrap needs at least one --wrap-age=<recipient> (the complete new recipient set).');

            return self::FAILURE;
        }

        $this->noteKeyResolution($env);
        $path = $this->keyManager()->rewrap($env, $recipients, $this->resolver());

        $this->components->info(sprintf('Re-wrapped the private key of "%s" for %d recipient(s) in vault/%s.decrypt.key.age. The key pair, the secrets and the servers\' VAULT_DECRYPTION_KEY are unchanged.', $env, count($recipients), $env));

        foreach ($recipients as $recipient) {
            $this->line('  '.OutputSafe::message($recipient));
        }

        $this->warnNoRevocation();
        $this->warnPlainKeyRemains($env);

        return self::SUCCESS;
    }

    private function rewrapManaged(KeyTarget $target, Recipients $managed): int
    {
        $env = $target->label;
        $problem = $this->manifestProblem($target);

        if (! $this->confirmRecipients($target, $managed, false, true, false, $problem, true)) {
            return self::FAILURE;
        }

        $this->noteTargetResolution($target);
        $this->announceSigningKey($target);
        $this->access()->apply($target, $managed, $managed->fileSha256(), $problem);

        $this->components->info(sprintf(
            'Re-wrapped %s for the %d recipient(s) of vault/%s (manifest hash updated). %s',
            $target->privateKeyName(),
            $managed->count(),
            $target->recipientsFile(),
            $target->isSigning() ? 'The signing key and its public key are unchanged.' : 'The key pair, the secrets and the servers\' VAULT_DECRYPTION_KEY are unchanged.',
        ));
        $this->warnPlainKeyRemains($env);

        return self::SUCCESS;
    }

    /**
     * `keys signing.key`: generates, re-wraps (--rewrap) or prints the public key (--public) of the signing key. The seed is never
     * printed: --show is refused and there is nothing to rotate in place (a new key needs a new trust anchor).
     *
     * @param  list<string>  $recipients
     */
    private function signingKey(KeyTarget $target, array $recipients): int
    {
        if ($this->option('show')) {
            $this->components->error('--show is refused for signing.key: the signing key is never printed. Use --public for the public key.');

            return self::FAILURE;
        }

        if ($this->option('rotate')) {
            $this->components->error('--rotate does not apply to signing.key: no values are encrypted with it. To replace the key:');
            $this->components->error('1. `config-vault keys signing.key --force` (with --wrap-age=<recipient> again to keep it wrapped); --public prints the new public key;');
            $this->components->error('2. add the new public key to VAULT_SIGNING_PUBLIC_KEYS next to the old one (keep the old one) and deploy that setting;');
            $this->components->error('3. run `config-vault sign --all`, commit and deploy the vault files everywhere (the old key stays in the anchor until then);');
            $this->components->error('4. only then remove the old public key from VAULT_SIGNING_PUBLIC_KEYS (a compromised key can be removed first to revoke it at once, but enforce servers then refuse to boot until a release signed with the new key is deployed).');

            return self::FAILURE;
        }

        if ($this->option('public')) {
            foreach (['force', 'rewrap'] as $option) {
                if ($this->option($option)) {
                    $this->components->error('--public cannot be combined with --'.$option.'.');

                    return self::FAILURE;
                }
            }

            if ($recipients !== []) {
                $this->components->error('--public cannot be combined with --wrap-age.');

                return self::FAILURE;
            }

            return $this->signingPublicKey();
        }

        $managed = $this->access()->find($target);

        if ($managed !== null && $recipients !== [] && ! $managed->sameSet($recipients)) {
            $this->components->error('The --wrap-age recipients differ from vault/signing.key.recipients.json.');
            $this->components->error('Change who has access with `config-vault access add|remove signing.key <name> ...` (repair with `config-vault access sync signing.key`), then re-wrap or replace the key without --wrap-age.');

            return self::FAILURE;
        }

        if ($this->option('rewrap')) {
            if ($this->option('force')) {
                $this->components->error('--rewrap cannot be combined with --force.');

                return self::FAILURE;
            }

            return $managed !== null ? $this->rewrapManaged($target, $managed) : $this->rewrapSigning($target, $recipients);
        }

        $force = (bool) $this->option('force');
        $problem = $managed !== null && $target->exists() && is_file($target->envelopePath()) ? $this->manifestProblem($target) : null;

        if ($managed !== null && ($force || ! $target->exists()) && ! $this->confirmRecipients($target, $managed, false, true, false, $problem, false, true)) {
            return self::FAILURE;
        }

        $hadPlainKey = is_file($target->plainKeyPath());
        $key = $this->keyManager()->generateSigning(
            $recipients,
            $force,
            fn (): bool => $this->confirm('Replacing the signing key invalidates every vault/*.sig for servers that trust only the new public key, and the old key can no longer sign. Continue?'),
            $managed,
        );

        if ($key === null) {
            $this->components->warn('Aborted.');

            return self::FAILURE;
        }

        $wrapped = $managed !== null || $recipients !== [];

        if ($wrapped && $hadPlainKey) {
            $this->components->warn('vault/signing.key belonged to the old key and was removed.');
        }

        $this->components->info(sprintf('Generated the signing key, written to %s.', $this->vault()->directory().'/'.($wrapped ? $target->envelopeFile() : KeyTarget::SIGNING)));
        $this->printSigningInstructions($key, $wrapped);
        $this->warnSigningSourceOverrides($key->keyId(), true);

        if ($managed !== null) {
            $this->line(sprintf('vault/signing.key.recipients.json was updated for the new envelope (%d recipient(s)); commit it together with vault/signing.key.age and vault/%s, or the next checkout gets the new list with the old signature.', $managed->count(), RecipientsSignature::FILE));
        } elseif ($wrapped) {
            $this->line('Who can read the envelope is not listed anywhere yet: `config-vault access init signing.key <name>=<recipient>...` adds a named recipients manifest.');
        }

        return self::SUCCESS;
    }

    /** Prints the public key and nothing else on stdout (CI: VAULT_SIGNING_PUBLIC_KEYS="$(config-vault keys signing.key --public)"); diagnostics go to stderr. */
    private function signingPublicKey(): int
    {
        try {
            $this->noteSigningKeyResolution(toStderr: true);
            $resolver = $this->signingResolver();
            $key = $resolver->resolve() ?? throw SigningKeyResolver::missingKey($resolver->envelopeHint());
            $resolver->forget();
        } catch (VaultException $e) {
            foreach (explode("\n", $e->getMessage()) as $line) {
                $this->output->getErrorStyle()->writeln(OutputSafe::message($line), OutputInterface::OUTPUT_RAW);
            }

            return self::FAILURE;
        }

        $this->output->writeln($key->publicKey(), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /** @param  list<string>  $recipients */
    private function rewrapSigning(KeyTarget $target, array $recipients): int
    {
        if ($recipients === []) {
            $this->components->error('--rewrap needs at least one --wrap-age=<recipient> (the complete new recipient set).');

            return self::FAILURE;
        }

        // the key is resolved first: it may wait for a PIN or touch, which must not hold the lock
        // only the stored key is re-wrapped: VAULT_SIGNING_KEY / its command must not swap the key inside the envelope
        $resolver = $this->signingResolver();
        $this->noteStoredSigningKeyResolution();
        $key = $resolver->resolveStoredForOverwrite() ?? throw SigningKeyResolver::missingStoredKey($resolver->envelopeHint());
        $fingerprint = $resolver->storedFingerprint(); // the key files the key was read from: they must be unchanged under the lock
        $this->line(sprintf('Re-wrapping the signing key with key id %s (read from vault/%s).', $key->keyId(), is_file($target->envelopePath()) ? $target->envelopeFile() : KeyTarget::SIGNING));

        try {
            $this->keyManager()->rewrapSigning($key, $recipients, $fingerprint);
        } finally {
            $resolver->forget();
        }

        $this->components->info(sprintf('Re-wrapped the signing key for %d recipient(s) in vault/signing.key.age. The key and its public key are unchanged.', count($recipients)));

        foreach ($recipients as $recipient) {
            $this->line('  '.OutputSafe::message($recipient));
        }

        $this->warnNoRevocation($target);
        $this->warnPlainKeyRemains(KeyTarget::SIGNING);

        return self::SUCCESS;
    }
}
