<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\KeyCommand;
use KDuma\ConfigVault\KeyEnvelope;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\VaultException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Reads the age-wrapped private key vault/{env}.decrypt.key.age (for the label "signing.key": vault/signing.key.age) with the user's identities (`age -d -i identities.txt`).
 * It may ask for a PIN or a touch (a YubiKey), so only the CLI enables it in the KeyResolver, never the app boot.
 */
final readonly class AgeEnvelope implements KeyEnvelope
{
    /** Seconds the envelope may take (same as the KeyResolver default for a key command). */
    public const int TIMEOUT = 120;

    public function __construct(
        private string $vaultDirectory,
        private AgeIdentities $identities = new AgeIdentities,
        private int $timeout = self::TIMEOUT,
    ) {}

    /** @param  string  $env  an environment, or {@see KeyTarget::SIGNING} */
    public function path(string $env): string
    {
        return $this->vaultDirectory.'/'.KeyTarget::envelopeFileFor($env);
    }

    public function exists(string $env): bool
    {
        return is_file($this->path($env));
    }

    public function identities(): AgeIdentities
    {
        return $this->identities;
    }

    /** True when the envelope of $env exists and the user has identities to try. */
    public function usable(string $env): bool
    {
        return $this->exists($env) && $this->identities->hasIdentities();
    }

    /** usable() is false for an existing envelope only when there are no identities (a missing `age` binary fails later, in start()). */
    public function setupHint(string $env): string
    {
        return sprintf(' vault/%s exists but cannot be read here: no age identity is set up. Run `config-vault yubikey setup` (or add your age identity to identities.txt) and retry.', KeyTarget::envelopeFileFor($env));
    }

    /**
     * @return string the (trimmed) private key
     *
     * @throws VaultException when age is missing, fails, times out or prints nothing
     */
    public function decrypt(string $env): string
    {
        $command = $this->start($env);
        $command->wait();

        return $command->output();
    }

    /**
     * Starts `age -d` without waiting for it (finish with wait()/running() and output()). stderr (PIN, touch requests) goes to the terminal
     * (unless $passStderr is false: the caller shows it) and is kept for diagnostics; failures read like decrypt()'s.
     *
     * @param  array<string, string|false>  $extraEnv  added to the environment of age (and the plugins it spawns)
     *
     * @throws VaultException when age is missing or there is no envelope or identities file
     */
    public function start(string $env, array $extraEnv = [], bool $passStderr = true): KeyCommand
    {
        $age = Age::find() ?? throw $this->failed($env, null, 'the "age" binary is not installed (https://github.com/FiloSottile/age)');
        $identities = $this->identities->path();

        if ($identities === null || ! $this->exists($env)) {
            throw $this->failed($env, null, 'no envelope or identities file');
        }

        return KeyCommand::start(
            $env,
            [$age, '-d', '-i', $identities, $this->path($env)],
            KeyTarget::envelopeFileFor($env),
            dirname($this->vaultDirectory),
            $this->timeout,
            $extraEnv + Age::processEnvironment(), // the broker's PATH etc. win; no VAULT_DECRYPTION_KEY* reaches age, locale workaround kept
            $passStderr,
            failure: fn (?int $exitCode, ?string $reason): VaultException => $this->failed($env, $exitCode, $exitCode !== null && $exitCode !== 0 ? $this->pluginHint() : $reason),
        );
    }

    /** The failure of reading the envelope; the message of an environment is VaultException::envelopeFailed()'s. */
    private function failed(string $label, ?int $exitCode, ?string $reason): VaultException
    {
        if ($label !== KeyTarget::SIGNING) {
            return VaultException::envelopeFailed($label, $exitCode, $reason);
        }

        return new VaultException(sprintf(
            'Vault: reading %s with your age identities for the signing key failed%s%s.',
            KeyTarget::envelopeFileFor($label),
            $exitCode !== null ? sprintf(' (exit code %d)', $exitCode) : '',
            $reason !== null ? ': '.$reason : '',
        ));
    }

    /** age fails on an AGE-PLUGIN-YUBIKEY identity without its plugin, even when a later identity would match. */
    private function pluginHint(): ?string
    {
        foreach ($this->identities->entries() as $entry) {
            if (str_starts_with($entry->identity, 'AGE-PLUGIN-YUBIKEY-1')) {
                return (new ExecutableFinder)->find('age-plugin-yubikey') === null
                    ? 'age-plugin-yubikey is not installed (https://github.com/str4d/age-plugin-yubikey), but identities.txt holds a YubiKey identity'
                    : null;
            }
        }

        return null;
    }
}
