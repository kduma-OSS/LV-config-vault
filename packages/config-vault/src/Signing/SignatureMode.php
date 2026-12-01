<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

use KDuma\ConfigVault\VaultException;

/** What to do with the signature of a vault before it is loaded (VAULT_SIGNATURE_MODE). */
enum SignatureMode: string
{
    case Off = 'off';
    case Warn = 'warn';
    case Enforce = 'enforce';

    /**
     * Fails closed: only an unset or blank value means Off. Anything that is not a string (an environment reader
     * may turn "true", "false" or "null" into PHP values) is an error and never silently Off.
     *
     * @throws VaultException
     */
    public static function fromRaw(mixed $raw): self
    {
        if ($raw === null) {
            return self::Off;
        }

        if (! is_string($raw)) {
            throw VaultException::invalidSignatureMode();
        }

        $value = strtolower(trim($raw));

        return $value === '' ? self::Off : (self::tryFrom($value) ?? throw VaultException::invalidSignatureMode());
    }
}
