<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\Signing\SignatureStatus;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\VaultException;

/** Verifies vault/{env}.sig against VAULT_SIGNING_PUBLIC_KEYS, whatever VAULT_SIGNATURE_MODE says. Needs no private key. */
class VerifyCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:verify {env? : Environment; all environments when omitted}
        {--public-key=* : Trust this public key instead of VAULT_SIGNING_PUBLIC_KEYS (repeatable)}';

    #[\Override]
    protected $description = 'Verify the signed manifest of the config vault against the trusted public keys (ignores VAULT_SIGNATURE_MODE, needs no private key, safe for CI)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->argument('env');
        $vault = $this->vault();

        if (is_string($env) && $env !== '') {
            $envs = [$this->envArgument()];
        } else {
            $envs = $vault->environments();
        }

        if ($envs === []) {
            throw new VaultException('Vault: there are no environments to verify.');
        }

        $keys = array_values(array_filter((array) $this->option('public-key'), static fn (mixed $key): bool => is_string($key) && trim($key) !== ''));
        $override = $keys === [] ? null : TrustedKeys::fromString(implode(',', $keys));
        $policy = $this->policy();
        $failed = false;

        foreach ($envs as $name) {
            $result = $policy->verify($name, $override);

            if ($result->status === SignatureStatus::Valid) {
                $this->line(OutputSafe::message(sprintf('OK %s: signed by %s', $name, $result->signedBy ?? '?')));

                continue;
            }

            $failed = true;
            $this->components->error(OutputSafe::message($result->message));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
