<?php

declare(strict_types=1);

namespace Support\Vault;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;

final readonly class Vault
{
    public function __construct(private string $directory) {}

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, KeyPair::PREFIX);
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Existing layer files, lowest priority first.
     *
     * @return list<string>
     */
    public function layerPaths(string $env, ?string $variant): array
    {
        $paths = [$this->path('default.env')];
        $paths[] = $this->path($env.'.env', $env);

        if ($variant !== null && $variant !== '') {
            $paths[] = $this->layerPath($env, $variant);
        }

        return array_values(array_filter($paths, is_file(...)));
    }

    /** The file a value for this env/variant is written to (may not exist yet). */
    public function layerPath(string $env, ?string $variant): string
    {
        if ($variant === null || $variant === '') {
            return $this->path($env.'.env', $env);
        }

        return $this->path($env.'.'.$variant.'.env', $env, $variant);
    }

    public function publicKeyPath(string $env): string
    {
        return $this->path($env.'.public.key', $env);
    }

    /**
     * @return array<string, VaultEntry> merged, in order of first appearance
     */
    public function entries(string $env, ?string $variant): array
    {
        $merged = [];
        $parser = new Parser;

        foreach ($this->layerPaths($env, $variant) as $path) {
            $content = file_get_contents($path);

            if ($content === false) {
                throw VaultException::invalidFile(basename($path), 'cannot read file');
            }

            try {
                $parsed = $parser->parse($content);
            } catch (InvalidFileException $e) {
                throw VaultException::invalidFile(basename($path), $e->getMessage());
            }

            foreach ($parsed as $entry) {
                $raw = $entry->getValue()->map(static fn ($value): string => $value->getChars())->getOrElse('');
                $merged[$entry->getName()] = new VaultEntry(
                    $entry->getName(),
                    $raw,
                    self::isEncrypted($raw),
                    basename($path),
                    $entry,
                );
            }
        }

        return $merged;
    }

    public function publicKey(string $env): string
    {
        $path = $this->publicKeyPath($env);
        $content = is_file($path) ? file_get_contents($path) : false;

        if ($content === false || trim($content) === '') {
            throw VaultException::missingPublicKey($env);
        }

        return trim($content);
    }

    public function encrypt(string $env, string $plaintext): string
    {
        return KeyPair::seal($plaintext, $this->publicKey($env));
    }

    /**
     * @return list<string>
     */
    public function environments(): array
    {
        $envs = [];

        foreach (glob($this->directory.'/*') ?: [] as $file) {
            $name = basename($file);

            if (preg_match('/^([A-Za-z0-9_-]+)\.(?:public\.key|env|[A-Za-z0-9_-]+\.env)$/', $name, $m) === 1
                && $m[1] !== 'default') {
                $envs[$m[1]] = true;
            }
        }

        $envs = array_map(strval(...), array_keys($envs));
        sort($envs);

        return $envs;
    }

    private function path(string $file, ?string $env = null, ?string $variant = null): string
    {
        foreach (['environment' => $env, 'variant' => $variant] as $kind => $name) {
            if ($name !== null && preg_match('/^[A-Za-z0-9_-]+$/', $name) !== 1) {
                throw VaultException::invalidName($kind, $name);
            }
        }

        return $this->directory.'/'.$file;
    }
}
