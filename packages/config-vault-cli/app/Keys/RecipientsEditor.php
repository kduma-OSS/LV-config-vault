<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * Changes to a {@see Recipients} set and the manifest file it is written as. Kept apart from the read-only
 * Recipients, which is all the vault itself needs.
 */
final class RecipientsEditor
{
    /** @throws VaultException on a duplicate name or recipient, an invalid name or recipient */
    public static function with(Recipients $recipients, string $name, string $recipient): Recipients
    {
        if ($recipients->has($name)) {
            throw new VaultException(sprintf('Vault: a recipient named "%s" already exists.', $name));
        }

        $map = $recipients->all();
        $map[$name] = $recipient;

        return Recipients::fromMap($map);
    }

    /** @throws VaultException on an unknown name or when it is the last recipient */
    public static function without(Recipients $recipients, string $name): Recipients
    {
        if (! $recipients->has($name)) {
            throw new VaultException(sprintf('Vault: there is no recipient named "%s".', $name));
        }

        if ($recipients->count() === 1) {
            throw new VaultException('Vault: cannot remove the last recipient (nobody could read the private key any more).');
        }

        return Recipients::fromMap(array_diff_key($recipients->all(), [$name => true]));
    }

    /** The manifest file content for an envelope. */
    public static function render(Recipients $recipients, string $envelope): string
    {
        $json = json_encode([
            'version' => Recipients::VERSION,
            'envelope_sha256' => Recipients::hashOf($envelope),
            'recipients' => (object) $recipients->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $json."\n";
    }
}
