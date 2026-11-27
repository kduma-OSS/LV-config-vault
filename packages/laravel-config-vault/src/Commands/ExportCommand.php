<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\Exporter;
use Symfony\Component\Console\Output\OutputInterface;

class ExportCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:export {env : Environment name} {--variant= : Server variant layer} {--only=* : Export only names starting with this prefix (repeatable, e.g. --only=VITE_)} {--format=dotenv : dotenv or json} {--public : For a public JS bundle: never decrypts, fails when a selected entry is or references an encrypted one, warns on stderr about environment values that become public} {--output= : Write to this file (0600) instead of stdout}';

    #[\Override]
    protected $description = 'Export the merged, decrypted config vault as a dotenv file of resolved literal values (--public: only what is safe for a JS bundle)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $format = (string) $this->option('format');

        if (! in_array($format, Exporter::FORMATS, true)) {
            $this->components->error('Unknown --format, expected dotenv or json.');

            return self::FAILURE;
        }

        /** @var list<string> $only */
        $only = array_values(array_filter((array) $this->option('only'), static fn (mixed $prefix): bool => is_string($prefix) && $prefix !== ''));
        $output = $this->option('output');
        $target = is_string($output) && $output !== '' ? Exporter::resolveOutputPath($output, $this->forbiddenOutputDirectories()) : null;

        $exporter = $this->exporter();
        $variant = $this->variantOption();
        $public = (bool) $this->option('public');
        $chunks = $exporter->chunks($env, $variant, $only, $format, $public);

        if ($public) {
            // stderr: stdout stays the pure export (e.g. json)
            $error = $this->output->getErrorStyle();

            foreach ($exporter->publicWarnings($env, $variant, $only) as $warning) {
                $error->writeln('[config-vault] '.$warning, OutputInterface::OUTPUT_RAW);
            }
        }

        if ($target === null) {
            foreach ($chunks as $chunk) {
                $this->output->write($chunk, false, OutputInterface::OUTPUT_RAW);
            }

            return self::SUCCESS;
        }

        if (file_exists($target) && ! $this->confirm(sprintf('%s exists. Overwrite?', $target))) {
            $this->components->warn('Aborted.');

            return self::FAILURE;
        }

        $exporter->write($target, implode('', $chunks));

        $this->components->info('Exported to '.$target.' (mode 0600).');

        return self::SUCCESS;
    }

    /**
     * Directories decrypted secrets must never be written to: the web root and the public storage disk.
     * Taken from the container paths (bound by the application), nothing is guarded when they are not bound.
     *
     * @return list<string>
     */
    protected function forbiddenOutputDirectories(): array
    {
        $directories = [];

        if ($this->laravel->bound('path.public')) {
            $directories[] = (string) $this->laravel->make('path.public');
        }

        if ($this->laravel->bound('path.storage')) {
            $directories[] = (string) $this->laravel->make('path.storage').'/app/public';
        }

        return $directories;
    }
}
