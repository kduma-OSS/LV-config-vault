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
    public static function fromArgv(array $argv, string $cwd): self
    {
        $option = (new ArgvInput($argv))->getParameterOption('--vault-dir', null, true);
        $path = is_string($option) && $option !== '' ? $option : 'vault';

        $vault = self::normalize(self::isAbsolute($path) ? $path : $cwd.'/'.$path);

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

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;
    }

    /** Lexical normalization (no filesystem access: the vault directory may not exist yet). */
    private static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = '';

        if (preg_match('~^([A-Za-z]:)?/~', $path, $match) === 1) {
            $prefix = $match[0];
            $path = substr($path, strlen($prefix));
        }

        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return $prefix.implode('/', $parts);
    }
}
