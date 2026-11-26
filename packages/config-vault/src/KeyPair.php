<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault;

final readonly class KeyPair
{
    public const string PREFIX = 'vault:v1:';

    /**
     * vault:v1:<kid>:<fp>:<base64>, kid = first 8 hex characters of sha256(raw public key),
     * fp = value fingerprint, see fingerprint().
     */
    private const string FORMAT = '/^vault:v1:([0-9a-f]{8}):([0-9a-f]{8}):([A-Za-z0-9+\/]+={0,2})\z/';

    private function __construct(
        private string $rawSecret,
        private string $rawPublic,
    ) {}

    public static function generate(): self
    {
        $pair = sodium_crypto_box_keypair();

        return new self(
            sodium_crypto_box_secretkey($pair),
            sodium_crypto_box_publickey($pair),
        );
    }

    public static function fromSecretKey(#[\SensitiveParameter] string $base64Secret): self
    {
        $secret = self::decodeKey($base64Secret, SODIUM_CRYPTO_BOX_SECRETKEYBYTES);

        return new self($secret, sodium_crypto_box_publickey_from_secretkey($secret));
    }

    public function publicKey(): string
    {
        return base64_encode($this->rawPublic);
    }

    public function secretKey(): string
    {
        return base64_encode($this->rawSecret);
    }

    /** Identifies a public key, so a ciphertext of another key is recognised before decrypting. */
    public static function keyId(string $base64PublicKey): string
    {
        return self::hashKey(self::decodeKey($base64PublicKey, SODIUM_CRYPTO_BOX_PUBLICKEYBYTES));
    }

    /** The key id of a ciphertext, null when it is not in the expected format. */
    public static function ciphertextKeyId(string $encrypted): ?string
    {
        return preg_match(self::FORMAT, $encrypted, $m) === 1 ? $m[1] : null;
    }

    /** The fingerprint of a ciphertext, null when it is not in the expected format. */
    public static function ciphertextFingerprint(string $encrypted): ?string
    {
        return preg_match(self::FORMAT, $encrypted, $m) === 1 ? $m[2] : null;
    }

    /**
     * First 8 hex characters of an unkeyed sha256 of the value, the same in every environment and for plain values.
     * Lets anyone compare values without a key; it also lets anyone with the file guess low-entropy secrets offline.
     */
    public static function fingerprint(#[\SensitiveParameter] string $plaintext): string
    {
        return substr(hash('sha256', "config-vault:fp:v1\0".$plaintext), 0, 8);
    }

    /**
     * The sealed payload is "{env}\0{name}\0{value}", so a ciphertext cannot be moved to another key or environment.
     * The variant is not part of it: a value may move between {env}.env and {env}.{variant}.env.
     */
    public static function seal(string $env, string $name, #[\SensitiveParameter] string $plaintext, string $base64PublicKey): string
    {
        $public = self::decodeKey($base64PublicKey, SODIUM_CRYPTO_BOX_PUBLICKEYBYTES);

        return self::PREFIX.self::hashKey($public).':'.self::fingerprint($plaintext).':'.base64_encode(sodium_crypto_box_seal($env."\0".$name."\0".$plaintext, $public));
    }

    public function open(string $env, string $name, #[\SensitiveParameter] string $encrypted): string
    {
        $fail = static fn (string $reason): VaultException => VaultException::cannotDecrypt($name, $env, $reason);
        $current = self::hashKey($this->rawPublic);

        if (preg_match(self::FORMAT, $encrypted, $m) !== 1) {
            throw $fail('not in the vault:v1:<kid>:<fp>:<base64> format');
        }

        if ($m[1] !== $current) {
            throw $fail(sprintf('encrypted with a different key (kid %s, current %s) — re-encrypt with vault:set or rotate', $m[1], $current));
        }

        $plain = sodium_crypto_box_seal_open(
            (string) base64_decode($m[3], true),
            sodium_crypto_box_keypair_from_secretkey_and_publickey($this->rawSecret, $this->rawPublic),
        );

        if ($plain === false) {
            throw $fail('wrong key or tampered payload');
        }

        $parts = explode("\0", $plain, 3);

        if (count($parts) !== 3 || $parts[0] !== $env || $parts[1] !== $name) {
            throw $fail('bound to a different environment or key name');
        }

        if (! hash_equals(self::fingerprint($parts[2]), $m[2])) {
            throw $fail('the fingerprint does not match the decrypted value (tampered)');
        }

        return $parts[2];
    }

    private static function hashKey(string $rawPublic): string
    {
        return substr(hash('sha256', $rawPublic), 0, 8);
    }

    private static function decodeKey(#[\SensitiveParameter] string $base64, int $length): string
    {
        $raw = base64_decode(trim($base64), true);

        if ($raw === false || strlen($raw) !== $length) {
            throw VaultException::invalidKey(sprintf('expected base64 of %d bytes', $length));
        }

        return $raw;
    }
}
