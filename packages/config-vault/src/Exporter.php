<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;

/**
 * Renders the vault as the application sees it: layers merged, decrypted, ${VAR} interpolated, as literal values.
 */
final readonly class Exporter
{
    public const array FORMATS = ['dotenv', 'json'];

    public function __construct(
        private Vault $vault,
        private KeyResolver $keys,
        private VaultFileEditor $editor = new VaultFileEditor,
    ) {}

    /**
     * @param  list<string>  $only  export only names starting with one of these prefixes (all when empty)
     * @param  'dotenv'|'json'  $format
     * @return string the file content (dotenv is verified to load back to exactly these values)
     */
    public function render(string $env, ?string $variant, array $only = [], string $format = 'dotenv'): string
    {
        return implode('', $this->chunks($env, $variant, $only, $format));
    }

    /**
     * Same as {@see self::render()}, split for streaming: one chunk per dotenv entry, a single chunk for json.
     *
     * @param  list<string>  $only
     * @param  'dotenv'|'json'  $format
     * @return list<string>
     */
    public function chunks(string $env, ?string $variant, array $only = [], string $format = 'dotenv'): array
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new VaultException('Unknown --format, expected dotenv or json.');
        }

        // loaded like at boot (layers, decryption, ${VAR} interpolation) into a scratch repository
        $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
        $matches = static fn (string $name): bool => $only === [] || array_any($only, static fn (string $prefix): bool => str_starts_with($name, $prefix));

        // with a prefix filter the private key is needed only when a selected entry is encrypted
        $needsKey = $only === [] || array_any(
            $this->vault->entries($env, $variant),
            static fn (VaultEntry $entry): bool => $entry->encrypted && $matches($entry->name),
        );

        $lines = [];
        $expected = [];
        $values = [];

        foreach ((new VaultLoader($this->vault, $repository, $needsKey ? $this->keys : null))->load($env, $variant) as $name) {
            if (! $matches($name)) {
                continue;
            }

            $value = (string) $repository->get($name);
            $values[$name] = $value;
            $lines[] = $name.'='.$this->editor->format($value)."\n";
            $expected[$name] = [$value, []];
        }

        if ($format === 'json') {
            return [json_encode((object) $values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n"];
        }

        // the same round trip check as setting a value: what we print must load to exactly these values
        $this->editor->assertEntries('export', implode('', $lines), $expected);

        return $lines;
    }

    /** Writes the export (mode 0600, atomically). */
    public function write(string $path, #[\SensitiveParameter] string $content): void
    {
        AtomicFile::write($path, $content, 0600);
    }

    /**
     * Absolute path of the output file: the directory has to exist (nothing is created) and must not be
     * inside any of the forbidden directories (e.g. a web root).
     *
     * @param  list<string>  $forbiddenDirectories
     * @param  string|null  $workingDirectory  base of a relative $output (default: getcwd())
     *
     * @throws VaultException
     */
    public static function resolveOutputPath(string $output, array $forbiddenDirectories, ?string $workingDirectory = null): string
    {
        $path = str_starts_with($output, '/') ? $output : ($workingDirectory ?? (string) getcwd()).'/'.$output;
        $dir = realpath(dirname($path));

        if ($dir === false || ! is_dir($dir) || in_array(basename($path), ['.', '..'], true)) {
            throw new VaultException('The output directory does not exist (it is not created): '.dirname($output));
        }

        $resolved = $dir.'/'.basename($path);

        foreach ($forbiddenDirectories as $forbidden) {
            $root = realpath($forbidden) ?: rtrim($forbidden, '/');

            if (str_starts_with($resolved, $root.'/')) {
                throw new VaultException('Refusing to write decrypted secrets inside public/ or storage/app/public.');
            }
        }

        return $resolved;
    }
}
