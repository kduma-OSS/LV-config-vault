<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class SetCommand extends VaultCommand
{
    use ReadsVariant;

    #[\Override]
    protected $signature = 'vault:set {env : Environment name} {key : Variable name (A-Z, 0-9, _)} {value? : Value (prefer stdin or the prompt, an argument lands in shell history)} {--variant= : Server variant layer} {--plain : Store the value unencrypted} {--allow-empty : Accept an empty value}';

    #[\Override]
    protected $description = 'Set a value in the config vault (encrypted with the public key unless --plain)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $name = (string) $this->argument('key');

        if (preg_match('/^[A-Z_][A-Z0-9_]*\z/', $name) !== 1) {
            $this->components->error('Invalid key name, expected /^[A-Z_][A-Z0-9_]*$/.');

            return self::FAILURE;
        }

        $plain = (bool) $this->option('plain');
        $vault = $this->vault();
        $path = $vault->layerPath($env, $this->variantOption());

        $value = $this->readValue($name, $plain);

        if ($value === '' && ! $this->option('allow-empty')) {
            $this->components->error('Empty value rejected (nothing was read from the argument, stdin or the prompt). Pass --allow-empty to store an empty value.');

            return self::FAILURE;
        }

        if ($plain && str_starts_with($value, 'vault:')) {
            $this->components->error('A plain value must not start with "vault:" (that prefix marks encrypted values); drop --plain to encrypt it.');

            return self::FAILURE;
        }

        $stored = $plain ? $value : $vault->encrypt($env, $name, $value);
        $this->editor()->set($path, $name, $stored);

        $this->components->info(sprintf('%s %s in %s.', $name, $plain ? 'set (plain)' : 'set (encrypted)', basename($path)));
        $this->reportOverlap($env, $name, $path);

        return self::SUCCESS;
    }

    private function readValue(string $name, bool $plain): string
    {
        $argument = $this->argument('value');

        if (is_string($argument)) {
            if (! $plain) {
                $this->components->warn('The value was passed as an argument and may end up in your shell history; prefer stdin or the prompt.');
            }

            return $argument;
        }

        $stdin = $this->stdin();

        if ($stdin !== null) {
            $input = (string) stream_get_contents($stdin);

            return preg_replace('/\r?\n\z/', '', $input, 1) ?? $input;
        }

        $label = 'Value for '.$name;

        return $plain ? text($label) : password($label);
    }

    /**
     * The stream to read the value from, or null when stdin is a terminal (then the prompt is used).
     *
     * @return resource|null
     */
    protected function stdin()
    {
        return defined('STDIN') && ! stream_isatty(STDIN) ? STDIN : null;
    }

    private function reportOverlap(string $env, string $name, string $target): void
    {
        $vault = $this->vault();
        $editor = $this->editor();
        $base = $vault->layerPath($env, null);
        $variants = array_filter(
            glob($vault->directory().'/'.$env.'.*.env') ?: [],
            static fn (string $file): bool => $file !== $base,
        );

        $lower = [$vault->defaultPath()];
        $higher = [];

        if ($target === $base) {
            $higher = $variants;
        } else {
            $lower[] = $base;
        }

        foreach ($lower as $file) {
            if ($file !== $target && is_file($file) && $editor->get($file, $name) !== null) {
                $this->components->twoColumnDetail('Overrides the value from', basename($file));
            }
        }

        foreach ($higher as $file) {
            if ($file !== $target && $editor->get($file, $name) !== null) {
                $this->components->twoColumnDetail('Shadowed by the value in', basename($file));
            }
        }
    }
}
