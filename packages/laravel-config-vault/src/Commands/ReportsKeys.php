<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;

/** Output shared by the commands that generate or re-wrap a private key (vault:keys, vault:access). */
trait ReportsKeys
{
    protected function printKeyInstructions(string $env, KeyPair $pair, bool $wrapped, bool $show, bool $rotated, int $files): void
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

    protected function warnNoRevocation(): void
    {
        $this->components->warn('Removing a recipient does not revoke it: the old .age file stays in git history. After a lost or compromised key, rotate (--rotate).');
    }

    protected function warnPlainKeyRemains(string $env): void
    {
        if (is_file($this->vault()->directory().'/'.$env.'.decrypt.key')) {
            $this->components->warn(sprintf('vault/%s.decrypt.key still exists in plain text (gitignored); delete it if the key should only be available through age.', $env));
        }
    }
}
