<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * Whose key is managed: the decryption key of an environment, or the signing key. It knows the file names of both, so the
 * code that wraps, lists and repairs a key for named recipients ({@see AccessManager}, {@see AgeEnvelope}) is the same.
 *
 * The label of the signing key is "signing.key": environment names cannot contain a dot, so it never collides with one.
 */
final readonly class KeyTarget
{
    public const string SIGNING = 'signing.key';

    private function __construct(
        private Vault $vault,
        public string $label,
    ) {}

    /** @throws VaultException on an invalid environment name (the signing key's label is not one) */
    public static function env(Vault $vault, string $env): self
    {
        if (! Vault::isValidName($env)) {
            throw VaultException::invalidName('environment', $env);
        }

        return new self($vault, $env);
    }

    public static function signing(Vault $vault): self
    {
        return new self($vault, self::SIGNING);
    }

    /** vault/{env}.decrypt.key.age, or vault/signing.key.age for the label of the signing key. */
    public static function envelopeFileFor(string $label): string
    {
        return $label === self::SIGNING ? 'signing.key.age' : $label.'.decrypt.key.age';
    }

    public function isSigning(): bool
    {
        return $this->label === self::SIGNING;
    }

    /** For messages: `environment "dev"` or `the signing key`. */
    public function displayName(): string
    {
        return $this->isSigning() ? 'the signing key' : sprintf('environment "%s"', $this->label);
    }

    /** What is wrapped for the recipients, for messages: `the private key of "dev"` or `the signing key`. */
    public function privateKeyName(): string
    {
        return $this->isSigning() ? 'the signing key' : sprintf('the private key of "%s"', $this->label);
    }

    /** Whether the key exists: the signing key as vault/signing.key or vault/signing.key.age, an environment's key pair as its public key. */
    public function exists(): bool
    {
        return $this->isSigning()
            ? is_file($this->plainKeyPath()) || is_file($this->envelopePath())
            : is_file($this->vault->publicKeyPath($this->label));
    }

    public function recipientsFile(): string
    {
        return $this->label.'.recipients.json';
    }

    public function recipientsPath(): string
    {
        return $this->vault->directory().'/'.$this->recipientsFile();
    }

    public function envelopeFile(): string
    {
        return self::envelopeFileFor($this->label);
    }

    public function envelopePath(): string
    {
        return $this->vault->directory().'/'.$this->envelopeFile();
    }

    /** The unwrapped private key file: {env}.decrypt.key, or signing.key. */
    public function plainKeyPath(): string
    {
        return $this->vault->directory().'/'.($this->isSigning() ? self::SIGNING : $this->label.'.decrypt.key');
    }

    /**
     * A fingerprint of every file that makes up the key (plain key, envelope, manifest, and the manifest signature or the public key),
     * absent files included. A command takes it when it prepares an operation and compares it under the {@see VaultLock}: a different
     * value means another process changed the key in between (a first run, a rotation), and nothing may be written over it.
     */
    public function state(): string
    {
        $files = [$this->plainKeyPath(), $this->envelopePath(), $this->recipientsPath(), $this->isSigning() ? RecipientsSignature::path($this) : $this->vault->publicKeyPath($this->label)];

        return hash('sha256', implode("\n", array_map(static fn (string $file): string => is_file($file) ? hash('sha256', (string) file_get_contents($file)) : '-', $files)));
    }

    /** The command that repairs an envelope that disagrees with its manifest. */
    public function syncHint(): string
    {
        return 'config-vault access sync '.$this->label;
    }
}
