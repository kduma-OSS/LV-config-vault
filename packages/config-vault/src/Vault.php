<?php

declare(strict_types=1);

namespace Support\Vault;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;
use Illuminate\Contracts\Foundation\Application;

final readonly class Vault
{
    /** Allowed characters of environment and variant names (and of the file names built from them). */
    private const string NAME_PATTERN = '[A-Za-z0-9_-]+';

    public function __construct(private string $directory) {}

    /** The only place that decides where the vault lives. */
    public static function forApplication(Application $app): self
    {
        return new self($app->basePath('vault'));
    }

    public static function isValidName(string $name): bool
    {
        return preg_match('/^'.self::NAME_PATTERN.'$/', $name) === 1;
    }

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
        $paths = [$this->defaultPath()];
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
     * Every existing layer file of the environment (no default.env), base layer first.
     *
     * @return list<string>
     */
    public function environmentLayerPaths(string $env): array
    {
        $paths = [$this->layerPath($env, null)];
        $variants = glob($this->directory.'/'.$env.'.*.env') ?: [];
        sort($variants);

        return array_values(array_filter(array_unique([...$paths, ...$variants]), is_file(...)));
    }

    public function defaultPath(): string
    {
        return $this->path('default.env');
    }

    /**
     * @return array<string, VaultEntry> merged, in order of first appearance
     */
    public function entries(string $env, ?string $variant): array
    {
        $merged = [];

        foreach ($this->layerPaths($env, $variant) as $path) {
            $merged = array_replace($merged, $this->readLayer($path));
        }

        return $merged;
    }

    /**
     * Entries of a single layer file. default.env is shared by all environments, so it may hold plain values only.
     *
     * @return array<string, VaultEntry>
     */
    public function readLayer(string $path): array
    {
        $content = is_file($path) ? file_get_contents($path) : false;

        if ($content === false) {
            throw VaultException::invalidFile(basename($path), 'cannot read file');
        }

        try {
            $parsed = (new Parser)->parse($content);
        } catch (InvalidFileException $e) {
            throw VaultException::invalidFile(basename($path), $e->getMessage());
        }

        $entries = [];

        foreach ($parsed as $entry) {
            $raw = $entry->getValue()->map(static fn ($value): string => $value->getChars())->getOrElse('');
            $encrypted = self::isEncrypted($raw);

            if ($encrypted && basename($path) === 'default.env') {
                throw VaultException::invalidFile('default.env', 'it belongs to all environments and must contain plain values only; move encrypted values to {env}.env');
            }

            $entries[$entry->getName()] = new VaultEntry($entry->getName(), $raw, $encrypted, basename($path), $entry);
        }

        return $entries;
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

    public function encrypt(string $env, #[\SensitiveParameter] string $plaintext): string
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

            if (preg_match('/^('.self::NAME_PATTERN.')\.(?:public\.key|env|'.self::NAME_PATTERN.'\.env)$/', $name, $m) === 1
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
            if ($name !== null && ! self::isValidName($name)) {
                throw VaultException::invalidName($kind, $name);
            }
        }

        return $this->directory.'/'.$file;
    }
}
