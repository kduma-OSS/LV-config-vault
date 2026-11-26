<?php

declare(strict_types=1);

namespace Support\Vault;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;

/**
 * Line-preserving editor of a single dotenv file.
 */
final class VaultFileEditor
{
    public function get(string $path, string $key): ?string
    {
        foreach ($this->lines($path) as $line) {
            if (preg_match($this->pattern($key), $line) === 1) {
                return $this->parseValue($path, $line, $key);
            }
        }

        return null;
    }

    public function set(string $path, string $key, string $value): void
    {
        $lines = $this->lines($path);
        $newLine = $key.'='.$this->format($value);
        $done = false;
        $out = [];

        foreach ($lines as $line) {
            if (preg_match($this->pattern($key), $line) === 1) {
                if ($done) {
                    continue; // drop duplicates, the last one would win otherwise
                }

                $done = true;
                $out[] = $newLine.$this->ending($line);

                continue;
            }

            $out[] = $line;
        }

        if (! $done) {
            if ($out !== [] && ! str_ends_with($out[array_key_last($out)], "\n")) {
                $out[array_key_last($out)] .= "\n";
            }
            $out[] = $newLine."\n";
        }

        $content = implode('', $out);
        $this->assertRoundTrip($path, $content, $key, $value);
        $this->write($path, $content);
    }

    public function remove(string $path, string $key): bool
    {
        $found = false;
        $out = [];

        foreach ($this->lines($path) as $line) {
            if (preg_match($this->pattern($key), $line) === 1) {
                $found = true;

                continue;
            }
            $out[] = $line;
        }

        if ($found) {
            $content = implode('', $out);
            $this->assertParses($path, $content);
            $this->write($path, $content);
        }

        return $found;
    }

    /** Encrypted values (base64 with prefix) and simple values stay unquoted. */
    public function format(string $value): string
    {
        if ($value !== '' && preg_match('/^[A-Za-z0-9_.\/:@,+=-]*$/', $value) === 1) {
            return $value;
        }

        return '"'.strtr($value, [
            '\\' => '\\\\',
            '"' => '\\"',
            '$' => '\\$',
            "\n" => '\\n',
            "\r" => '\\r',
            "\t" => '\\t',
            "\v" => '\\v',
            "\f" => '\\f',
        ]).'"';
    }

    /**
     * @return list<string> lines with their line endings
     */
    private function lines(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw VaultException::invalidFile(basename($path), 'cannot read file');
        }

        return preg_split('/(?<=\n)/', $content, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function pattern(string $key): string
    {
        if (preg_match('/^[A-Za-z0-9_.]+$/', $key) !== 1) {
            throw VaultException::invalidName('key', $key);
        }

        return '/^\s*(export\s+)?'.preg_quote($key, '/').'\s*=/';
    }

    private function ending(string $line): string
    {
        return preg_match('/(\r\n|\n|\r)$/', $line, $m) === 1 ? $m[1] : '';
    }

    private function parseValue(string $path, string $line, string $key): string
    {
        try {
            $entries = (new Parser)->parse($line);
        } catch (InvalidFileException $e) {
            throw VaultException::invalidFile(basename($path), $e->getMessage());
        }

        foreach ($entries as $entry) {
            if ($entry->getName() === $key) {
                return $entry->getValue()->map(static fn ($v): string => $v->getChars())->getOrElse('');
            }
        }

        return '';
    }

    private function assertParses(string $path, string $content): void
    {
        try {
            (new Parser)->parse($content);
        } catch (InvalidFileException $e) {
            throw VaultException::invalidFile(basename($path), $e->getMessage());
        }
    }

    private function assertRoundTrip(string $path, string $content, string $key, string $expected): void
    {
        $this->assertParses($path, $content);

        $actual = null;
        foreach ((new Parser)->parse($content) as $entry) {
            if ($entry->getName() === $key) {
                $actual = $entry->getValue()->map(static fn ($v): string => $v->getChars())->getOrElse('');
            }
        }

        if ($actual !== $expected) {
            throw VaultException::invalidFile(basename($path), sprintf('value of "%s" does not survive dotenv round trip', $key));
        }
    }

    private function write(string $path, string $content): void
    {
        $dir = dirname($path);

        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw VaultException::invalidFile(basename($path), 'cannot create directory');
        }

        $mode = is_file($path) ? (fileperms($path) & 0777) : (0666 & ~umask());
        $tmp = tempnam($dir, '.vault-');

        if ($tmp === false) {
            throw VaultException::invalidFile(basename($path), 'cannot create temporary file');
        }

        try {
            if (file_put_contents($tmp, $content) === false || ! chmod($tmp, $mode) || ! rename($tmp, $path)) {
                throw VaultException::invalidFile(basename($path), 'cannot write file');
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }
}
