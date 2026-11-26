<?php

declare(strict_types=1);

namespace Support\Vault;

final readonly class KeyPair
{
    public const string PREFIX = 'vault:v1:';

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

    /**
     * The sealed payload is "{env}\0{name}\0{value}", so a ciphertext cannot be moved to another key or environment.
     * The variant is not part of it: a value may move between {env}.env and {env}.{variant}.env.
     */
    public static function seal(string $env, string $name, #[\SensitiveParameter] string $plaintext, string $base64PublicKey): string
    {
        $public = self::decodeKey($base64PublicKey, SODIUM_CRYPTO_BOX_PUBLICKEYBYTES);

        return self::PREFIX.base64_encode(sodium_crypto_box_seal($env."\0".$name."\0".$plaintext, $public));
    }

    public function open(string $env, string $name, #[\SensitiveParameter] string $encrypted): string
    {
        if (! str_starts_with($encrypted, self::PREFIX)) {
            throw VaultException::invalidEncryptedValue('missing or unsupported "vault:v1:" prefix');
        }

        $cipher = base64_decode(substr($encrypted, strlen(self::PREFIX)), true);

        if ($cipher === false || $cipher === '') {
            throw VaultException::invalidEncryptedValue('payload is not valid base64');
        }

        $plain = sodium_crypto_box_seal_open(
            $cipher,
            sodium_crypto_box_keypair_from_secretkey_and_publickey($this->rawSecret, $this->rawPublic),
        );

        if ($plain === false) {
            throw VaultException::invalidEncryptedValue('wrong key or tampered payload');
        }

        $parts = explode("\0", $plain, 3);

        if (count($parts) !== 3 || $parts[0] !== $env || $parts[1] !== $name) {
            throw VaultException::invalidEncryptedValue('bound to a different environment or key name');
        }

        return $parts[2];
    }

    /** Decrypts a vault entry; the error names the entry, never the value. */
    public function openEntry(VaultEntry $entry, string $env): string
    {
        try {
            return $this->open($env, $entry->name, $entry->rawValue);
        } catch (VaultException) {
            throw VaultException::cannotDecrypt($entry->name, $env);
        }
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
