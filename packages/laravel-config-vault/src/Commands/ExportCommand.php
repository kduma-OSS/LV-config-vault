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
        $output = is_string($output) && $output !== '' ? $output : null;

        if ($output !== null && $this->insideWebRoot($output)) {
            $this->components->error('Refusing to write decrypted secrets inside public/ or storage/app/public.');

            return self::FAILURE;
        }

        $editor = $this->editor();
        $content = '';
        $lines = [];

        $entries = $this->vault()->entries($env, $this->variantOption());

        foreach ($this->decryptAll($env, $entries) as $name => $value) {
            $lines[] = $name.'='.$editor->format($value, $this->interpolations($entries[$name]));
            $content .= end($lines)."\n";
        }

        if ($output === null) {
            foreach ($lines as $line) {
                $this->output->write($line."\n", false, OutputInterface::OUTPUT_RAW);
            }

            return self::SUCCESS;
        }

        if (file_exists($output) && ! $this->confirm(sprintf('%s exists. Overwrite?', $output))) {
            $this->components->warn('Aborted.');

            return self::FAILURE;
        }

        AtomicFile::write($output, $content, 0600);

        $this->components->info('Exported to '.$output.' (mode 0600).');

        return self::SUCCESS;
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

    private function insideWebRoot(string $path): bool
    {
        $dir = realpath(dirname($path));
        $resolved = ($dir === false ? dirname($path) : $dir).'/'.basename($path);

        foreach ([public_path(), storage_path('app/public')] as $protected) {
            $root = realpath($protected) ?: rtrim($protected, '/');

            if (str_starts_with($resolved, $root.'/')) {
                return true;
            }
        }

        return false;
    }
}
