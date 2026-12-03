<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\KeyCommand;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\VaultException;

/**
 * Finds the signing key (the seed of the Ed25519 key that signs vault/{env}.sig), first match wins:
 *
 *  1. VAULT_SIGNING_KEY            the seed, base64 of 32 bytes
 *  2. VAULT_SIGNING_KEY_COMMAND    a command that prints it (run in the project directory; may ask for a PIN or a touch)
 *  3. vault/signing.key            gitignored, mode 0600
 *  4. vault/signing.key.age        wrapped with age for the user's identities (may ask for a PIN or a touch)
 *
 * Only the CLI has this: the application and the CI never hold the signing key. The seed is never printed or logged;
 * the stderr of a key command goes through {@see KeyCommand}, which redacts anything that looks like key material.
 * Memoized until {@see self::forget()}.
 */
final class SigningKeyResolver
{
    public const string KEY_VARIABLE = 'VAULT_SIGNING_KEY';

    public const string COMMAND_VARIABLE = 'VAULT_SIGNING_KEY_COMMAND';

    /** @var \Closure(string): (string|null) */
    private readonly \Closure $envReader;

    private ?SigningKey $key = null;

    private ?SigningKey $stored = null;

    /** fingerprint() of the key files taken just before they were read for $stored */
    private ?string $storedFingerprint = null;

    /** why the stored envelope could not be compared with a plain vault/signing.key next to it; null when it was (or there was nothing to compare) */
    private ?string $unconfirmed = null;

    /**
     * @param  ?callable(string): (string|null)  $envReader  the raw value of an environment variable (default: the process environment)
     */
    public function __construct(
        private readonly string $vaultDirectory,
        private readonly ?AgeEnvelope $envelope = null,
        ?callable $envReader = null,
        private readonly int $commandTimeout = 120,
    ) {
        $this->envReader = $envReader !== null
            ? \Closure::fromCallable($envReader)
            : KeyResolver::processEnvironment(...);
    }

    /** The error for "there is no signing key to use": the sources, and why the envelope cannot be read when it exists. */
    public static function missingKey(?string $envelopeHint = null): VaultException
    {
        return new VaultException(implode("\n", array_filter([
            'Vault: there is no signing key. It is looked up in this order:',
            '  1. VAULT_SIGNING_KEY',
            '  2. VAULT_SIGNING_KEY_COMMAND',
            '  3. vault/signing.key',
            '  4. vault/signing.key.age (read with your age identities)',
            $envelopeHint !== null ? 'Vault:'.$envelopeHint : null,
            'Create one with `config-vault keys signing.key` (add --wrap-age=<recipient> to keep it only encrypted).',
        ])));
    }

    /** True when some source exists (an envelope only when it can be tried here). Runs nothing and never prompts. */
    public function available(): bool
    {
        return $this->key !== null
            || $this->read(self::KEY_VARIABLE) !== null
            || $this->read(self::COMMAND_VARIABLE) !== null
            || $this->fileContent() !== ''
            || $this->envelopeUsable();
    }

    /** The variable that takes precedence over the stored key (VAULT_SIGNING_KEY, then VAULT_SIGNING_KEY_COMMAND), null when neither is set. Runs nothing. */
    public function overrideVariable(): ?string
    {
        return match (true) {
            $this->read(self::KEY_VARIABLE) !== null => self::KEY_VARIABLE,
            $this->read(self::COMMAND_VARIABLE) !== null => self::COMMAND_VARIABLE,
            default => null,
        };
    }

    /** Key id of the key in VAULT_SIGNING_KEY; null when it is not set, not a key, or comes from a command (which may prompt: never run here). */
    public function overrideKeyId(): ?string
    {
        $seed = $this->read(self::KEY_VARIABLE);

        try {
            return $seed !== null ? $this->parse($seed, self::KEY_VARIABLE)->keyId() : null;
        } catch (VaultException) {
            return null;
        }
    }

    /** Key id of the plain vault/signing.key, null when it does not exist or is not a key. Never prompts. */
    public function plainKeyId(): ?string
    {
        $content = $this->fileContent();

        try {
            return $content !== '' ? $this->parse($content, KeyTarget::SIGNING)->keyId() : null;
        } catch (VaultException) {
            return null;
        }
    }

    /**
     * For the "no signing key" message: why vault/signing.key.age cannot be used, null when there is no envelope or it can be used.
     */
    public function envelopeHint(): ?string
    {
        if ($this->envelope === null || ! $this->envelope->exists(KeyTarget::SIGNING)) {
            return null;
        }

        return $this->envelope->usable(KeyTarget::SIGNING) ? null : $this->envelope->setupHint(KeyTarget::SIGNING);
    }

    /**
     * @return ?SigningKey null when no source exists
     *
     * @throws VaultException when the source fails or holds something that is not a signing key
     */
    public function resolve(): ?SigningKey
    {
        return $this->key ??= $this->find();
    }

