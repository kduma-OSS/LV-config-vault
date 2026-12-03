<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\KeyTarget;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Signing\SigningKey;

/** Output shared by the commands that generate or re-wrap a private key (keys, access). */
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
            $this->line('Local use: run `config-vault yubikey setup` once; commands then read the key through your age identity automatically.');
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

    /**
     * After a signing key was generated: the public key (not secret) and what to do with it. The seed is never printed.
     *
     * @param  bool  $wrapped  stored only as vault/signing.key.age
     */
    protected function printSigningInstructions(SigningKey $key, bool $wrapped): void
    {
        $this->newLine();
        $this->line('Public key: '.$key->publicKey().'  (key id '.$key->keyId().')');
        $this->line($wrapped
            ? 'The private key is stored only encrypted in vault/signing.key.age and is never printed. Commit vault/signing.key.age.'
            : 'The private key is vault/signing.key (mode 0600, gitignored, never commit it, never printed). Back it up; or wrap it with `config-vault keys signing.key --rewrap --wrap-age=<recipient>`.');
        $this->newLine();
        $this->line('Next:');
        $this->line('  1. Add the public key to VAULT_SIGNING_PUBLIC_KEYS on every server and in CI (a GitHub variable works: `config-vault keys signing.key --public` prints it).');
        $this->line($wrapped
            ? '  2. Commit vault/signing.key.age (and vault/signing.key.recipients.json, when it exists).'
            : '  2. Keep vault/signing.key private, or commit it only wrapped: `config-vault keys signing.key --rewrap --wrap-age=<recipient>`.');
        $this->line('  3. Sign the environments: `config-vault sign --all`, then commit the vault/*.sig files.');
    }

    protected function warnNoRevocation(?KeyTarget $target = null): void
    {
        if ($target?->isSigning() === true) {
            $this->components->warn('Removing a recipient does not revoke it: the old .age file stays in git history. After a lost or compromised signing key, replace the key. In this order (no downtime): 1. `keys signing.key --force`, then add the new public key (`keys signing.key --public`) to VAULT_SIGNING_PUBLIC_KEYS next to the old one; 2. `config-vault sign --all`, commit and deploy; 3. only then remove the old public key from VAULT_SIGNING_PUBLIC_KEYS.');
            $this->components->warn('To revoke a compromised key at once, remove its public key from VAULT_SIGNING_PUBLIC_KEYS first: servers in enforce mode then refuse to boot until a release signed with the new key is deployed (downtime).');

            return;
        }

        $this->components->warn('Removing a recipient does not revoke it: the old .age file stays in git history. After a lost or compromised key, rotate (--rotate).');
    }

    protected function warnPlainKeyRemains(string $env): void
    {
        $file = $env === KeyTarget::SIGNING ? KeyTarget::SIGNING : $env.'.decrypt.key';

        if (is_file($this->vault()->directory().'/'.$file)) {
            $this->components->warn(sprintf('vault/%s still exists in plain text (gitignored); delete it if the key should only be available through age.', $file));
        }
    }
}
