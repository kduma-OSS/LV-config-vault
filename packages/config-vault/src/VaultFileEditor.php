<?php

declare(strict_types=1);

namespace Support\Vault;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;

/**
 * Line-preserving editor of a single dotenv file. Every change is verified with the dotenv parser
 * before it is written: the resulting entries must be exactly the original ones plus the requested change.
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

    public function set(string $path, string $key, #[\SensitiveParameter] string $value): void
    {
        $this->locked($path, function () use ($path, $key, $value): void {
            AtomicFile::write($path, $this->render($path, [$key => $value]));
        });
    }

    /**
     * The file content with the values set, nothing is written.
     *
     * @param  array<string, string>  $values
     */
    public function render(string $path, #[\SensitiveParameter] array $values): string
    {
        $lines = $this->lines($path);
        $expected = $this->signatures($path, implode('', $lines));

        foreach ($values as $key => $value) {
            $lines = $this->withValue($lines, $key, $value);
            $expected[$key] = [$value, []];
        }

        $content = implode('', $lines);
        $this->assertEntries($path, $content, $expected);

        return $content;
    }

    public function remove(string $path, string $key): bool
    {
        return $this->locked($path, function () use ($path, $key): bool {
            $found = false;
            $out = [];

            foreach ($this->lines($path) as $line) {
                if (preg_match($this->pattern($key), $line) === 1) {
                    $found = true;

                    continue;
                }
                $out[] = $line;
            }

            if (! $found) {
                return false;
            }

            $expected = $this->signatures($path, (string) file_get_contents($path));
            unset($expected[$key]);

            $content = implode('', $out);
            $this->assertEntries($path, $content, $expected);
            AtomicFile::write($path, $content);

            return true;
        });
    }

    /**
     * Encrypted values (base64 with prefix) and simple values stay unquoted.
     *
     * @param  list<int>  $interpolations  character positions of "${VAR}" references that must stay active
     */
    public function format(#[\SensitiveParameter] string $value, array $interpolations = []): string
    {
        if ($interpolations === [] && $value !== '' && preg_match('/^[A-Za-z0-9_.\/:@,+=-]*$/', $value) === 1) {
            return $value;
        }

        $escapes = [
            '\\' => '\\\\',
            '"' => '\\"',
            '$' => '\\$',
            "\n" => '\\n',
            "\r" => '\\r',
            "\t" => '\\t',
            "\v" => '\\v',
            "\f" => '\\f',
        ];
        $quoted = '';

        foreach (mb_str_split($value) as $position => $char) {
            $quoted .= $char === '$' && in_array($position, $interpolations, true) ? $char : ($escapes[$char] ?? $char);
        }

        return '"'.$quoted.'"';
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function withValue(array $lines, string $key, #[\SensitiveParameter] string $value): array
    {
        $newLine = $key.'='.$this->format($value);
        $done = false;
        $out = [];

        foreach ($lines as $line) {
            if (preg_match($this->pattern($key), $line) !== 1) {
                $out[] = $line;

                continue;
            }

            if (! $done) { // later duplicates are dropped, the last one would win otherwise
                $done = true;
                $out[] = $newLine.$this->ending($line);
            }
        }

        if (! $done) {
            if ($out !== [] && ! str_ends_with($out[array_key_last($out)], "\n")) {
                $out[array_key_last($out)] .= "\n";
            }
            $out[] = $newLine."\n";
        }

        return $out;
    }

    /**
     * Serializes access to the vault directory: read-modify-write of two processes must not interleave.
     *
     * @template T
     *
     * @param  \Closure(): T  $action
     * @return T
     */
    private function locked(string $path, \Closure $action): mixed
    {
        $dir = dirname($path);

        try {
            if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new \RuntimeException('cannot create directory');
            }

            $lock = fopen($dir.'/.lock', 'c');

            if ($lock === false || ! flock($lock, LOCK_EX)) {
                throw new \RuntimeException('cannot lock');
            }
        } catch (\RuntimeException) {
            throw VaultException::invalidFile(basename($path), 'cannot lock the vault directory');
        }

        try {
            return $action();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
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
        return $this->signatures($path, $line)[$key][0] ?? '';
    }

    /**
     * @return array<string, array{0: string, 1: list<int>}> name => [characters, interpolation positions], sorted by name
     */
    private function signatures(string $path, #[\SensitiveParameter] string $content): array
    {
        try {
            $entries = (new Parser)->parse($content);
        } catch (InvalidFileException $e) {
            throw VaultException::invalidFile(basename($path), $e->getMessage());
        }

        $signatures = [];

        foreach ($entries as $entry) {
            $signatures[$entry->getName()] = [
                $entry->getValue()->map(static fn ($v): string => $v->getChars())->getOrElse(''),
                $entry->getValue()->map(static fn ($v): array => array_values($v->getVars()))->getOrElse([]),
            ];
        }

        ksort($signatures);

        return $signatures;
    }

    /**
     * @param  array<string, array{0: string, 1: list<int>}>  $expected
     */
    private function assertEntries(string $path, #[\SensitiveParameter] string $content, #[\SensitiveParameter] array $expected): void
    {
        ksort($expected);

        if ($this->signatures($path, $content) !== $expected) {
            throw VaultException::invalidFile(basename($path), 'the edit would change other entries or does not survive a dotenv round trip (multi-line values?); edit the file by hand');
        }
    }
}
