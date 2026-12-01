<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

use KDuma\ConfigVault\VaultException;

/** The trust anchor: the public keys whose signatures are accepted (VAULT_SIGNING_PUBLIC_KEYS). */
final readonly class TrustedKeys
{
    /** @param  list<string>  $keys  base64 public keys */
    private function __construct(private array $keys) {}

    /**
     * @param  ?string  $commaSeparated  base64 public keys; items are trimmed, empty ones ignored, duplicates merged
     *
     * @throws VaultException on an item that is not base64 of 32 bytes (the message never contains the item)
     */
    public static function fromString(?string $commaSeparated): self
    {
        $keys = [];

        foreach (explode(',', $commaSeparated ?? '') as $index => $item) {
            $item = trim($item);

            if ($item === '') {
                continue;
            }

            if (SigningKey::decodeBase64($item, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) === null) {
                throw VaultException::invalidTrustedKeys(sprintf('item %d is not base64 of %d bytes', $index + 1, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES));
            }

            $keys[$item] = true;
        }

        return new self(array_map(strval(...), array_keys($keys)));
    }

    public function isEmpty(): bool
    {
        return $this->keys === [];
    }

    /** @return list<string> base64 */
    public function keys(): array
    {
        return $this->keys;
    }

    /** @return list<string> */
    public function keyIds(): array
    {
        return array_map(SigningKey::keyIdOf(...), $this->keys);
    }
}
