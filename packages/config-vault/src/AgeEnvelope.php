<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Reads the age-wrapped private key vault/{env}.decrypt.key.age with the user's identities (`age -d -i identities.txt`).
 * It may ask for a PIN or a touch (a YubiKey), so only vault commands enable it in the KeyResolver, never the app boot.
 */
final readonly class AgeEnvelope
{
    public function __construct(
        private string $vaultDirectory,
        private AgeIdentities $identities = new AgeIdentities,
        private int $timeout = 120,
    ) {}

    public function path(string $env): string
    {
        return $this->vaultDirectory.'/'.$env.'.decrypt.key.age';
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

    /**
     * @return string the (trimmed) private key
     *
     * @throws VaultException when age is missing, fails, times out or prints nothing
     */
    public function decrypt(string $env): string
    {
        $age = Age::find() ?? throw VaultException::envelopeFailed($env, null, 'the "age" binary is not installed (https://github.com/FiloSottile/age)');
        $identities = $this->identities->path();

        if ($identities === null || ! $this->exists($env)) {
            throw VaultException::envelopeFailed($env, null, 'no envelope or identities file');
        }

        $process = new Process([$age, '-d', '-i', $identities, $this->path($env)], dirname($this->vaultDirectory), Age::processEnvironment());
        $process->setTimeout($this->timeout);

        try {
            // stderr goes straight through so prompts (PIN, touch requests) stay visible
            $process->run(static function (string $type, string $buffer): void {
                if ($type === Process::ERR && defined('STDERR')) {
                    fwrite(STDERR, $buffer);
                }
            });
        } catch (ProcessTimedOutException) {
            throw VaultException::envelopeFailed($env, null, 'timed out after '.$this->timeout.'s');
        }

        if (! $process->isSuccessful()) {
            throw VaultException::envelopeFailed($env, $process->getExitCode(), $this->pluginHint());
        }

        $output = trim($process->getOutput());

        if ($output === '') {
            throw VaultException::envelopeFailed($env, 0, 'empty output');
        }

        return $output;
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
