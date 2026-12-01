<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\ConfigVault\Exporter;
use KDuma\ConfigVault\VaultException;
use Symfony\Component\Console\Output\OutputInterface;

class ExportCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:export {env : Environment name}
        {--variant= : Server variant layer}
        {--only=* : Export only names starting with this prefix (repeatable, e.g. --only=VITE_); with --public: none means the public.prefixes of vault/config.json, and each prefix must start with one of them}
        {--format=dotenv : dotenv or json}
        {--public : For a public JS bundle: never decrypts, fails when a selected entry is encrypted or references anything that is neither exported nor allowed with --allow-ref, warns on stderr about values the environment overrides}
        {--strict : Assert strict public mode (only valid with --public, which is always strict in this version); lets a caller fail closed against an older version that does not know the option}
        {--allow-ref=* : With --public: a name a public entry may reference without exporting it (repeatable, e.g. --allow-ref=APP_NAME); adds to public.references of vault/config.json}
        {--output= : Write to this file (0600) instead of stdout}';

    #[\Override]
    protected $description = 'Export the merged, decrypted config vault as a dotenv file of resolved literal values (--public: only what is safe for a JS bundle)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $this->verifySignature($env);
        $format = (string) $this->option('format');
        $allowed = array_values(array_filter((array) $this->option('allow-ref'), static fn (mixed $name): bool => is_string($name) && $name !== ''));

        if ($this->option('strict') && ! $this->option('public')) {
            throw new VaultException('--strict is only valid with --public');
        }

        if ($allowed !== [] && ! $this->option('public')) {
            throw new VaultException('--allow-ref is only valid with --public');
        }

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

        if (! $public) {
            $this->noteKeyResolution($env);
        }

        $chunks = $exporter->chunks($env, $variant, $only, $format, $public, $allowed);

        if ($public) {
            // stderr: stdout stays the pure export (e.g. json)
            $error = $this->output->getErrorStyle();

            foreach ($exporter->publicOverrides($env, $variant, $only) as $name) {
                $error->writeln(sprintf('[config-vault] %s is set by the environment and overrides the vault; that value will be public', $name), OutputInterface::OUTPUT_RAW);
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
