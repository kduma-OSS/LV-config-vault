<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * The canonical text that gets signed for one environment: the parsed dotenv entries of every layer that applies
 * to it (default.env, {env}.env, every {env}.{variant}.env), and the hashes of config.json, the recipients
 * manifest and the public key (hashed, so any bytes work). Comments and blank lines are not part of it, everything that is loaded is.
 */
final readonly class Manifest
{
    /** Domain separation and format version; a change of the format changes this. */
    public const string PREFIX = "config-vault-manifest\0v1\0";

    /** Pinned: the signed bytes must not depend on PHP defaults. */
    public const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * The message to sign. Entries keep file order, with duplicates, because order decides what gets loaded; names and
     * values are base64 so any bytes work. A value-less `A` is [name, null], differing from `A=`; vars (the ${X}
     * references of the parser) tell `'${X}'` from `"${X}"`.
     *
     * @throws VaultException an unreadable or syntactically broken layer (as when loading it)
     */
    public static function build(Vault $vault, string $env): string
    {
        if (! Vault::isValidName($env) || $env === 'default') {
            throw VaultException::invalidName('environment', $env);
        }

        $paths = [...(is_file($vault->defaultPath()) ? [$vault->defaultPath()] : []), ...$vault->environmentLayerPaths($env)];
        $layers = [];

        foreach ($paths as $path) {
            $entries = [];

            foreach ($vault->parseLayer($path) as $entry) {
                $name = base64_encode($entry->getName());
                $value = $entry->getValue()->getOrElse(null);
                $entries[] = $value === null ? [$name, null] : [$name, base64_encode($value->getChars()), array_values($value->getVars())];
            }

            $layers[] = ['file' => basename($path), 'entries' => $entries];
        }

        $publicKey = self::read($vault->publicKeyPath($env));

        try {
            return self::PREFIX.json_encode([
                'env' => $env,
                'layers' => $layers,
                'config_sha256' => self::hashOf(self::read($vault->directory().'/'.Vault::CONFIG_FILE)),
                'public_key_sha256' => $publicKey === null ? null : hash('sha256', trim($publicKey)),
                'recipients_sha256' => self::hashOf(self::read($vault->recipientsPath($env))),
            ], self::JSON_FLAGS);
        } catch (\JsonException) {
            // Everything that goes in is ASCII (layer names are validated, the rest is hashed or base64), so this is a backstop.
            throw VaultException::invalidFile('manifest', 'cannot be encoded');
        }
    }

    /** @return string hex sha256 of the message */
    public static function sha256(string $message): string
    {
        return hash('sha256', $message);
    }

    /** Hash of a file's content with CRLF normalised (core.autocrlf), like Recipients::hashOf(); null for an absent file. */
    private static function hashOf(?string $content): ?string
    {
        return $content === null ? null : hash('sha256', str_replace("\r\n", "\n", $content));
    }

    private static function read(string $path): ?string
    {
        if (! file_exists($path)) {
            return null;
        }

        $content = is_file($path) ? @file_get_contents($path) : false;

        if ($content === false) {
            throw VaultException::invalidFile(basename($path), 'cannot read file');
        }

        return $content;
    }
}
