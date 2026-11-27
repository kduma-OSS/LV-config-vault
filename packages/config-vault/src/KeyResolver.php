<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Finds the private key of environment E (NAME = E upper-cased, "-" as "_"), first match wins:
 *
 *  1. VAULT_DECRYPTION_KEY_{NAME}          explicit, must match {E}.public.key
 *  2. VAULT_DECRYPTION_KEY_COMMAND_{NAME}  explicit command printing the key, must match
 *  3. VAULT_DECRYPTION_KEY                 generic (a server has one env); used only if it matches
 *                                          {E}.public.key (or there is no such file), otherwise ignored
 *                                          (ignoredGenericKey() tells, for the "no key" message)
 *  4. vault/{E}.decrypt.key                must match
 *
 * Memoized per env.
 */
final class KeyResolver
{
    /** @var \Closure(string): (string|null) */
    private readonly \Closure $envReader;

    /** @var array<string, KeyPair|null> */
    private array $resolved = [];

    /** @var array<string, true> */
    private array $ignoredGeneric = [];

    public function __construct(
        private readonly string $vaultDirectory,
        ?callable $envReader = null,
        private readonly int $commandTimeout = 120,
    ) {
        $this->envReader = $envReader !== null
            ? \Closure::fromCallable($envReader)
            : self::processEnvironment(...);
    }

    /** Default reader: $_SERVER, then $_ENV, then getenv() (what a plain PHP process sees). */
    public static function processEnvironment(string $key): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? $value : null;
    }

    /** True for the names this resolver reads keys or key commands from: VAULT_DECRYPTION_KEY and VAULT_DECRYPTION_KEY_*. */
    public static function isKeyVariable(string $name): bool
    {
        return $name === 'VAULT_DECRYPTION_KEY' || str_starts_with($name, 'VAULT_DECRYPTION_KEY_');
    }

    /** Suffix of the per-environment variables, e.g. "web-1" becomes "WEB_1". */
    public static function variableSuffix(string $env): string
    {
        return strtoupper(str_replace('-', '_', $env));
    }

    public function resolve(string $env): ?KeyPair
    {
        if (array_key_exists($env, $this->resolved)) {
            return $this->resolved[$env];
        }

        return $this->resolved[$env] = $this->find($env);
    }

    /** True when the key of $env was already looked up (memoized), so resolve() will not run a key command again. */
    public function isResolved(string $env): bool
    {
        return array_key_exists($env, $this->resolved);
    }

    /** True when resolve($env) would run a key command (VAULT_DECRYPTION_KEY_COMMAND_{ENV} set and no explicit VAULT_DECRYPTION_KEY_{ENV}). */
    public function usesCommand(string $env): bool
    {
        if (! Vault::isValidName($env)) {
            return false;
        }

        $suffix = self::variableSuffix($env);

        return $this->read('VAULT_DECRYPTION_KEY_'.$suffix) === null && $this->read('VAULT_DECRYPTION_KEY_COMMAND_'.$suffix) !== null;
    }

    /** Drops the memoized key pairs of $env (null = all), so the next resolve() looks the key up again (key commands run again). */
    public function forget(?string $env = null): void
    {
        if ($env === null) {
            $this->resolved = [];
            $this->ignoredGeneric = [];

            return;
        }

        unset($this->resolved[$env], $this->ignoredGeneric[$env]);
    }

    /** True when VAULT_DECRYPTION_KEY is set but belongs to another key pair than the env's public key. */
    public function ignoredGenericKey(string $env): bool
    {
        return isset($this->ignoredGeneric[$env]);
    }

    private function find(string $env): ?KeyPair
    {
        if (! Vault::isValidName($env)) {
            throw VaultException::invalidName('environment', $env);
        }

        $suffix = self::variableSuffix($env);

        $name = 'VAULT_DECRYPTION_KEY_'.$suffix;
        $secret = $this->read($name);

        if ($secret !== null) {
            return $this->verified($env, $secret, $name);
        }

        $name = 'VAULT_DECRYPTION_KEY_COMMAND_'.$suffix;
        $command = $this->read($name);

        if ($command !== null) {
            return $this->verified($env, $this->runCommand($env, $command, $name), $name);
        }

        $generic = $this->read('VAULT_DECRYPTION_KEY');

        if ($generic !== null) {
            $pair = $this->pair($generic, 'VAULT_DECRYPTION_KEY');

            if ($this->matchesPublicKey($env, $pair)) {
                return $pair;
            }

            $this->ignoredGeneric[$env] = true;
        }

        $file = $this->vaultDirectory.'/'.$env.'.decrypt.key';
        $content = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return $content !== '' ? $this->verified($env, $content, basename($file)) : null;
    }

    private function read(string $name): ?string
    {
        $value = trim(($this->envReader)($name) ?? '');

        return $value !== '' ? $value : null;
    }

    private function verified(string $env, #[\SensitiveParameter] string $secret, string $source): KeyPair
    {
        $pair = $this->pair($secret, $source);

        if (! $this->matchesPublicKey($env, $pair)) {
            throw VaultException::keyMismatch($env, $source);
        }

        return $pair;
    }

    private function pair(#[\SensitiveParameter] string $secret, string $source): KeyPair
    {
        try {
            return KeyPair::fromSecretKey($secret);
        } catch (VaultException) {
            throw VaultException::invalidKey(sprintf('expected base64 of %d bytes', SODIUM_CRYPTO_BOX_SECRETKEYBYTES), $source);
        }
    }

    private function matchesPublicKey(string $env, KeyPair $pair): bool
    {
        $path = $this->vaultDirectory.'/'.$env.'.public.key';

        return ! is_file($path) || hash_equals(trim((string) file_get_contents($path)), $pair->publicKey());
    }

    private function runCommand(string $env, string $command, string $source): string
    {
        $process = Process::fromShellCommandline($command, dirname($this->vaultDirectory));
        $process->setTimeout($this->commandTimeout);

        try {
            // stderr goes straight through so prompts (PIN, touch requests) stay visible
            $process->run(static function (string $type, string $buffer): void {
                if ($type === Process::ERR && defined('STDERR')) {
                    fwrite(STDERR, $buffer);
                }
            });
        } catch (ProcessTimedOutException) {
            throw VaultException::keyCommandFailed($env, $source, null, 'timed out after '.$this->commandTimeout.'s');
        }

        if (! $process->isSuccessful()) {
            throw VaultException::keyCommandFailed($env, $source, $process->getExitCode());
        }

        $output = trim($process->getOutput());

        if ($output === '') {
            throw VaultException::keyCommandFailed($env, $source, 0, 'empty output');
        }

        return $output;
    }
}
