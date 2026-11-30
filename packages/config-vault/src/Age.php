<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Symfony\Component\Process\ExecutableFinder;

/**
 * The `age` binary and what is passed to it: lookup on PATH and validation of recipients (age1... or an SSH public key).
 */
final readonly class Age
{
    public const string RECIPIENT_PATTERN = '/^(age1[a-z0-9]+|ssh-\S+ \S+)\z/';

    /** Path of the age binary, null when it is not installed. */
    public static function find(): ?string
    {
        return (new ExecutableFinder)->find('age');
    }

    public static function isValidRecipient(string $recipient): bool
    {
        return preg_match(self::RECIPIENT_PATTERN, $recipient) === 1;
    }

    /**
     * @param  list<string>  $recipients
     *
     * @throws VaultException on an empty or malformed recipient
     */
    public static function assertRecipients(array $recipients): void
    {
        foreach ($recipients as $recipient) {
            if (trim($recipient) === '') {
                throw new VaultException('An age recipient is empty (age1...); is the variable it came from unset?');
            }

            if (! self::isValidRecipient($recipient)) {
                throw new VaultException('Invalid age recipient: '.$recipient);
            }
        }
    }
}
