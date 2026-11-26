<?php

declare(strict_types=1);

namespace Support\Vault;

use Illuminate\Support\Env;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Finds the private key of an environment: VAULT_DECRYPTION_KEY, then
 * VAULT_DECRYPTION_KEY_COMMAND, then vault/{env}.decrypt.key. Memoized per env.
 */
final class KeyResolver
{
    private const int COMMAND_TIMEOUT = 120;

    /** @var \Closure(string): (string|null) */
    private readonly \Closure $envReader;

    /** @var array<string, KeyPair|null> */
    private array $resolved = [];

    public function __construct(
        private readonly string $vaultDirectory,
        ?callable $envReader = null,
    ) {
        $this->envReader = $envReader !== null
            ? \Closure::fromCallable($envReader)
            : static function (string $key): ?string {
                $value = Env::get($key);

                return is_string($value) ? $value : null;
            };
    }

    public function resolve(string $env): ?KeyPair
    {
        if (array_key_exists($env, $this->resolved)) {
            return $this->resolved[$env];
        }

        [$secret, $source] = $this->findSecret($env);

        if ($secret === null) {
            return $this->resolved[$env] = null;
        }

        $pair = KeyPair::fromSecretKey($secret);
        $this->assertMatchesPublicKey($env, $pair, (string) $source);

        return $this->resolved[$env] = $pair;
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function findSecret(string $env): array
    {
        $key = trim(($this->envReader)('VAULT_DECRYPTION_KEY') ?? '');

        if ($key !== '') {
            return [$key, 'VAULT_DECRYPTION_KEY'];
        }

        $command = trim(($this->envReader)('VAULT_DECRYPTION_KEY_COMMAND') ?? '');

        if ($command !== '') {
            return [$this->runCommand($env, $command), 'VAULT_DECRYPTION_KEY_COMMAND'];
        }

        $file = $this->vaultDirectory.'/'.$env.'.decrypt.key';

        if (preg_match('/^[A-Za-z0-9_-]+$/', $env) === 1 && is_file($file)) {
            $content = trim((string) file_get_contents($file));

            if ($content !== '') {
                return [$content, basename($file)];
            }
        }

        return [null, null];
    }

    private function runCommand(string $env, string $command): string
    {
        $process = Process::fromShellCommandline($command, dirname($this->vaultDirectory));
        $process->setTimeout(self::COMMAND_TIMEOUT);

        try {
            // stderr goes straight through so prompts (PIN, touch requests) stay visible
            $process->run(static function (string $type, string $buffer): void {
                if ($type === Process::ERR && defined('STDERR')) {
                    fwrite(STDERR, $buffer);
                }
            });
        } catch (ProcessTimedOutException) {
            throw VaultException::keyCommandFailed($env, null, 'timed out after '.self::COMMAND_TIMEOUT.'s');
        }

        if (! $process->isSuccessful()) {
            throw VaultException::keyCommandFailed($env, $process->getExitCode());
        }

        $output = trim($process->getOutput());

        if ($output === '') {
            throw VaultException::keyCommandFailed($env, 0, 'empty output');
        }

        return $output;
    }

    private function assertMatchesPublicKey(string $env, KeyPair $pair, string $source): void
    {
        $path = $this->vaultDirectory.'/'.$env.'.public.key';

        if (preg_match('/^[A-Za-z0-9_-]+$/', $env) !== 1 || ! is_file($path)) {
            return;
        }

        if (! hash_equals(trim((string) file_get_contents($path)), $pair->publicKey())) {
            throw VaultException::keyMismatch($env, $source);
        }
    }
}
