<?php

declare(strict_types=1);

namespace App\Keys;

use Dotenv\Dotenv;
use KDuma\ConfigVault\KeyResolver;

/**
 * The per-user configuration directory of the vault tools (not part of any project, never committed):
 * $XDG_CONFIG_HOME/config-vault, else $HOME/.config/config-vault, else (Windows) %APPDATA%\config-vault.
 * Empty variables count as unset.
 */
final readonly class UserConfig
{
    public const string IDENTITIES_FILE = 'identities.txt';

    /** @var \Closure(string): (string|null) */
    private \Closure $envReader;

    public function __construct(?callable $envReader = null)
    {
        $this->envReader = $envReader !== null
            ? \Closure::fromCallable($envReader)
            : KeyResolver::processEnvironment(...);
    }

    /**
     * A UserConfig that does not let a project's dotenv file redirect the identities location.
     *
     * Laravel loads the project's .env into $_SERVER, $_ENV and getenv(), so those cannot tell a real variable from a
     * .env one. XDG_CONFIG_HOME, HOME and APPDATA are therefore ignored when their value is the one the dotenv file
     * defines (a real variable always wins over the file, so a differing value is real; an identical one is
     * indistinguishable and ignored). HOME then falls back to the account's home directory from the passwd database.
     */
    public static function ignoringDotenv(string $dotenvFile): self
    {
        $content = is_file($dotenvFile) ? @file_get_contents($dotenvFile) : false;

        try {
            $defined = is_string($content) ? Dotenv::parse($content) : [];
        } catch (\Throwable) {
            $defined = [];
        }

        return new self(static function (string $name) use ($defined): ?string {
            $value = KeyResolver::processEnvironment($name);

            if ($value === null || ! array_key_exists($name, $defined) || trim((string) $defined[$name]) !== trim($value)) {
                return $value;
            }

            if ($name === 'HOME' && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
                $home = posix_getpwuid(posix_geteuid());

                return is_array($home) && $home['dir'] !== '' ? $home['dir'] : null;
            }

            return null;
        });
    }

    /** The directory, null when neither XDG_CONFIG_HOME, HOME nor APPDATA is set. */
    public function directory(): ?string
    {
        $xdg = $this->read('XDG_CONFIG_HOME');

        if ($xdg !== null) {
            return self::join($xdg, 'config-vault');
        }

        $home = $this->read('HOME');

        if ($home !== null) {
            return self::join($home, '.config/config-vault');
        }

        $appData = $this->read('APPDATA');

        return $appData !== null ? self::join($appData, 'config-vault') : null;
    }

    /** Path of the age identity file, null when the directory cannot be determined. */
    public function identitiesPath(): ?string
    {
        $directory = $this->directory();

        return $directory !== null ? $directory.'/'.self::IDENTITIES_FILE : null;
    }

    private function read(string $name): ?string
    {
        $value = trim(($this->envReader)($name) ?? '');

        return $value !== '' ? $value : null;
    }

    private static function join(string $base, string $child): string
    {
        return rtrim($base, '/\\').'/'.$child;
    }
}
