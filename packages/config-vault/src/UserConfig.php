<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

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
