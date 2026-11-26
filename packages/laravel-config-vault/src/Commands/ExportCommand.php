<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

use Dotenv\Parser\Value;
use Support\Vault\AtomicFile;
use Support\Vault\VaultEntry;
use Symfony\Component\Console\Output\OutputInterface;

class ExportCommand extends VaultCommand
{
    use ReadsVariant;

    #[\Override]
    protected $signature = 'vault:export {env : Environment name} {--variant= : Server variant layer} {--output= : Write to this file (0600) instead of stdout}';

    #[\Override]
    protected $description = 'Export the merged, decrypted config vault as a dotenv file';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $output = $this->option('output');
        $target = null;

        if (is_string($output) && $output !== '') {
            $target = $this->resolveOutput($output);

            if ($target === null) {
                return self::FAILURE;
            }
        }

        $editor = $this->editor();
        $entries = $this->vault()->entries($env, $this->variantOption());
        $lines = [];
        $expected = [];

        foreach ($this->decryptAll($env, $entries) as $name => $value) {
            $interpolations = $this->interpolations($entries[$name]);
            $lines[] = $name.'='.$editor->format($value, $interpolations)."\n";
            $expected[$name] = [$value, $interpolations];
        }

        // the same round trip check as vault:set: what we print must load to exactly these values
        $content = implode('', $lines);
        $editor->assertEntries('export', $content, $expected);

        if ($target === null) {
            foreach ($lines as $line) {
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

    /**
     * Plain entries keep their ${VAR} references, so the export loads like the vault does.
     *
     * @return list<int>
     */
    private function interpolations(VaultEntry $entry): array
    {
        return $entry->encrypted
            ? []
            : $entry->entry->getValue()->map(static fn (Value $value): array => array_values($value->getVars()))->getOrElse([]);
    }
}
