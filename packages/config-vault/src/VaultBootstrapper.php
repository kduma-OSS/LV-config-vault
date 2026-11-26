<?php

declare(strict_types=1);

namespace Support\Vault;

use Dotenv\Loader\Loader;
use Dotenv\Parser\Entry;
use Dotenv\Parser\Value;
use Dotenv\Repository\RepositoryInterface;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Env;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Loads vault entries into the environment repository. Real env and .env always win.
 * Without a KeyResolver only plain entries are loaded (encrypted ones are skipped silently).
 */
final readonly class VaultBootstrapper
{
    private const array SOFT_COMMANDS = ['package:discover', 'list', 'help'];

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

        $vault = $app->make(Vault::class);

        if (! is_dir($vault->directory())) {
            return;
        }

        [$command, $argvEnv] = $app->runningInConsole() ? self::parseArgv($_SERVER['argv'] ?? []) : [null, null];

        // No guessing: Laravel would fall back to "production" here, the vault needs an explicit environment.
        $env = $argvEnv ?? self::string('APP_ENV');

        if ($env === null || ($env === 'testing' && ! self::truthy('VAULT_FORCE'))) {
            return;
        }

        // These commands never decrypt anything and must work without a key (and must not ask for it at boot):
        // vault:* manage the vault, package:discover runs in composer's post-autoload-dump, list/help/bare artisan only describe.
        $soft = $app->runningInConsole()
            && ($command === null || in_array($command, self::SOFT_COMMANDS, true) || str_starts_with($command, 'vault:'));
        $keys = $soft || self::truthy('VAULT_SKIP_ENCRYPTED') ? null : new KeyResolver($vault->directory());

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
     * The command (first non-option token) and the value of --env / --env=, in either form.
     * Other options are ignored, so a value-taking option before the command is the only thing that can fool this.
     *
     * @param  array<int|string, mixed>  $argv
     * @return array{0: string|null, 1: string|null}
     */
    private static function parseArgv(array $argv): array
    {
        $tokens = array_values(array_filter(array_slice($argv, 1), is_string(...)));
        $command = null;
        $env = null;

        foreach ($tokens as $i => $token) {
            if ($token === '--') {
                break;
            }

            if ($token === '--env' || str_starts_with($token, '--env=')) {
                $env ??= $token === '--env' ? ($tokens[$i + 1] ?? null) : substr($token, 6);
            } elseif ($command === null && $token !== '' && $token[0] !== '-' && ($tokens[$i - 1] ?? null) !== '--env') {
                $command = $token;
            }
        }

        return [$command, $env !== null && $env !== '' ? $env : null];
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

        $pending = [];

        foreach ($entries as $name => $entry) {
            if (! $entry->encrypted) {
                $pending[$name] = $entry->entry;
            } elseif ($key !== null) { // decrypted values are literal, they never interpolate
                $pending[$name] = new Entry((string) $name, Value::blank()->append($key->openEntry($entry, $env), false));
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
