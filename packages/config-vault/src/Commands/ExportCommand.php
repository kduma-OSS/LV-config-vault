<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use KDuma\LaravelConfigVault\AtomicFile;
use KDuma\LaravelConfigVault\VaultBootstrapper;
use Symfony\Component\Console\Output\OutputInterface;

class ExportCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:export {env : Environment name} {--variant= : Server variant layer} {--only=* : Export only names starting with this prefix (repeatable, e.g. --only=VITE_)} {--format=dotenv : dotenv or json} {--output= : Write to this file (0600) instead of stdout}';

    #[\Override]
    protected $description = 'Export the merged, decrypted config vault as a dotenv file of resolved literal values';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $format = (string) $this->option('format');

        if (! in_array($format, ['dotenv', 'json'], true)) {
            $this->components->error('Unknown --format, expected dotenv or json.');

            return self::FAILURE;
        }

        /** @var list<string> $only */
        $only = array_values(array_filter((array) $this->option('only'), static fn (mixed $prefix): bool => is_string($prefix) && $prefix !== ''));
        $output = $this->option('output');
        $target = null;

        if (is_string($output) && $output !== '') {
            $target = $this->resolveOutput($output);

            if ($target === null) {
                return self::FAILURE;
            }
        }

        // the values exactly as the app sees them: loaded like at boot (layers, decryption, ${VAR} interpolation) into a scratch repository
        $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
        $editor = $this->editor();
        $lines = [];
        $expected = [];
        $values = [];
        $matches = static fn (string $name): bool => $only === [] || array_any($only, static fn (string $prefix): bool => str_starts_with($name, $prefix));

        // with --only the private key is needed only when a selected entry is encrypted
        $needsKey = $only === [] || array_any(
            $this->vault()->entries($env, $this->variantOption()),
            static fn ($entry): bool => $entry->encrypted && $matches($entry->name),
        );

        foreach ((new VaultBootstrapper($this->vault(), $repository, $needsKey ? $this->resolver() : null))->load($env, $this->variantOption()) as $name) {
            if (! $matches($name)) {
                continue;
            }

            $value = (string) $repository->get($name);
            $values[$name] = $value;
            $lines[] = $name.'='.$editor->format($value)."\n";
            $expected[$name] = [$value, []];
        }

        // the same round trip check as vault:set: what we print must load to exactly these values
        $content = implode('', $lines);

        if ($format === 'json') {
            $content = json_encode((object) $values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        } else {
            $editor->assertEntries('export', $content, $expected);
        }

        if ($target === null) {
            foreach ($format === 'json' ? [$content] : $lines as $line) {
                $this->output->write($line, false, OutputInterface::OUTPUT_RAW);
            }

            return self::SUCCESS;
        }

        if (file_exists($target) && ! $this->confirm(sprintf('%s exists. Overwrite?', $target))) {
            $this->components->warn('Aborted.');

            return self::FAILURE;
        }

        AtomicFile::write($target, $content, 0600);

        $this->components->info('Exported to '.$target.' (mode 0600).');

        return self::SUCCESS;
    }

    /**
     * Absolute path of the output file, or null (after reporting) when it must not be written:
     * the directory has to exist (nothing is created) and must not be inside public/ or storage/app/public.
     */
    private function resolveOutput(string $output): ?string
    {
        $path = str_starts_with($output, '/') ? $output : (string) getcwd().'/'.$output;
        $dir = realpath(dirname($path));

        if ($dir === false || ! is_dir($dir) || in_array(basename($path), ['.', '..'], true)) {
            $this->components->error('The output directory does not exist (it is not created): '.dirname($output));

            return null;
        }

        $resolved = $dir.'/'.basename($path);

        foreach ([public_path(), storage_path('app/public')] as $protected) {
            $root = realpath($protected) ?: rtrim($protected, '/');

            if (str_starts_with($resolved, $root.'/')) {
                $this->components->error('Refusing to write decrypted secrets inside public/ or storage/app/public.');

                return null;
            }
        }

        return $resolved;
    }
}
