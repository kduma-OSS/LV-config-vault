<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\LaravelConfigVault\Vault;
use KDuma\LaravelConfigVault\VaultException;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class SetCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:set {env : Environment name} {key : Variable name (A-Z, 0-9, _)} {value? : Value (prefer stdin or the prompt, an argument lands in shell history)} {--variant= : Server variant layer} {--plain : Store the value unencrypted (as a literal, no ${VAR} references)} {--create : With --plain, allow creating a new environment} {--allow-empty : Accept an empty value}';

    #[\Override]
    protected $description = 'Set a value in the config vault (encrypted with the public key unless --plain)';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument(mustExist: false);
        $name = (string) $this->argument('key');

        if (preg_match('/^[A-Z_][A-Z0-9_]*\z/', $name) !== 1) {
            $this->components->error('Invalid key name, expected /^[A-Z_][A-Z0-9_]*$/.');

            return self::FAILURE;
        }

        $plain = (bool) $this->option('plain');

        if (! $plain && Vault::isPublicName($name)) {
            $this->components->error(Vault::publicNameMessage($name));

            return self::FAILURE;
        }

        $vault = $this->vault();
        $path = $vault->layerPath($env, $this->variantOption());

        if ($plain && ! $this->option('create') && ! $vault->isKnownEnvironment($env)) {
            throw VaultException::unknownEnvironment($env);
        }

        if (! $plain) {
            $vault->publicKey($env); // fail before asking for the value
        }

        $value = $this->readValue($name, $plain);

        if ($value === '' && ! $this->option('allow-empty')) {
            $this->components->error('Empty value rejected (nothing was read from the argument, stdin or the prompt). Pass --allow-empty to store an empty value.');

            return self::FAILURE;
        }

        if ($plain && str_starts_with($value, 'vault:')) {
            $this->components->error('A plain value must not start with "vault:" (that prefix marks encrypted values); drop --plain to encrypt it.');

            return self::FAILURE;
        }

        if (! is_dir($vault->directory())) {
            $vault->ensureGitignore();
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
        $default = $vault->defaultPath();
        $base = $vault->layerPath($env, null);

        // default.env and the base layer sit below a variant, a variant sits above the base layer
        foreach (array_filter([$default, ...$vault->environmentLayerPaths($env)], is_file(...)) as $path) {
            if ($path === $target || ! array_key_exists($name, $vault->readLayer($path))) {
                continue;
            }

            if ($path === $default || $path === $base) {
                $this->components->twoColumnDetail('Overrides the value from', basename($path));
            } elseif ($target === $base) {
                $this->components->twoColumnDetail('Shadowed by the value in', basename($path));
            }
        }
    }
}
