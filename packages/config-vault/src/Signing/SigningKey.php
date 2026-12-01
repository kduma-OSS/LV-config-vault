<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

use KDuma\ConfigVault\VaultException;

/** An Ed25519 signing key, held as its 32-byte seed. */
final readonly class SigningKey
{
    public const int SEED_BYTES = SODIUM_CRYPTO_SIGN_SEEDBYTES;

    private string $keyPair;

    private function __construct(#[\SensitiveParameter] private string $seed)
    {
        $this->keyPair = sodium_crypto_sign_seed_keypair($seed);
    }

    public static function generate(): self
    {
        return new self(random_bytes(self::SEED_BYTES));
    }

    /** @param  string  $base64  base64 of exactly 32 bytes (surrounding whitespace is ignored) */
    public static function fromSeed(#[\SensitiveParameter] string $base64): self
    {
        $seed = self::decodeBase64($base64, self::SEED_BYTES)
            ?? throw VaultException::invalidKey(sprintf('expected base64 of %d bytes', self::SEED_BYTES), 'the signing key');

        return new self($seed);
    }

    /** The seed as base64. The only way out of this object; never print or log it. */
    public function seed(): string
    {
        return base64_encode($this->seed);
    }

    public function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey($this->keyPair));
    }

    public function keyId(): string
    {
        return self::keyIdOf($this->publicKey());
    }

    /** First 8 hex characters of sha256 of the raw public key. Display and lookup only: verification never trusts it. */
    public static function keyIdOf(string $base64Public): string
    {
        $raw = self::decodeBase64($base64Public, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)
            ?? throw VaultException::invalidKey(sprintf('expected base64 of %d bytes', SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES), 'a signing public key');

        return substr(hash('sha256', $raw), 0, 8);
    }

    /** @return string base64 of the 64-byte detached signature */
    public function sign(string $message): string
    {
        return base64_encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($this->keyPair)));
    }

    /** Whether the base64 detached signature is valid for the message under the base64 public key (false for any malformed input). */
    public static function verify(string $message, string $base64Signature, string $base64Public): bool
    {
        $signature = self::decodeBase64($base64Signature, SODIUM_CRYPTO_SIGN_BYTES);
        $public = self::decodeBase64($base64Public, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);

        return $signature !== null && $public !== null && sodium_crypto_sign_verify_detached($signature, $message, $public);
    }

    /**
     * Strict, canonical base64 of exactly $length bytes (surrounding whitespace ignored), null otherwise.
     *
     * @internal
     */
    public static function decodeBase64(#[\SensitiveParameter] string $base64, int $length): ?string
    {
        $base64 = trim($base64);
        $raw = base64_decode($base64, true);

        return $raw !== false && strlen($raw) === $length && base64_encode($raw) === $base64 ? $raw : null;
    }

    /** @return array{keyId: string} the seed never shows up in dumps */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId()];
    }
}
