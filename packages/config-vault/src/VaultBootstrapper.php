<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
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
    /** Commands that never need decrypted values and must work without a key (and must not ask for it at boot). */
    private const array SOFT_COMMANDS = ['config:clear', 'optimize:clear', 'vendor:publish', 'package:discover', 'list', 'help'];

    public function __construct(
        private Vault $vault,
        private RepositoryInterface $repository,
        private ?KeyResolver $keys = null,
    ) {}

    public static function boot(Application $app): void
    {
        $console = $app->runningInConsole();
        $input = $console ? new ArgvInput : null;
        $command = $console ? self::commandName($_SERVER['argv'] ?? []) : null;

        // Test runners must never see the vault (a parent process may set any APP_ENV).
        if ($command === 'test' || $command === 'dusk' || str_starts_with((string) $command, 'dusk:')) {
            return;
        }

        // vault:* commands work on the files, never on the loaded vault. With cached config Laravel skips .env,
        // so it is loaded here to make VAULT_DECRYPTION_KEY from it visible.
        if ($command !== null && str_starts_with($command, 'vault:')) {
            if ($app->configurationIsCached()) {
                self::loadDotenv($app, $input);
            }

            return;
        }

        if ($app->configurationIsCached()) {
            return;
        }

        $vault = $app->make(Vault::class);

        if (! is_dir($vault->directory())) {
            return;
        }

        // Exact command names only (abbreviations are not resolved). Bare artisan, --help and -h only describe.
        $soft = $input !== null && ($command === null || in_array($command, self::SOFT_COMMANDS, true) || self::wantsHelp($_SERVER['argv'] ?? []));
        $variant = self::string('VAULT_VARIANT');

        try {
            // No guessing: Laravel would fall back to "production" here, the vault needs an explicit environment.
            $argvEnv = $input?->getParameterOption('--env');
            $env = is_string($argvEnv) && $argvEnv !== '' ? $argvEnv : self::string('APP_ENV');

            if ($env === null && $soft) {
                return;
            }

            if ($env === null) {
                throw VaultException::missingEnvironment();
            }

            if ($env === 'testing' && ! self::truthy('VAULT_FORCE')) {
                return;
            }

            if (self::truthy('VAULT_SKIP_ENCRYPTED') && in_array($command, ['config:cache', 'optimize'], true)) {
                throw VaultException::unencryptedCache();
            }

            if (! $soft) {
                $vault->assertLoadable($env, $variant);
            }

            $keys = $soft || self::truthy('VAULT_SKIP_ENCRYPTED') ? null : $app->make(KeyResolver::class);

            (new self($vault, Env::getRepository(), $keys))->load($env, $variant);
        } catch (VaultException $e) {
            self::writeErrorAndDie($e);
        }
    }

    /**
     * -h or --help as whole tokens, before a "--" separator.
     *
     * @param  array<int|string, mixed>  $argv
     */
    private static function wantsHelp(array $argv): bool
    {
        foreach (array_slice($argv, 1) as $token) {
            if ($token === '--') {
                return false;
            }

            if ($token === '-h' || $token === '--help') {
                return true;
            }
        }

        return false;
    }

    /**
     * The command: the first token that is not an option (nor the value of a space-separated --env).
     *
     * @param  array<int|string, mixed>  $argv
     */
    private static function commandName(array $argv): ?string
    {
        $skip = false;

        foreach (array_slice($argv, 1) as $token) {
            if ($skip) {
                $skip = false;
            } elseif ($token === '--env') {
                $skip = true;
            } elseif (is_string($token) && $token !== '' && $token[0] !== '-') {
                return $token;
            }
        }

        return null;
    }

    /** Same choice as LoadEnvironmentVariables::checkForSpecificEnvironmentFile(): .env.{--env or APP_ENV} if it exists, else .env. */
    private static function loadDotenv(Application $app, ?ArgvInput $input): void
    {
        $file = $app->environmentFile();
        $argvEnv = $input?->hasParameterOption('--env') ? $input->getParameterOption('--env') : null;

        foreach ([$argvEnv, Env::get('APP_ENV')] as $env) {
            if (is_string($env) && $env !== '' && is_file($app->environmentPath().DIRECTORY_SEPARATOR.$file.'.'.$env)) {
                $file .= '.'.$env;

                break;
            }
        }

        try {
            Dotenv::create(Env::getRepository(), $app->environmentPath(), $file)->safeLoad();
        } catch (InvalidFileException $e) {
            self::writeErrorAndDie($e);
        }
    }

    /**
     * Config is not loaded yet, so the exception handler cannot render anything useful.
     * Mirrors LoadEnvironmentVariables::writeErrorAndDie().
     */
    private static function writeErrorAndDie(\Throwable $e): never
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
            $this->vault->entries($env, $variant),
            fn (VaultEntry $entry): bool => ! $this->repository->has($entry->name),
        );

        $secrets = $this->keys === null ? [] : $this->vault->decrypt($env, array_filter($entries, static fn (VaultEntry $entry): bool => $entry->encrypted), $this->keys);
        $pending = [];

        foreach ($entries as $name => $entry) {
            if (! $entry->encrypted) {
                $pending[$name] = $entry->entry;
            } elseif (array_key_exists($name, $secrets)) { // decrypted values are literal, they never interpolate
                $pending[$name] = new Entry((string) $name, Value::blank()->append($secrets[$name], false));
            }
        }

        $loaded = [];
        $loader = new Loader;

        // An entry waits while a ${VAR} it references is still to be loaded from the vault (it may come from another layer).
        // Cycles make no progress: whatever is left is loaded as it is.
        while ($pending !== []) {
            $ready = array_filter($pending, fn (Entry $entry): bool => array_intersect_key(array_flip($this->references($entry)), $pending) === []);
            $ready = $ready === [] ? $pending : $ready;

            $loader->load($this->repository, array_values($ready));
            $pending = array_diff_key($pending, $ready);
            array_push($loaded, ...array_map(strval(...), array_keys($ready)));
        }

        return $loaded;
    }

    /**
     * Names of the variables the value references with ${NAME} (not counting itself), found the way phpdotenv's Resolver does.
     *
     * @return list<string>
     */
    private function references(Entry $entry): array
    {
        $value = $entry->getValue()->getOrElse(null);

        if (! $value instanceof Value) {
            return [];
        }

        $names = [];

        foreach ($value->getVars() as $position) {
            if (preg_match('/\A\$\{([a-zA-Z0-9_.]+)\}/', mb_substr($value->getChars(), $position, null, 'UTF-8'), $m) === 1 && $m[1] !== $entry->getName()) {
                $names[] = $m[1];
            }
        }

        return $names;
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
