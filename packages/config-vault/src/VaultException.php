<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Exception\InvalidFileException;

/**
 * Messages may contain key names and file paths, never values or key material.
 */
class VaultException extends \RuntimeException
{
    /** @var list<string> */
    private array $detail = [];

    /** Sanitized, redacted stderr lines of a failed key command (never part of getMessage()). @return list<string> */
    public function detail(): array
    {
        return $this->detail;
    }

    /**
     * @param  list<string>  $keys
     * @param  bool  $genericIgnored  VAULT_DECRYPTION_KEY is set, but belongs to another key pair
     * @param  string|null  $envelopeHint  see KeyResolver::envelopeHint(): vault/{env}.decrypt.key.age exists but cannot be read here
     */
    public static function missingKey(string $env, array $keys, bool $genericIgnored = false, ?string $envelopeHint = null): self
    {
        return new self(sprintf(
            'Vault: no decryption key for environment "%s", but these entries are encrypted: %s. '
            .'Set VAULT_DECRYPTION_KEY_%s, VAULT_DECRYPTION_KEY_COMMAND_%s or VAULT_DECRYPTION_KEY, '
            .'or create vault/%s.decrypt.key (or set VAULT_SKIP_ENCRYPTED=1 to load plain entries only).%s%s',
            $env,
            implode(', ', $keys),
            KeyResolver::variableSuffix($env),
            KeyResolver::variableSuffix($env),
            $env,
            $genericIgnored ? sprintf(' VAULT_DECRYPTION_KEY is set but does not match vault/%s.public.key.', $env) : '',
            $envelopeHint ?? '',
        ));
    }

    /** Re-wrapping needs the current private key; unlike missingKey() no encrypted entries are involved. */
    public static function missingKeyForRewrap(string $env, bool $genericIgnored = false, ?string $envelopeHint = null): self
    {
        $suffix = KeyResolver::variableSuffix($env);

        return new self(sprintf(
            'Vault: re-wrapping needs the current private key of environment "%s", but none was found. '
            .'Set VAULT_DECRYPTION_KEY_COMMAND_%s (e.g. "age -d -i <identity> vault/%s.decrypt.key.age"), VAULT_DECRYPTION_KEY_%s '
            .'or VAULT_DECRYPTION_KEY, or create vault/%s.decrypt.key.%s%s',
            $env,
            $suffix,
            $env,
            $suffix,
            $env,
            $genericIgnored ? sprintf(' VAULT_DECRYPTION_KEY is set but does not match vault/%s.public.key.', $env) : '',
            $envelopeHint ?? '',
        ));
    }

    /** The hint when the envelope exists but nothing here reads it (the application and `php artisan`: no envelope is ever set). */
    public static function envelopeSetupHint(string $env): string
    {
        return sprintf(
            ' vault/%s.decrypt.key.age exists, but only the standalone CLI (`config-vault`) reads it (with your age or YubiKey identity; set it up with `config-vault yubikey setup`). The application and `php artisan vault:*` need VAULT_DECRYPTION_KEY_%s, a key command (VAULT_DECRYPTION_KEY_COMMAND_%s), VAULT_DECRYPTION_KEY or vault/%s.decrypt.key.',
            $env,
            KeyResolver::variableSuffix($env),
            KeyResolver::variableSuffix($env),
            $env,
        );
    }

    public static function cannotDecrypt(string $name, string $env, string $reason): self
    {
        return new self(sprintf('Vault: cannot decrypt "%s" in environment "%s": %s.', $name, $env, $reason));
    }

    public static function unknownEnvironment(string $env): self
    {
        return new self(sprintf('Vault: unknown environment "%s" (neither vault/%s.env nor vault/%s.public.key exists).', $env, $env, $env));
    }

    public static function unknownVariant(string $env, string $variant): self
    {
        return new self(sprintf('Vault: VAULT_VARIANT is "%s", but vault/%s.%s.env does not exist.', $variant, $env, $variant));
    }

    public static function missingEnvironment(): self
    {
        return new self('Vault: APP_ENV is not set; the vault needs an explicit environment (APP_ENV or --env).');
    }

    public static function unencryptedCache(): self
    {
        return new self('Vault: refusing to cache config without secrets (VAULT_SKIP_ENCRYPTED is set); unset it first.');
    }

    public static function invalidFile(string $path, string $reason): self
    {
        return new self(sprintf('Vault: invalid file %s: %s', self::safeName($path), $reason));
    }