    /**
     * The key that is committed or kept in the vault directory, and nothing else: vault/signing.key.age (decrypted through the
     * envelope) when it exists, otherwise vault/signing.key. VAULT_SIGNING_KEY and VAULT_SIGNING_KEY_COMMAND are never consulted:
     * a re-wrap must keep the key it was asked to re-wrap, not replace it with whatever the environment holds. When both files
     * exist and hold different keys, nothing is returned but an error. Memoized separately from {@see self::resolve()}.
     *
     * @return ?SigningKey null when there is no stored key (or the envelope cannot be read here and there is no plain file)
     *
     * @throws VaultException when a source fails, is not a signing key, or the two files disagree
     */
    public function resolveStored(): ?SigningKey
    {
        return $this->stored ??= $this->findStored();
    }

    /**
     * Like {@see self::resolveStored()}, for a caller that is about to overwrite vault/signing.key.age: when a plain vault/signing.key
     * exists next to the envelope, the envelope must have been read and found to hold the same key. Otherwise the plain copy
     * (possibly a stale one) would silently replace the key inside the envelope.
     *
     * @throws VaultException when the two copies cannot be confirmed to be one key, or as resolveStored()
     */
    public function resolveStoredForOverwrite(): ?SigningKey
    {
        $key = $this->resolveStored();

        if ($this->unconfirmed !== null) {
            throw new VaultException($this->unconfirmed);
        }

        return $key;
    }

    /** What the key files looked like when {@see self::resolveStored()} read them (null: not read yet); compare with {@see self::fingerprint()}. */
    public function storedFingerprint(): ?string
    {
        return $this->storedFingerprint;
    }

    /** A fingerprint of vault/signing.key and vault/signing.key.age (absent files included). */
    public static function fingerprint(string $vaultDirectory): string
    {
        return hash('sha256', implode("\n", array_map(
            static fn (string $name): string => is_file($vaultDirectory.'/'.$name) ? hash('sha256', (string) file_get_contents($vaultDirectory.'/'.$name)) : '-',
            [KeyTarget::SIGNING, KeyTarget::envelopeFileFor(KeyTarget::SIGNING)],
        )));
    }

    /** The error for "there is no stored signing key to re-wrap". */
    public static function missingStoredKey(?string $envelopeHint = null): VaultException
    {
        return new VaultException(implode("\n", array_filter([
            'Vault: there is no stored signing key to re-wrap (vault/signing.key.age or vault/signing.key).',
            'Vault: a re-wrap never takes the key from VAULT_SIGNING_KEY or VAULT_SIGNING_KEY_COMMAND, so that it cannot swap the key inside the envelope.',
            $envelopeHint !== null ? 'Vault:'.$envelopeHint : null,
        ])));
    }

    private function findStored(): ?SigningKey
    {
        $this->storedFingerprint = self::fingerprint($this->vaultDirectory); // before the files are read: a change in between is detected, never missed
        $this->unconfirmed = null;
        $content = $this->fileContent();
        $plain = $content !== '' ? $this->parse($content, 'vault/'.KeyTarget::SIGNING) : null;
        $wrapped = null;

        if ($this->envelopeUsable() && $this->envelope !== null) {
            $wrapped = $this->parse($this->envelope->decrypt(KeyTarget::SIGNING), 'vault/'.KeyTarget::envelopeFileFor(KeyTarget::SIGNING));
        }

        if ($plain !== null && $wrapped !== null && $plain->publicKey() !== $wrapped->publicKey()) {
            throw new VaultException(sprintf('Vault: vault/signing.key (key id %s) and vault/signing.key.age (key id %s) hold different signing keys; refusing to re-wrap either. Delete the stale one (usually the plain file) and try again.', $plain->keyId(), $wrapped->keyId()));
        }

        if ($plain !== null && $wrapped === null && is_file($this->vaultDirectory.'/'.KeyTarget::envelopeFileFor(KeyTarget::SIGNING))) {
            $this->unconfirmed = 'Vault: vault/signing.key.age exists next to vault/signing.key but cannot be read here, so it is not known that they hold the same key; re-wrapping would overwrite the key in the envelope with the plain copy. Set up an age identity that can read the envelope (`config-vault yubikey setup`, or add it to identities.txt) and retry, or delete one of the two copies deliberately (the stale one) if you know which it is.';
        }

        return $wrapped ?? $plain;
    }

    /** True when resolveStored() would read the envelope now (a PIN or touch may be asked). */
    public function needsStoredUnlock(): bool
    {
        return $this->stored === null && $this->envelopeUsable();
    }

    public function isResolved(): bool
    {
        return $this->key !== null;
    }

    /** Drops the memoized key; the next resolve() looks it up again (a key command runs again). */
    public function forget(): void
    {
        $this->key = null;
        $this->stored = null;
        $this->storedFingerprint = null;
        $this->unconfirmed = null;
    }

