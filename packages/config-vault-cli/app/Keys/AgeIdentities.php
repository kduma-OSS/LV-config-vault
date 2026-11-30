<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\AtomicFile;
use KDuma\ConfigVault\VaultException;

/**
 * The user's age identity file (identities.txt), a plain file `age -d -i` reads as it is. Each identity line may be
 * preceded by comment lines; "# name: ..." and "# recipient: ..." are understood, any other comment is kept untouched.
 * Appending never rewrites existing lines.
 */
final readonly class AgeIdentities
{
    public function __construct(private UserConfig $config = new UserConfig) {}

    /** Path of the file (it may not exist), null when the user config directory cannot be determined. */
    public function path(): ?string
    {
        return $this->config->identitiesPath();
    }

    /** True when the file exists and holds at least one identity line (a line that is neither a comment nor blank). */
    public function hasIdentities(): bool
    {
        return $this->entries() !== [];
    }

    /** @return list<AgeIdentity> */
    public function entries(): array
    {
        $content = $this->read();
        $entries = [];
        $name = $recipient = null;

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                $name = $recipient = null;
            } elseif (str_starts_with($line, '#')) {
                if (preg_match('/^#\s*name:\s*(.+)$/i', $line, $m) === 1) {
                    $name = trim($m[1]);
                } elseif (preg_match('/^#\s*recipient:\s*(.+)$/i', $line, $m) === 1) {
                    $recipient = trim($m[1]);
                }
            } else {
                $entries[] = new AgeIdentity($line, $name, $recipient);
                $name = $recipient = null;
            }
        }

        return $entries;
    }

    /**
     * Appends an identity (with its comments) to the file, creating the file (0600) and its directory (0700) when needed.
     *
     * @return bool false when the identity is already stored (nothing is written)
     *
     * @throws VaultException when the identity is empty, the directory is unknown or the file cannot be written
     */
    public function add(#[\SensitiveParameter] string $identity, ?string $name = null, ?string $recipient = null): bool
    {
        $identity = trim($identity);

        if ($identity === '' || preg_match('/\s/', $identity) === 1 || str_starts_with($identity, '#')) {
            throw new VaultException('Vault: invalid age identity (expected a single AGE-SECRET-KEY-1... or AGE-PLUGIN-...-1... line).');
        }

        $path = $this->path() ?? throw new VaultException('Vault: cannot locate the user config directory (set XDG_CONFIG_HOME or HOME).');

        foreach ($this->entries() as $existing) {
            if (hash_equals($existing->identity, $identity)) {
                return false;
            }
        }

        $content = $this->read();
        $block = [];

        foreach (['name' => $name, 'recipient' => $recipient] as $label => $value) {
            $value = $value !== null ? trim((string) preg_replace('/\s+/', ' ', $value)) : '';

            if ($value !== '') {
                $block[] = sprintf('# %s: %s', $label, $value);
            }
        }

        $block[] = $identity;
        $separator = $content === '' ? '' : (str_ends_with($content, "\n") ? "\n" : "\n\n");

        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new VaultException('Vault: cannot create the user config directory '.$directory.'.');
        }

        AtomicFile::write(self::symlinkTarget($path), $content.$separator.implode("\n", $block)."\n", 0600);

        return true;
    }

    private function read(): string
    {
        $path = $this->path();

        if ($path === null || ! is_file($path)) {
            return '';
        }

        set_error_handler(static fn (): bool => true); // the outcome is checked below, whatever the host's error handler does

        try {
            $content = file_get_contents($path);
        } finally {
            restore_error_handler();
        }

        return $content !== false ? $content : throw new VaultException('Vault: cannot read the age identities file '.$path.' (check its permissions).');
    }

    /** A symlinked identities.txt (e.g. into a dotfiles repository) is written through, not replaced by a regular file. */
    private static function symlinkTarget(string $path): string
    {
        for ($depth = 0; $depth < 40 && is_link($path); $depth++) {
            $link = readlink($path);

            if ($link === false) {
                break;
            }

            $path = str_starts_with($link, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $link) === 1 ? $link : dirname($path).'/'.$link;
        }

        return $path;
    }
}
