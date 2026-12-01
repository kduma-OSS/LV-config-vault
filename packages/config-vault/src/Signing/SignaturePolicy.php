<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * VAULT_SIGNATURE_MODE and VAULT_SIGNING_PUBLIC_KEYS from the real environment, and what to do about a signature.
 * Both are read raw, so a reader that turns "true" or "null" into PHP values cannot make the mode silently Off.
 */
final readonly class SignaturePolicy
{
    public const string MODE_VARIABLE = 'VAULT_SIGNATURE_MODE';

    public const string KEYS_VARIABLE = 'VAULT_SIGNING_PUBLIC_KEYS';

    /** @param  \Closure(string): mixed  $read  the raw value of an environment variable, null when unset */
    public function __construct(private Vault $vault, private \Closure $read) {}

    /**
     * The same policy (same reader, so the same mode, trust anchor and any custom binding) over another vault, e.g. the
     * frozen snapshot that is verified and then loaded.
     */
    public function withVault(Vault $vault): self
    {
        return new self($vault, $this->read);
    }

    /** @throws VaultException on an invalid value */
    public function mode(): SignatureMode
    {
        return SignatureMode::fromRaw(($this->read)(self::MODE_VARIABLE));
    }

    /** @throws VaultException on an invalid value */
    public function trusted(): TrustedKeys
    {
        $raw = ($this->read)(self::KEYS_VARIABLE);

        if ($raw !== null && ! is_string($raw)) {
            throw VaultException::invalidTrustedKeys('it is not a string');
        }

        return TrustedKeys::fromString($raw);
    }

    /**
     * Applies the mode before the vault is loaded. Off reads no vault file and returns null.
     *
     * @param  ?\Closure(string): void  $warn  receives the message in Warn mode
     * @return ?VerificationResult null when Off, otherwise the result (Enforce returns only a Valid one)
     *
     * @throws VaultException Enforce: no usable anchor or no Valid signature; any mode: an invalid mode value
     */
    public function check(string $env, ?\Closure $warn = null): ?VerificationResult
    {
        $mode = $this->mode();

        if ($mode === SignatureMode::Off) {
            return null;
        }

        try {
            $trusted = $this->trusted();
            $problem = $trusted->isEmpty() ? self::KEYS_VARIABLE.' is empty' : null;
        } catch (VaultException) {
            $trusted = TrustedKeys::fromString(null);
            $problem = self::KEYS_VARIABLE.' is invalid';
        }

        if ($problem !== null) {
            if ($mode === SignatureMode::Enforce) {
                throw VaultException::noTrustedKeys();
            }

            $result = new VerificationResult($env, SignatureStatus::Untrusted, null, sprintf('Vault: the signature of environment "%s" is not checked: %s (VAULT_SIGNATURE_MODE=warn).', $env, $problem));
        } else {
            $result = (new ManifestVerifier($this->vault))->verify($env, $trusted);
        }

        if ($result->valid()) {
            return $result;
        }

        if ($mode === SignatureMode::Enforce) {
            throw VaultException::signatureRejected($result);
        }

        if ($warn !== null) {
            $warn($result->message);
        }

        return $result;
    }

    /**
     * Verifies regardless of the mode (vault:verify).
     *
     * @param  ?TrustedKeys  $override  keys to trust instead of the environment's, when not empty
     *
     * @throws VaultException when there is nothing to trust
     */
    public function verify(string $env, ?TrustedKeys $override = null): VerificationResult
    {
        $trusted = $override !== null && ! $override->isEmpty() ? $override : $this->trusted();

        if ($trusted->isEmpty()) {
            throw VaultException::noTrustedKeys();
        }

        return (new ManifestVerifier($this->vault))->verify($env, $trusted);
    }
}
