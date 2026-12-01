<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\KeyTarget;
use KDuma\ConfigVault\Recipients;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

class KeysCommand extends AuthoringCommand
{
    use ReportsKeys;

    #[\Override]
    protected $signature = 'keys {env : Environment name} {--rotate : Re-encrypt every layer of the env with a new key pair} {--force : Overwrite an existing key pair without rotating (existing ciphertexts become unreadable)} {--wrap-age=* : age recipient(s); the private key is stored only as {env}.decrypt.key.age (and printed once)} {--show : Print the private key (always printed with --wrap-age)} {--rewrap : Re-encrypt the current private key for the given --wrap-age recipients (add/remove a YubiKey) without rotating}';

    #[\Override]
    protected $description = 'Generate (or rotate) the key pair of a config vault environment';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument(mustExist: false);
        $rotate = (bool) $this->option('rotate');
        $recipients = array_map(strval(...), (array) $this->option('wrap-age'));

        // `--wrap-age=` (an unset shell variable) must not silently produce a plain private key
        if (($recipients === [] && $this->input->hasParameterOption('--wrap-age')) || array_filter($recipients, static fn (string $r): bool => trim($r) === '') !== []) {
            $this->components->error('--wrap-age needs an age recipient (age1…); is the variable empty?');

            return self::FAILURE;
        }

        // An environment with a recipients manifest takes its recipients from it; --wrap-age may only repeat that set.
        $target = KeyTarget::env($this->vault(), $env);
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

        $this->noteKeyResolution($env);
        $this->access()->apply($target, $managed, $managed->fileSha256(), $problem);

        $this->components->info(sprintf('Re-wrapped the private key of "%s" for the %d recipient(s) of vault/%s.recipients.json (manifest hash updated). The key pair, the secrets and the servers\' VAULT_DECRYPTION_KEY are unchanged.', $env, $managed->count(), $env));
        $this->warnPlainKeyRemains($env);

        return self::SUCCESS;
    }
}
