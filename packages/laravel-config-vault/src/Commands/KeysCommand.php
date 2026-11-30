<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;

class KeysCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:keys {env : Environment name} {--rotate : Re-encrypt every layer of the env with a new key pair} {--force : Overwrite an existing key pair without rotating (existing ciphertexts become unreadable)} {--wrap-age=* : age recipient(s); the private key is stored only as {env}.decrypt.key.age (and printed once)} {--show : Print the private key (always printed with --wrap-age)} {--rewrap : Re-encrypt the current private key for the given --wrap-age recipients (add/remove a YubiKey) without rotating}';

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

        if ($this->option('rewrap')) {
            return $this->rewrap($env, $recipients);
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
        );

        if ($result === null) {
            $this->components->warn('Aborted.');

            return self::FAILURE;
        }

        if ($result->removedStaleKey) {
            $this->components->warn($env.'.decrypt.key belonged to the old key pair and was removed.');
        }

        $this->components->info(sprintf('%s key pair for "%s" written to %s.', $rotate ? 'New' : 'Generated', $env, $this->vault()->directory()));
        $this->printInstructions($env, $result->pair, $result->wrapped, (bool) $this->option('show'), $rotate, $result->reencryptedFiles);

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $recipients
     */
    private function rewrap(string $env, array $recipients): int
    {
        foreach (['rotate', 'force', 'show'] as $option) {
            if ($this->option($option)) {
                $this->components->error('--rewrap cannot be combined with --'.$option.'.');

                return self::FAILURE;
            }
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

        $this->components->warn('Removing a recipient does not revoke it: the old .age file stays in git history. After a lost or compromised key, rotate (--rotate).');

        if (is_file($this->vault()->directory().'/'.$env.'.decrypt.key')) {
            $this->components->warn(sprintf('vault/%s.decrypt.key still exists in plain text (gitignored); delete it if the key should only be available through age.', $env));
        }

        return self::SUCCESS;
    }

    private function printInstructions(string $env, KeyPair $pair, bool $wrapped, bool $show, bool $rotated, int $files): void
    {
        $this->newLine();

        if ($wrapped || $show) {
            $this->line('Private key (printed only now'.($wrapped ? ', the repository keeps it only encrypted in '.$env.'.decrypt.key.age' : ', also stored in vault/'.$env.'.decrypt.key').'):');
            $this->line('  '.$pair->secretKey());
            $this->newLine();
        }

        if ($wrapped) {
            $this->components->warn(sprintf('The private key is stored only encrypted in %s.decrypt.key.age. Put the key above into Forge/Cloud as VAULT_DECRYPTION_KEY now, then discard it.', $env));
            $this->line('Local use: run `vault:yubikey setup` once (CLI: `config-vault yubikey setup`); vault commands then read the key through your age identity automatically.');
            $this->line(sprintf('Alternative: VAULT_DECRYPTION_KEY_COMMAND_%s="age -d -i <identity> vault/%s.decrypt.key.age"', KeyResolver::variableSuffix($env), $env));
        } else {
            $this->line(sprintf('Private key: vault/%s.decrypt.key (mode 0600, gitignored, never commit it). It is not printed; use --show or `cat vault/%s.decrypt.key`.', $env, $env));
            $this->line('Servers: set VAULT_DECRYPTION_KEY to its content (Forge Environment / Cloud Secret).');
        }

        if ($rotated) {
            $this->newLine();
            $this->line(sprintf('Re-encrypted %d file(s). Old ciphertexts and the new key are incompatible with the old ones: first set the new VAULT_DECRYPTION_KEY on the servers, then deploy the commit with the vault files (pause auto-deploy in between).', $files));
        }
    }
}
