<?php

declare(strict_types=1);

namespace Support\Vault;

/**
 * Messages may contain key names and file paths, never values or key material.
 */
final class VaultException extends \RuntimeException
{
    /**
     * @param  list<string>  $keys
     */
    public static function missingKey(string $env, array $keys): self
    {
        return new self(sprintf(
            'Vault: no decryption key for environment "%s", but these entries are encrypted: %s. '
            .'Set VAULT_DECRYPTION_KEY_%s, VAULT_DECRYPTION_KEY_COMMAND_%s or VAULT_DECRYPTION_KEY, '
            .'or create vault/%s.decrypt.key (or set VAULT_SKIP_ENCRYPTED=1 to load plain entries only).',
            $env,
            implode(', ', $keys),
            KeyResolver::variableSuffix($env),
            KeyResolver::variableSuffix($env),
            $env,
        ));
    }

    public static function cannotDecrypt(string $name, string $env): self
    {
        return new self(sprintf(
            'Vault: cannot decrypt "%s" in environment "%s" (wrong key, corrupted value, or copied from another key or environment).',
            $name,
            $env,
        ));
    }

    public static function invalidFile(string $path, string $reason): self
    {
        return new self(sprintf('Vault: invalid file %s: %s', $path, $reason));
    }

    public static function missingPublicKey(string $env): self
    {
        return new self(sprintf(
            'Vault: public key for environment "%s" not found (vault/%s.public.key). Generate it with vault:keys.',
            $env,
            $env,
        ));
    }

    public static function invalidKey(string $reason, ?string $source = null): self
    {
        return new self($source !== null ? sprintf('Vault: %s is not a valid key (%s).', $source, $reason) : 'Vault: invalid key: '.$reason);
    }

    /**
     * @param  list<string>  $staged  temporary files that were not put in place
     */
    public static function commitFailed(array $staged, ?string $backup): self
    {
        return new self(sprintf(
            'Vault: writing the key files failed halfway; the vault may be inconsistent. Not renamed, kept for recovery: %s.%s Do not delete them before the vault works again.',
            implode(', ', $staged),
            $backup !== null ? ' Backup of the old private key: '.$backup.'.' : '',
        ));
    }

    public static function locked(): self
    {
        return new self('Vault: another vault command is running (vault/.lock is held); try again in a moment.');
    }

    public static function invalidEncryptedValue(string $reason): self
    {
        return new self('Vault: invalid encrypted value: '.$reason);
    }

    public static function invalidName(string $kind, string $name): self
    {
        return new self(sprintf('Vault: invalid %s name "%s".', $kind, $name));
    }

    public static function keyCommandFailed(string $env, string $source, ?int $exitCode = null, ?string $reason = null): self
    {
        return new self(sprintf(
            'Vault: %s for environment "%s" failed%s%s.',
            $source,
            $env,
            $exitCode !== null ? sprintf(' (exit code %d)', $exitCode) : '',
            $reason !== null ? ': '.$reason : '',
        ));
    }

    public static function keyMismatch(string $env, string $source): self
    {
        return new self(sprintf(
            'Vault: the decryption key from %s does not match vault/%s.public.key (wrong environment key?).',
            $source,
            $env,
        ));
    }
}
