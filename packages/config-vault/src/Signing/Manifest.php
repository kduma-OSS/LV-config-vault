<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

use Dotenv\Parser\Entry;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * The canonical text that gets signed for one environment: the parsed dotenv entries of every layer that applies
 * to it (default.env, {env}.env, every {env}.{variant}.env), and the hashes of config.json, the recipients
 * manifest and the public key (hashed, so any bytes work). Everything that is loaded is part of it; nothing presentational is: comments, blank
 * lines, sections, groups, headings, descriptions, notes, disabled definitions (`#~ KEY=value`, which dotenv sees as comments and nobody loads) and
 * the order of the lines of different names (see {@see self::build()}).
 */
final readonly class Manifest
{
    /** Domain separation and format version; a change of the format changes this. */
    public const string PREFIX = "config-vault-manifest\0v1\0";

    /** Pinned: the signed bytes must not depend on PHP defaults. */
    public const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * The message to sign. Entries are sorted by name within a layer (byte order, stable), with duplicates: of one name
     * the last definition wins, so their relative order is kept, but the order of different names only decides the layout
     * of the file and the order of an export (VaultLoader loads a reference cycle in name order), so moving a variable in
     * the editor's Structure view does not invalidate a signature. Names and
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

        $paths = [...($vault->readFile($vault->defaultPath()) !== null ? [$vault->defaultPath()] : []), ...$vault->environmentLayerPaths($env)];
        $layers = [];

        foreach ($paths as $path) {
            $parsed = $vault->parseLayer($path);

            // of one name the last definition wins, so duplicates keep their order; usort() is stable
            usort($parsed, static fn (Entry $a, Entry $b): int => strcmp($a->getName(), $b->getName()));

            $entries = [];

            foreach ($parsed as $entry) {
                $name = base64_encode($entry->getName());
                $value = $entry->getValue()->getOrElse(null);
                $entries[] = $value === null ? [$name, null] : [$name, base64_encode($value->getChars()), array_values($value->getVars())];
            }

            // default.env without entries adds nothing, and a layout save may create it: it is not listed
            if ($entries === [] && basename($path) === 'default.env') {
                continue;
            }

            $layers[] = ['file' => basename($path), 'entries' => $entries];
        }

        $publicKey = $vault->readFile($vault->publicKeyPath($env));

        try {
            return self::PREFIX.json_encode([
                'env' => $env,
                'layers' => $layers,
                'config_sha256' => self::hashOf($vault->readFile($vault->directory().'/'.Vault::CONFIG_FILE)),
                'public_key_sha256' => $publicKey === null ? null : hash('sha256', trim($publicKey)),
                'recipients_sha256' => self::hashOf($vault->readFile($vault->recipientsPath($env))),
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
}
