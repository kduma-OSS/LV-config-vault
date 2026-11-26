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
 */
final readonly class VaultBootstrapper
{
    public function __construct(
        private string $directory,
        private RepositoryInterface $repository,
        private KeyResolver $keys,
        private bool $skipEncrypted = false,
        private bool $tolerateMissingKey = false,
    ) {}

    public static function boot(Application $app): void
    {
        if ($app->configurationIsCached()) {
            return;
        }

        $directory = $app->basePath('vault');

        if (! is_dir($directory)) {
            return;
        }

        $console = $app->runningInConsole();
        $env = null;

        if ($console && ($input = new ArgvInput)->hasParameterOption('--env')) {
            $env = $input->getParameterOption('--env');
        }

        $env = is_string($env) && $env !== '' ? $env : (self::string('APP_ENV') ?? 'production');

        if ($env === 'testing' && ! self::truthy('VAULT_FORCE')) {
            return;
        }

        $command = $_SERVER['argv'][1] ?? null;

        try {
            (new self(
                $directory,
                Env::getRepository(),
                new KeyResolver($directory),
                self::truthy('VAULT_SKIP_ENCRYPTED'),
                $console && is_string($command) && str_starts_with($command, 'vault:'),
            ))->load($env, self::string('VAULT_VARIANT'));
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

        if ($encrypted !== []) {
            $key = $this->skipEncrypted ? null : $this->keys->resolve($env);

            if ($key === null && ! $this->skipEncrypted && ! $this->tolerateMissingKey) {
                throw VaultException::missingKey($env, array_keys($encrypted));
            }
        } else {
            $key = null;
        }

        $toLoad = [];

        foreach ($entries as $name => $entry) {
            if (! $entry->encrypted) {
                $toLoad[] = $entry->entry;

                continue;
            }

            if ($key === null) {
                continue;
            }

            try {
                $plain = $key->open($entry->rawValue);
            } catch (VaultException) {
                throw VaultException::cannotDecrypt((string) $name, $env);
            }

            $toLoad[] = new Entry((string) $name, Value::blank()->append($plain, false));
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
