<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Symfony\Component\Process\ExecutableFinder;

/**
 * The `age` binary and what is passed to it: lookup on PATH and validation of recipients (age1... or an SSH public key).
 */
final readonly class Age
{
    public const string RECIPIENT_PATTERN = '/^(age1[a-z0-9]+|ssh-[a-z0-9-]+ [A-Za-z0-9+\/=]+)\z/';

    /** Path of the age binary, null when it is not installed. */
    public static function find(): ?string
    {
        return (new ExecutableFinder)->find('age');
    }

    /**
     * Environment overrides for child processes of `age` (and the plugins it spawns, e.g. age-plugin-yubikey).
     *
     * age-plugin-yubikey 0.5 panics (Rust `locale_config` crate, `NotWellFormed`) on macOS when the environment has
     * no usable locale: it falls back to the system locale, which can carry a region override such as
     * `en_US@rg=plzzzz`, and fails to parse it. age then only reports "failed to read line: EOF". Setting a real
     * LANG avoids the lookup. Symfony Process merges these values over the inherited environment.
     *
     * @param  (callable(string): (string|false|null))|null  $envReader  reads an environment variable (default getenv)
     * @param  string|null  $osFamily  defaults to PHP_OS_FAMILY
     * @return array<string, string>
     */
    public static function childEnvironment(?callable $envReader = null, ?string $osFamily = null): array
    {
        if (($osFamily ?? PHP_OS_FAMILY) !== 'Darwin') {
            return [];
        }

        $envReader ??= static fn (string $name): string|false => getenv($name);

        foreach (['LC_ALL', 'LC_MESSAGES', 'LANG'] as $name) {
            $value = $envReader($name);

            if (is_string($value) && $value !== '' && $value !== 'POSIX' && $value !== 'C' && ! str_starts_with($value, 'C.')) {
                return [];
            }
        }

        return ['LANG' => 'en_US.UTF-8'];
    }

    /**
     * What a child process of `age` gets on top of the inherited environment: childEnvironment() plus every
     * VAULT_DECRYPTION_KEY* variable of this process set to false (Symfony Process unsets it), so neither age nor its
     * plugins ever see a private key or a key command that came from the environment or the project's .env.
     *
     * @param  (callable(string): (string|false|null))|null  $envReader  see childEnvironment()
     * @return array<string, string|false>
     */
    public static function processEnvironment(?callable $envReader = null, ?string $osFamily = null): array
    {
        $names = array_merge(array_keys(getenv()), array_keys($_SERVER), array_keys($_ENV));
        $env = self::childEnvironment($envReader, $osFamily);

        foreach ($names as $name) {
            if (KeyResolver::isKeyVariable((string) $name)) {
                $env[(string) $name] = false;
            }
        }

        return $env;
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
