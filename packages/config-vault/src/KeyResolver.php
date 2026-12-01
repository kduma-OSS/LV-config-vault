<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/**
 * Finds the private key of environment E (NAME = E upper-cased, "-" as "_"), first match wins:
 *
 *  1. VAULT_DECRYPTION_KEY_{NAME}          explicit, must match {E}.public.key
 *  2. VAULT_DECRYPTION_KEY_COMMAND_{NAME}  explicit command printing the key, must match
 *  3. VAULT_DECRYPTION_KEY                 generic (a server has one env); used only if it matches
 *                                          {E}.public.key (or there is no such file), otherwise ignored
 *                                          (ignoredGenericKey() tells, for the "no key" message)
 *  4. vault/{E}.decrypt.key                must match
 *  5. an envelope (KeyEnvelope, e.g. the CLI's age envelope over vault/{E}.decrypt.key.age with the user's identities;
 *                                          may ask for a PIN or touch); only after useEnvelope(), which interactive tools
 *                                          call and the application boot never does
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

    private ?KeyEnvelope $envelope = null;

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

    /**
     * True for the names that hold or point to a private key: VAULT_DECRYPTION_KEY, VAULT_DECRYPTION_KEY_* and the
     * signing key's VAULT_SIGNING_KEY, VAULT_SIGNING_KEY_* (VAULT_SIGNING_PUBLIC_KEYS is public and not matched).
     */
    public static function isKeyVariable(string $name): bool
    {
        return $name === 'VAULT_DECRYPTION_KEY' || str_starts_with($name, 'VAULT_DECRYPTION_KEY_')
            || $name === 'VAULT_SIGNING_KEY' || str_starts_with($name, 'VAULT_SIGNING_KEY_');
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

    /** Enables source 5 (an envelope, e.g. the CLI's age envelope). Memoized "no key" results are dropped, they may have been found before the envelope was on. */
    public function useEnvelope(KeyEnvelope $envelope): void
    {
        $this->envelope = $envelope;
        $this->resolved = array_filter($this->resolved, static fn (?KeyPair $pair): bool => $pair !== null);
    }

    public function hasEnvelope(): bool
    {
        return $this->envelope !== null;
    }

    /**
     * True when resolve($env) would run a key command or read the age envelope (a PIN or touch may be asked):
     * the first source that applies is VAULT_DECRYPTION_KEY_COMMAND_{ENV}, or the envelope when nothing earlier provides a key.
     */
    public function mayPrompt(string $env): bool
    {
        return $this->promptingSource($env) !== null;
    }

    /**
     * Which prompting source resolve($env) would use, for a front end that handles them differently: 'command' for
     * VAULT_DECRYPTION_KEY_COMMAND_{ENV} (an arbitrary program that may ask on the terminal itself), 'envelope' for the envelope,
     * null when the key comes from a source that never prompts (or from none). Like mayPrompt() it describes the configuration
     * only and ignores a memoized key (combine it with isResolved() or needsUnlock()); nothing is run.
     *
     * @return 'command'|'envelope'|null
     */
    public function promptsThrough(string $env): ?string
    {
        $source = $this->promptingSource($env);

        if ($source === null) {
            return null;
        }

        return $source[0] === 'envelope' ? 'envelope' : 'command';
    }

    /**
     * The source of $env's key when it is one that may prompt, walking the sources in find()'s order without running anything.
     *
     * @return array{0: string, 1: string}|null [variable name, command] for a key command, ['envelope', ''] for the envelope
     */
    private function promptingSource(string $env): ?array
    {
        if (! Vault::isValidName($env)) {
            return null;
        }

        $suffix = self::variableSuffix($env);

        if ($this->read('VAULT_DECRYPTION_KEY_'.$suffix) !== null) {
            return null;
        }

        $name = 'VAULT_DECRYPTION_KEY_COMMAND_'.$suffix;
        $command = $this->read($name);

        if ($command !== null) {
            return [$name, $command];
        }

        $generic = $this->read('VAULT_DECRYPTION_KEY');

        if ($generic !== null) {
            try {
                if ($this->matchesPublicKey($env, KeyPair::fromSecretKey($generic))) {
                    return null;
                }
            } catch (VaultException) {
                return null; // find() fails on it before anything could prompt
            }
        }

        $file = $this->vaultDirectory.'/'.$env.'.decrypt.key';

        if (is_file($file) && trim((string) file_get_contents($file)) !== '') {
            return null;
        }

        return ($this->envelope?->usable($env) ?? false) ? ['envelope', ''] : null;
    }

    /** True when {env}.decrypt.key.age exists but cannot be read here (no envelope enabled or an unusable one). */
    public function envelopeNeedsSetup(string $env): bool
    {
        return $this->envelopeHint($env) !== null;
    }

    /**
     * For the "no key" message: null when there is no {env}.decrypt.key.age or the envelope can be used; otherwise why it cannot
     * (the envelope's own setupHint(), or, without an envelope (the application, the plugin), that only the CLI reads it).
     */
    public function envelopeHint(string $env): ?string
    {
        if (! Vault::isValidName($env) || ! is_file($this->vaultDirectory.'/'.$env.'.decrypt.key.age')) {
            return null;
        }

        if ($this->envelope === null) {
            return VaultException::envelopeSetupHint($env);
        }

        return $this->envelope->usable($env) ? null : $this->envelope->setupHint($env);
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

        if ($content !== '') {
            return $this->verified($env, $content, basename($file));
        }

        if ($this->envelope !== null && $this->envelope->usable($env)) {
            return $this->verified($env, $this->envelope->decrypt($env), $env.'.decrypt.key.age');
        }

        return null;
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
        $process = $this->launch($env, $command, $source);
        $process->wait();

        return $process->output();
    }

    /** @param  array<string, string>  $environment */
    private function launch(string $env, string $command, string $source, array $environment = [], bool $passStderr = true): KeyCommand
    {
        return KeyCommand::start($env, $command, $source, dirname($this->vaultDirectory), $this->commandTimeout, $environment, $passStderr);
    }

    /** True when startAsync($env) would start a command: the key is not memoized and comes from a prompting source. */
    public function needsUnlock(string $env): bool
    {
        return ! array_key_exists($env, $this->resolved) && $this->promptingSource($env) !== null;
    }

    /**
     * Starts what resolve($env) would run (the key command, else the envelope) without waiting for it (finish with complete()).
     * Null when nothing would prompt: the key is memoized already or comes from somewhere else.
     *
     * @param  array<string, string>  $environment  added to the environment of the command
     * @param  bool  $passStderr  false for a caller that shows the command's output itself: it is collected only, not copied to STDERR
     *
     * @throws VaultException when the envelope cannot even be started (e.g. a missing binary)
     */
    public function startAsync(string $env, array $environment = [], bool $passStderr = true): ?KeyCommand
    {
        if (array_key_exists($env, $this->resolved)) {
            return null;
        }

        $source = $this->promptingSource($env);

        if ($source === null) {
            return null;
        }

        return $source[0] === 'envelope' && $this->envelope !== null
            ? $this->envelope->start($env, $environment, $passStderr)
            : $this->launch($env, $source[1], $source[0], $environment, $passStderr);
    }

    /**
     * Takes the finished $command of startAsync(), validates its key like resolve() does and memoizes it. Nothing is memoized on failure.
     *
     * @throws VaultException (with detail() holding the stderr lines)
     */
    public function complete(string $env, KeyCommand $command): KeyPair
    {
        return $this->resolved[$env] = $this->verified($env, $command->output(withDetail: true), $command->source());
    }
}
