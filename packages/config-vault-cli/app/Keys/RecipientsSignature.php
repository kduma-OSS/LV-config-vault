<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\AtomicFile;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;

/**
 * Authenticates vault/signing.key.recipients.json with the signing key itself. The manifest is an unsigned repository file
 * and decides who an age re-wrap encrypts the signing key for, so whoever changes it (a merge, a compromised branch) could make
 * the next re-wrap hand the key to someone else. Every write of the manifest by `access`/`keys` happens while the re-wrapper
 * holds the seed, so it also writes vault/signing.key.recipients.signature: a detached Ed25519 signature (base64) over
 * "config-vault-signing-recipients\0v1\0" and the manifest with CRLF normalised to LF. The next re-wrap checks it with the
 * public key of the stored signing key before it trusts the list.
 *
 * The file is not called *.sig on purpose: core's check() reads every vault/*.sig as vault/{env}.sig and would flag this name.
 */
final readonly class RecipientsSignature
{
    public const string FILE = 'signing.key.recipients.signature';

    public const string DOMAIN = "config-vault-signing-recipients\0v1\0";

    public const string VALID = 'valid';

    public const string MISSING = 'missing';

    public const string INVALID = 'invalid';

    public static function path(KeyTarget $target): string
    {
        return dirname($target->recipientsPath()).'/'.self::FILE;
    }

    public static function message(string $manifestContent): string
    {
        return self::DOMAIN.str_replace("\r\n", "\n", $manifestContent);
    }

    public static function sign(SigningKey $key, string $manifestContent): string
    {
        return $key->sign(self::message($manifestContent))."\n";
    }

    /** Stages the signature next to the manifest (the caller commits it). */
    public static function stage(KeyTarget $target, SigningKey $key, string $manifestContent): string
    {
        return AtomicFile::stage(self::path($target), self::sign($key, $manifestContent), 0644);
    }

    /**
     * Whether the manifest of the target as it is on disk is signed by $key.
     *
     * @return 'valid'|'missing'|'invalid'
     */
    public static function status(KeyTarget $target, SigningKey $key): string
    {
        $manifest = $target->recipientsPath();
        $path = self::path($target);

        if (! is_file($path)) {
            return self::MISSING;
        }

        $signature = trim((string) file_get_contents($path));

        return SigningKey::verify(self::message((string) file_get_contents($manifest)), $signature, $key->publicKey()) ? self::VALID : self::INVALID;
    }

    /**
     * The problem to report when the local trust anchor (VAULT_SIGNING_PUBLIC_KEYS) does not vouch for the manifest; null when it does
     * (or there is no manifest). Needs no private key.
     */
    public static function anchorProblem(KeyTarget $target, TrustedKeys $trusted): ?string
    {
        if (! is_file($target->recipientsPath())) {
            return null;
        }

        $path = self::path($target);

        if (! is_file($path)) {
            return sprintf('vault/%s is missing: nothing proves that vault/%s was written by the holder of a trusted signing key. Review every recipient, then re-wrap with `config-vault access sync signing.key`.', self::FILE, $target->recipientsFile());
        }

        $message = self::message((string) file_get_contents($target->recipientsPath()));
        $signature = trim((string) file_get_contents($path));

        foreach ($trusted->keys() as $public) {
            if (SigningKey::verify($message, $signature, $public)) {
                return null;
            }
        }

        return sprintf('vault/%s does not verify against VAULT_SIGNING_PUBLIC_KEYS: vault/%s was changed by someone without the signing key. Review every recipient.', self::FILE, $target->recipientsFile());
    }
}
