<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\Console\Input\ArgvInput;

/**
 * Where the vault is: --vault-dir (read from argv before the application boots, because the container
 * bindings and the .env location depend on it), otherwise ./vault. The project is the parent of the vault.
 */
final class VaultLocation
{
    private function __construct(
        public readonly string $vaultDirectory,
        public readonly string $projectDirectory,
    ) {}

    /** @param list<string> $argv */
    public static function fromArgv(array $argv, string $cwd, ?bool $windows = null): self
    {
        $windows ??= PHP_OS_FAMILY === 'Windows';
        $option = (new ArgvInput($argv))->getParameterOption('--vault-dir', null, true);
        $path = is_string($option) && $option !== '' ? $option : 'vault';

        $vault = self::normalize(self::isAbsolute($path, $windows) ? $path : $cwd.'/'.$path, $windows);

        return new self($vault, dirname($vault));
    }

    /**
     * `--vault-dir VALUE` becomes `--vault-dir=VALUE`. Laravel Zero looks for the command name in the raw input before
     * Symfony knows the option, so `config-vault --vault-dir vault keys dev` would take "vault" for the command.
     *
     * @param  list<string>  $argv
     * @return list<string>
     */
    public static function normalizeArgv(array $argv): array
    {
        $normalized = [];

        for ($i = 0; $i < count($argv); $i++) {
            if ($argv[$i] === '--') {
                return [...$normalized, ...array_slice($argv, $i)];
            }

            if ($argv[$i] === '--vault-dir' && isset($argv[$i + 1])) {
                $normalized[] = '--vault-dir='.$argv[++$i];

                continue;
            }

            $normalized[] = $argv[$i];
        }

        return $normalized;
    }

    private static function isAbsolute(string $path, bool $windows): bool
    {
        if ($windows) {
            return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;
        }

        return str_starts_with($path, '/');
    }

    /**
     * Like the kernel resolves it: the longest existing prefix of the parent goes through realpath() (so `link/..` is the parent of
     * the link target, not the directory holding the link), the rest does not exist and is collapsed lexically.
     * A backslash separates directories only on Windows, on POSIX it is a character of the name.
     */
    private static function normalize(string $path, bool $windows): string
    {
        if ($windows) {
            $path = str_replace('\\', '/', $path);
        }

        $prefix = '';

        // On Windows the root is a drive (`C:/`), a UNC share (`//server/share/`) or the current drive (`/`)
        $pattern = $windows ? '~^(?://[^/]+/[^/]+(?=/|$)|[A-Za-z]:(?=/))?/?~' : '~^/~';

        if (preg_match($pattern, $path, $match) === 1 && $match[0] !== '') {
            $prefix = str_ends_with($match[0], '/') ? $match[0] : $match[0].'/';
            $path = substr($path, strlen($match[0]));
        }

        $parts = array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== '' && $part !== '.'));

        $base = $prefix;
        $rest = $parts;

        // The last component is never resolved: a vault directory that is itself a symlink stays where the link is,
        // so the project is the directory holding the link (and the result does not change once the vault exists).
        $longest = count($parts) - ($parts !== [] && end($parts) !== '..' ? 1 : 0);

        for ($length = $longest; $length >= 0; $length--) {
            $real = realpath($prefix.implode('/', array_slice($parts, 0, $length)));

            if ($real !== false && is_dir($real)) {
                $base = $windows ? str_replace('\\', '/', $real) : $real;
                $rest = array_slice($parts, $length);

                break;
            }
        }

        $resolved = [];

        foreach ($rest as $part) {
            if ($part === '..') {
                if ($resolved !== []) {
                    array_pop($resolved);
                } elseif (rtrim($base, '/') !== rtrim($prefix, '/')) {
                    // nothing collected: go up from the resolved base, never above the root
                    $base = dirname($base);
                }

                continue;
            }

            $resolved[] = $part;
        }

        return $resolved === [] ? $base : rtrim($base, '/').'/'.implode('/', $resolved);
    }
}
