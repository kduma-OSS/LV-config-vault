<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/** Checks vault/{env}.sig against the current files of the environment, in pure PHP (libsodium). */
final readonly class ManifestVerifier
{
    public function __construct(private Vault $vault) {}

    public function verify(string $env, TrustedKeys $trusted): VerificationResult
    {
        $result = fn (SignatureStatus $status, string $message, ?string $by = null): VerificationResult => new VerificationResult($env, $status, $by, 'Vault: '.$message);

        try {
            $file = $this->signatureFile($env);
        } catch (VaultException $e) {
            return $result(SignatureStatus::Invalid, sprintf('the signature of environment "%s" is malformed: %s', $env, preg_replace('/^Vault: /', '', $e->getMessage())));
        }

        if ($file === null) {
            return $result(SignatureStatus::Missing, sprintf('environment "%s" is not signed (no vault/%s.sig); run `config-vault sign %s`.', $env, $env, $env));
        }

        try {
            $message = Manifest::build($this->vault, $env);
        } catch (VaultException $e) {
            return $result(SignatureStatus::Invalid, sprintf('environment "%s" cannot be read for verification: %s', $env, preg_replace('/^Vault: /', '', $e->getMessage())));
        }

        // The kid is a hint for people only: every signature is tried under every trusted key, so a junk entry
        // that claims a trusted kid cannot hide a good one.
        foreach ($file->signatures() as $signature) {
            foreach ($trusted->keys() as $key) {
                if (SigningKey::verify($message, $signature['signature'], $key)) {
                    return $result(SignatureStatus::Valid, sprintf('environment "%s" is signed by %s.', $env, SigningKey::keyIdOf($key)), SigningKey::keyIdOf($key));
                }
            }
        }

        if (! hash_equals(Manifest::sha256($message), $file->manifestSha256())) {
            return $result(SignatureStatus::Stale, sprintf('environment "%s" changed after it was signed; review the changes and run `config-vault sign %s`.', $env, $env));
        }

        $trustedIds = $trusted->keyIds();

        if (! array_any($file->signatures(), static fn (array $signature): bool => in_array($signature['kid'], $trustedIds, true))) {
            return $result(SignatureStatus::Untrusted, sprintf(
                'environment "%s" is signed by %s, none of which is trusted; add the public key to VAULT_SIGNING_PUBLIC_KEYS (trusted: %s).',
                $env,
                implode(', ', array_map(static fn (array $signature): string => $signature['kid'], $file->signatures())),
                $trustedIds === [] ? 'none' : implode(', ', $trustedIds),
            ));
        }

        return $result(SignatureStatus::Invalid, sprintf('environment "%s" has a signature by a trusted key id, but it does not verify (corrupted or forged); run `config-vault sign %s`.', $env, $env));
    }

    /**
     * Trust-free state from the files alone, for notes and hints: Missing (no file), Unreadable (a file or layer cannot
     * be read or parsed), InStep (the recorded manifest_sha256 equals the current one) or OutOfStep. InStep is
     * UNVERIFIED: anyone can write that hash, so it never means "signed"; only verify() says that.
     */
    public function hint(string $env): ManifestHint
    {
        try {
            $file = $this->signatureFile($env);

            if ($file === null) {
                return ManifestHint::Missing;
            }

            return hash_equals(Manifest::sha256(Manifest::build($this->vault, $env)), $file->manifestSha256()) ? ManifestHint::InStep : ManifestHint::OutOfStep;
        } catch (VaultException) {
            return ManifestHint::Unreadable;
        }
    }

    /** The .sig from the same source as the manifest (the snapshot of a frozen vault), so both describe one version. */
    private function signatureFile(string $env): ?SignatureFile
    {
        $path = $this->vault->signaturePath($env);
        $content = $this->vault->readFile($path);

        return $content === null ? null : SignatureFile::parse($content, basename($path));
    }
}