    /**
     * A file or entry name that came from the repository, safe for a terminal or a CI log: every byte outside
     * printable ASCII, and the characters < > and a backslash themselves, becomes \xNN (so ESC sequences and console tags like <fg=green> cannot act), cut at 80 characters.
     */
    public static function safeName(string $name): string
    {
        $safe = preg_replace_callback('/[^\x20-\x3B\x3D\x3F-\x5B\x5D-\x7E]/', static fn (array $m): string => sprintf('\\x%02X', ord($m[0])), $name) ?? '';

        return strlen($safe) > 80 ? substr($safe, 0, 80).'...' : $safe;
    }

    /** phpdotenv quotes the offending text ("... at [text]"), which may be a pasted secret: only its description is kept. */
    public static function dotenvSyntax(string $path, InvalidFileException $e): self
    {
        $reason = preg_replace('/\s*\[.*\]/s', '', $e->getMessage()) ?? '';
        $reason = trim(preg_replace('/\s+at\s*\.?\s*\z/', '', $reason) ?? '');

        return self::invalidFile($path, $reason === '' ? 'Failed to parse dotenv file.' : rtrim($reason, '.').'.');
    }

    public static function cannotListen(int $port, string $reason): self
    {
        return new self(sprintf('Vault: cannot listen on 127.0.0.1:%d (%s).', $port, $reason));
    }

    public static function missingPublicKey(string $env): self
    {
        return new self(sprintf(
            'Vault: public key for environment "%s" not found (vault/%s.public.key). Generate the key pair of the environment first.',
            $env,
            $env,
        ));
    }

    public static function invalidKey(string $reason, ?string $source = null): self
    {
        return new self($source !== null ? sprintf('Vault: %s is not a valid key (%s).', $source, $reason) : 'Vault: invalid key: '.$reason);
    }

    public static function writeFailed(string $cause, ?string $backup): self
    {
        return new self(sprintf(
            '%s Writing the vault files failed halfway, the vault may be inconsistent. Restore it with "git checkout -- vault/"%s.',
            $cause,
            $backup !== null ? sprintf(' and copy %s back over the private key it was made from', $backup) : '',
        ));
    }

    public static function invalidName(string $kind, string $name): self
    {
        return new self(sprintf('Vault: invalid %s name "%s".', $kind, self::safeName($name)));
    }

    /** @param  ?list<string>  $detail  sanitized stderr lines, available through detail() only */
    public static function keyCommandFailed(string $env, string $source, ?int $exitCode = null, ?string $reason = null, ?array $detail = null): self
    {
        return (new self(sprintf(
            'Vault: %s for environment "%s" failed%s%s.',
            $source,
            $env,
            $exitCode !== null ? sprintf(' (exit code %d)', $exitCode) : '',
            $reason !== null ? ': '.$reason : '',
        )))->withDetail($detail ?? []);
    }

    /**
     * Attaches sanitized stderr lines (available through detail() only).
     *
     * @internal for KeyCommand
     *
     * @param  list<string>  $lines
     */
    public function withDetail(array $lines): self
    {
        $this->detail = $lines;

        return $this;
    }

    /** Reading {env}.decrypt.key.age with the user's identities failed (no age binary, exit code, timeout, empty output). */
    public static function envelopeFailed(string $env, ?int $exitCode = null, ?string $reason = null): self
    {
        return new self(sprintf(
            'Vault: reading %s.decrypt.key.age with your age identities for environment "%s" failed%s%s.',
            $env,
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

    public static function invalidSignatureMode(): self
    {
        return new self('Vault: VAULT_SIGNATURE_MODE must be "off", "warn" or "enforce" (or unset).');
    }

    /** @param  string  $reason  what is wrong, never the value */
    public static function invalidTrustedKeys(string $reason): self
    {
        return new self('Vault: VAULT_SIGNING_PUBLIC_KEYS is invalid: '.$reason.' (expected comma-separated base64 of 32-byte Ed25519 public keys).');
    }

    public static function noTrustedKeys(): self
    {
        return new self('Vault: no trusted signing keys: VAULT_SIGNING_PUBLIC_KEYS is empty or invalid, so no signature can be verified. Set it in the real environment (comma-separated base64 public keys; `config-vault keys signing.key --public` prints one).');
    }

    public static function signatureRejected(Signing\VerificationResult $result): self
    {
        return new self('Vault: signature check failed (VAULT_SIGNATURE_MODE=enforce): '.preg_replace('/^Vault: /', '', $result->message));
    }

    /** The manifest differs from the one the caller reviewed, so nothing was signed. */
    public static function manifestChanged(string $env): self
    {
        return new self(sprintf('Vault: environment "%s" changed since it was reviewed; nothing was signed. Review the changes and try again.', $env));
    }

    public static function signingFailed(string $reason): self
    {
        return new self('Vault: signing failed: '.$reason);
    }
}
