<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class SetCommand extends VaultCommand
{
    use ReadsVariant;

    #[\Override]
    protected $signature = 'vault:set {env : Environment name} {key : Variable name (A-Z, 0-9, _)} {value? : Value (prefer stdin or the prompt, an argument lands in shell history)} {--variant= : Server variant layer} {--plain : Store the value unencrypted}';

    #[\Override]
    protected $description = 'Set a value in the config vault (encrypted with the public key unless --plain)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $name = (string) $this->argument('key');

        if (preg_match('/^[A-Z_][A-Z0-9_]*$/', $name) !== 1) {
            $this->components->error('Invalid key name, expected /^[A-Z_][A-Z0-9_]*$/.');

            return self::FAILURE;
        }

        $plain = (bool) $this->option('plain');
        $vault = $this->vault();
        $path = $vault->layerPath($env, $this->variantOption());

        $value = $this->readValue($name, $plain);

        $stored = $plain ? $value : $vault->encrypt($env, $value);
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

        if ($this->stdinIsPiped()) {
            $input = (string) stream_get_contents(STDIN);

            return preg_replace('/\r?\n\z/', '', $input, 1) ?? $input;
        }

        $label = 'Value for '.$name;

        return $plain ? text($label) : password($label);
    }

    private function stdinIsPiped(): bool
    {
        return ! $this->laravel->runningUnitTests() && defined('STDIN') && ! stream_isatty(STDIN);
    }

    private function reportOverlap(string $env, string $name, string $target): void
    {
        $vault = $this->vault();
        $editor = $this->editor();
        $base = $vault->layerPath($env, null);
        $variants = array_filter(
            glob($this->vaultDirectory().'/'.$env.'.*.env') ?: [],
            static fn (string $file): bool => $file !== $base,
        );

        $lower = [$this->vaultDirectory().'/default.env'];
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
