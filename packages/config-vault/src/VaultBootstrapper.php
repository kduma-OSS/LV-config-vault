<?php

declare(strict_types=1);

namespace Support\Vault;

use Dotenv\Loader\Loader;
use Dotenv\Parser\Entry;
use Dotenv\Parser\Value;
use Dotenv\Repository\RepositoryInterface;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Env;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Loads vault entries into the environment repository. Real env and .env always win.
 * Without a KeyResolver only plain entries are loaded (encrypted ones are skipped silently).
 */
final readonly class VaultBootstrapper
{
    public function __construct(
        private string $directory,
        private RepositoryInterface $repository,
        private ?KeyResolver $keys = null,
    ) {}

    public static function boot(Application $app): void
    {
        if ($app->configurationIsCached()) {
            return;
        }

        $vault = Vault::forApplication($app);

        if (! is_dir($vault->directory())) {
            return;
        }

        $console = $app->runningInConsole();
        $input = $console ? new ArgvInput : null;
        $env = $input?->hasParameterOption('--env') ? $input->getParameterOption('--env') : null;

        // No guessing: Laravel would fall back to "production" here, the vault needs an explicit environment.
        $env = is_string($env) && $env !== '' ? $env : self::string('APP_ENV');

        if ($env === null || ($env === 'testing' && ! self::truthy('VAULT_FORCE'))) {
            return;
        }

        // vault:* commands manage the vault and must work without a key (and must not ask for it at boot).
        $command = $input?->getFirstArgument();
        $plainOnly = self::truthy('VAULT_SKIP_ENCRYPTED') || (is_string($command) && str_starts_with($command, 'vault:'));
        $keys = $plainOnly ? null : new KeyResolver($vault->directory());

        if ($keys !== null) {
            $app->instance(KeyResolver::class, $keys);
        }

        try {
            (new self($vault->directory(), Env::getRepository(), $keys))->load($env, self::string('VAULT_VARIANT'));
        } catch (VaultException $e) {
            self::writeErrorAndDie($e);
        }
    }

    /**
     * Config is not loaded yet, so the exception handler cannot render anything useful.
     * Mirrors LoadEnvironmentVariables::writeErrorAndDie().
     */
    private static function writeErrorAndDie(VaultException $e): never
    {
        $output = (new ConsoleOutput)->getErrorOutput();

        $output->writeln('The config vault cannot be loaded!');
        $output->writeln($e->getMessage());

        http_response_code(500);

        exit(1);
    }

    /**
     * @return list<string> names of the loaded entries
     */
    public function load(string $env, ?string $variant): array
    {
        $entries = array_filter(
            (new Vault($this->directory))->entries($env, $variant),
            fn (VaultEntry $entry): bool => ! $this->repository->has($entry->name),
        );

        $encrypted = array_filter($entries, static fn (VaultEntry $entry): bool => $entry->encrypted);
        $key = null;

        if ($encrypted !== [] && $this->keys !== null) {
            $key = $this->keys->resolve($env);

            if ($key === null) {
                throw VaultException::missingKey($env, array_keys($encrypted));
            }
        }

        $toLoad = [];

        foreach ($entries as $name => $entry) {
            if (! $entry->encrypted) {
                $toLoad[] = $entry->entry;
            } elseif ($key !== null) {
                $toLoad[] = new Entry((string) $name, Value::blank()->append($key->openEntry($entry, $env), false));
            }
        }

        (new Loader)->load($this->repository, $toLoad);

        return array_map(static fn (Entry $entry): string => $entry->getName(), $toLoad);
    }

    private static function string(string $key): ?string
    {
        $value = Env::get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function truthy(string $key): bool
    {
        return filter_var(Env::get($key), FILTER_VALIDATE_BOOLEAN);
    }
}