    /**
     * Which prompting source resolve() would use: 'command' for VAULT_SIGNING_KEY_COMMAND, 'envelope' for vault/signing.key.age,
     * null when the key comes from a source that never prompts (or from none). Describes the configuration only and ignores a
     * memoized key (see {@see self::needsUnlock()}); nothing is run.
     *
     * @return 'command'|'envelope'|null
     */
    public function promptsThrough(): ?string
    {
        if ($this->read(self::KEY_VARIABLE) !== null) {
            return null;
        }

        if ($this->read(self::COMMAND_VARIABLE) !== null) {
            return 'command';
        }

        if ($this->fileContent() !== '') {
            return null;
        }

        return $this->envelopeUsable() ? 'envelope' : null;
    }

    /** True when resolve() would run a key command or read the envelope (a PIN or touch may be asked). */
    public function mayPrompt(): bool
    {
        return $this->promptsThrough() !== null;
    }

    /** True when the key is not memoized and the next resolve() would prompt. */
    public function needsUnlock(): bool
    {
        return $this->key === null && $this->mayPrompt();
    }

    /**
     * Starts what resolve() would run (the key command, else the envelope) without waiting for it (finish with {@see self::complete()}).
     * Null when nothing would prompt: the key is memoized already or comes from somewhere else.
     *
     * @param  array<string, string>  $environment  added to the environment of the command
     * @param  bool  $passStderr  false for a caller that shows the command's output itself: it is collected only, not copied to STDERR
     *
     * @throws VaultException when the envelope cannot even be started (e.g. a missing binary)
     */
    public function startAsync(array $environment = [], bool $passStderr = true): ?KeyCommand
    {
        if ($this->key !== null) {
            return null;
        }

        return match ($this->promptsThrough()) {
            'command' => $this->launch((string) $this->read(self::COMMAND_VARIABLE), $environment, $passStderr),
            'envelope' => $this->envelope?->start(KeyTarget::SIGNING, $environment, $passStderr),
            default => null,
        };
    }

    /**
     * Takes the finished $command of startAsync(), validates its output and memoizes the key. Nothing is memoized on failure.
     *
     * @throws VaultException (with detail() holding the redacted stderr lines)
     */
    public function complete(KeyCommand $command): SigningKey
    {
        return $this->key = $this->parse($command->output(withDetail: true), $command->source());
    }

    private function find(): ?SigningKey
    {
        $seed = $this->read(self::KEY_VARIABLE);

        if ($seed !== null) {
            return $this->parse($seed, self::KEY_VARIABLE);
        }

        $command = $this->read(self::COMMAND_VARIABLE);

        if ($command !== null) {
            $process = $this->launch($command);
            $process->wait();

            return $this->parse($process->output(), self::COMMAND_VARIABLE);
        }

        $content = $this->fileContent();

        if ($content !== '') {
            return $this->parse($content, 'vault/'.KeyTarget::SIGNING);
        }

        if ($this->envelopeUsable() && $this->envelope !== null) {
            return $this->parse($this->envelope->decrypt(KeyTarget::SIGNING), 'vault/'.KeyTarget::envelopeFileFor(KeyTarget::SIGNING));
        }

        return null;
    }

    private function parse(#[\SensitiveParameter] string $seed, string $source): SigningKey
    {
        try {
            return SigningKey::fromSeed($seed);
        } catch (VaultException) {
            throw VaultException::invalidKey(sprintf('the signing key, expected base64 of %d bytes', SigningKey::SEED_BYTES), $source); // never the value
        }
    }

    /** @param  array<string, string>  $environment */
    private function launch(string $command, array $environment = [], bool $passStderr = true): KeyCommand
    {
        return KeyCommand::start(
            KeyTarget::SIGNING,
            $command,
            self::COMMAND_VARIABLE,
            dirname($this->vaultDirectory),
            $this->commandTimeout,
            $environment,
            $passStderr,
            failure: static fn (?int $exitCode, ?string $reason): VaultException => new VaultException(sprintf(
                'Vault: %s (the command that prints the signing key) failed%s%s.',
                self::COMMAND_VARIABLE,
                $exitCode !== null ? sprintf(' (exit code %d)', $exitCode) : '',
                $reason !== null ? ': '.$reason : '',
            )),
        );
    }

    private function envelopeUsable(): bool
    {
        return $this->envelope?->usable(KeyTarget::SIGNING) ?? false;
    }

    private function fileContent(): string
    {
        $file = $this->vaultDirectory.'/'.KeyTarget::SIGNING;

        return is_file($file) ? trim((string) file_get_contents($file)) : '';
    }

    private function read(string $name): ?string
    {
        $value = trim(($this->envReader)($name) ?? '');

        return $value !== '' ? $value : null;
    }
}
