<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\SigningKeyResolver;
use App\Keys\VaultLock;
use KDuma\ConfigVault\Signing\ManifestHint;
use KDuma\ConfigVault\Signing\ManifestSigner;
use KDuma\ConfigVault\Signing\ManifestVerifier;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * Signs vault/{env}.sig with the signing key (see {@see SigningKeyResolver} for where it comes from). The signature covers
 * what the vault contains now, so review `git diff vault/` first: signing says "this is what I meant to deploy".
 */
class SignCommand extends AuthoringCommand
{
    #[\Override]
    protected $signature = 'sign {env? : Environment} {--all : Every environment} {--force : Sign even when check reports problems}';

    #[\Override]
    protected $description = 'Sign the manifest of a config vault environment (vault/{env}.sig) with the signing key';

    #[\Override]
    protected function perform(): int
    {
        $given = (string) $this->argument('env') !== '';
        $all = (bool) $this->option('all');

        if ($given === $all) {
            $this->components->error('Give an environment to sign, or --all (exactly one of them).');

            return self::FAILURE;
        }

        $vault = $this->vault();
        $envs = $all ? $vault->environments() : [$this->envArgument()];

        if ($envs === []) {
            throw new VaultException('Vault: there are no environments to sign.');
        }

        $trusted = $this->localAnchor();
        $this->printPriorStatus($envs, $trusted);

        $resolver = $this->signingResolver();

        if (! $resolver->available()) {
            throw SigningKeyResolver::missingKey($resolver->envelopeHint());
        }

        try {
            $this->noteSigningKeyResolution();
            $key = $resolver->resolve() ?? throw SigningKeyResolver::missingKey($resolver->envelopeHint());

            return $this->signAll($envs, $key, $trusted);
        } finally {
            $resolver->forget();
        }
    }

    /**
     * @param  list<string>  $envs
     */
    private function signAll(array $envs, SigningKey $key, ?TrustedKeys $trusted): int
    {
        $vault = $this->vault();
        $lock = VaultLock::acquire($vault->directory());

        try {
            if (! $this->option('force')) {
                $refused = false;

                foreach ($envs as $env) {
                    foreach ($vault->check($env) as $problem) {
                        $this->components->error(OutputSafe::message($problem));
                        $refused = true;
                    }
                }

                if ($refused) {
                    $this->components->error('Refusing to sign while `config-vault check` reports problems (above). Fix them, or pass --force. Nothing was signed.');

                    return self::FAILURE;
                }
            }

            $signer = new ManifestSigner($vault);
            $files = [];

            foreach ($envs as $env) {
                $result = $signer->sign($env, $key);

                if (! $result['changed']) {
                    $this->line(OutputSafe::message(sprintf('%s: already signed by %s', $env, $result['kid'])));

                    continue;
                }

                $files[] = 'vault/'.$env.'.sig';
                $this->components->info(OutputSafe::message(sprintf('Signed %s as %s', $env, $result['kid'])));

                if ($result['dropped'] > 0) {
                    $this->line(sprintf('  dropped %d signature(s) made for an older state', $result['dropped']));
                }
            }
        } finally {
            $lock->release();
        }

        if ($trusted !== null && ! in_array($key->keyId(), $trusted->keyIds(), true)) {
            $this->components->warn(sprintf('The signing key %s is not in VAULT_SIGNING_PUBLIC_KEYS here, so `config-vault verify` will not accept these signatures with this setting. Add its public key (`config-vault keys signing.key --public`).', $key->keyId()));
        }

        if ($files !== []) {
            $this->line('Commit '.implode(', ', $files));
        }

        return self::SUCCESS;
    }

    /** The local trust anchor, or null when VAULT_SIGNING_PUBLIC_KEYS is not set (or unusable: then the prior status is unverified, too). */
    private function localAnchor(): ?TrustedKeys
    {
        try {
            $trusted = $this->policy()->trusted();
        } catch (VaultException $e) {
            $this->components->warn(OutputSafe::message($e->getMessage().' The prior status is shown unverified.'));

            return null;
        }

        return $trusted->isEmpty() ? null : $trusted;
    }

    /**
     * What each environment's signature is before signing: verified when the trust anchor is set here, otherwise only what the files say.
     *
     * @param  list<string>  $envs
     */
    private function printPriorStatus(array $envs, ?TrustedKeys $trusted): void
    {
        $verifier = new ManifestVerifier($this->vault());

        if ($trusted === null) {
            $this->line('VAULT_SIGNING_PUBLIC_KEYS is not set here: the current state is judged from the files only (unverified).');
        }

        foreach ($envs as $env) {
            if ($trusted !== null) {
                $result = $verifier->verify($env, $trusted);
                $status = $result->status->value.($result->signedBy !== null ? ' (signed by '.$result->signedBy.')' : '');
            } else {
                $status = match ($verifier->hint($env)) {
                    ManifestHint::Missing => 'no signature',
                    ManifestHint::Unreadable => 'unreadable',
                    ManifestHint::InStep => 'in step with the vault, unverified',
                    ManifestHint::OutOfStep => 'out of step with the vault, unverified',
                };
            }

            $this->line(OutputSafe::message(sprintf('%s: %s', $env, $status)));
        }

        $this->newLine();
    }
}
