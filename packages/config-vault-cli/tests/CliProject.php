<?php

declare(strict_types=1);

namespace Tests;

use Symfony\Component\Process\Process;

/** A throwaway project directory and a way to run the CLI in it, as a user would. */
final class CliProject
{
    public readonly string $directory;

    /** XDG_CONFIG_HOME of every run: the user config of the developer running the tests is never read. */
    public readonly string $configHome;

    /** @param string|null $binary Script or PHAR to run; default: the entry script of this checkout */
    public function __construct(private readonly ?string $binary = null)
    {
        $directory = sys_get_temp_dir().'/config-vault-cli-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700, true);

        $this->directory = (string) realpath($directory);
        $this->configHome = $this->directory.'-xdg';
    }

    public function __destruct()
    {
        self::remove($this->directory);

        if (is_dir($this->configHome)) {
            self::remove($this->configHome);
        }
    }

    public function path(string $relative = ''): string
    {
        return $relative === '' ? $this->directory : $this->directory.'/'.$relative;
    }

    public function write(string $relative, string $contents): void
    {
        if (! is_dir(dirname($this->path($relative)))) {
            mkdir(dirname($this->path($relative)), 0700, true);
        }

        file_put_contents($this->path($relative), $contents);
    }

    public function read(string $relative): string
    {
        return (string) file_get_contents($this->path($relative));
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string|false>  $env  false removes the variable
     */
    public function run(array $arguments, array $env = [], ?string $input = null, ?string $cwd = null): CliResult
    {
        $binary = $this->binary ?? dirname(__DIR__).'/config-vault';

        $process = new Process(
            [PHP_BINARY, '-d', 'error_reporting=-1', $binary, '--no-ansi', '--no-interaction', ...$arguments],
            $cwd ?? $this->directory,
            // a vault key or variant of the machine running the tests must not leak in
            $env + ['XDG_CONFIG_HOME' => $this->configHome, 'APP_ENV' => false, 'VAULT_VARIANT' => false, 'VAULT_DECRYPTION_KEY' => false, 'VAULT_DECRYPTION_KEY_DEV' => false, 'VAULT_DECRYPTION_KEY_COMMAND_DEV' => false],
            $input ?? '',
            60,
        );
        $process->run();

        return new CliResult($process->getExitCode() ?? -1, $process->getOutput(), $process->getErrorOutput());
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path.'/'.$entry);
            }
        }

        rmdir($path);
    }
}
