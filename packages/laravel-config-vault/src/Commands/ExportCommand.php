<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

use Dotenv\Parser\Value;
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

        if ($output !== null && $this->insidePublic($output)) {
            $this->components->error('Refusing to write decrypted secrets inside public/.');

            return self::FAILURE;
        }

        $editor = $this->editor();
        $content = '';
        $lines = [];

        $entries = $this->vault()->entries($env, $this->variantOption());

        foreach ($this->decryptAll($env, $entries) as $name => $value) {
            $lines[] = $name.'='.($this->interpolates($entries[$name]) ? $this->quoteInterpolated($value) : $editor->format($value));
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

        if (! touch($output) || ! chmod($output, 0600) || file_put_contents($output, $content) === false) {
            $this->components->error('Cannot write '.$output);

            return self::FAILURE;
        }

        $this->components->info('Exported to '.$output.' (mode 0600).');

        return self::SUCCESS;
    }

    /** Plain entries with ${VAR} references keep them, so the export loads like the vault does. */
    private function interpolates(VaultEntry $entry): bool
    {
        return ! $entry->encrypted
            && $entry->entry->getValue()->map(static fn (Value $value): bool => $value->getVars() !== [])->getOrElse(false);
    }

    private function quoteInterpolated(string $value): string
    {
        return '"'.strtr($value, [
            '\\' => '\\\\',
            '"' => '\\"',
            "\n" => '\\n',
            "\r" => '\\r',
            "\t" => '\\t',
            "\v" => '\\v',
            "\f" => '\\f',
        ]).'"';
    }

    private function insidePublic(string $path): bool
    {
        $public = realpath(public_path());

        if ($public === false) {
            return false;
        }

        $dir = realpath(dirname($path));
        $resolved = ($dir === false ? dirname($path) : $dir).'/'.basename($path);

        return str_starts_with($resolved, $public.'/');
    }
}
