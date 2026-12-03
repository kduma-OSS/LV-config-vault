<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Env;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Signing\SignaturePolicy;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultLoader;
use KDuma\LaravelConfigVault\Commands\OutputSafe;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Laravel boot policy of the vault: which commands and environments load it, how errors are reported.
 * The loading itself is {@see VaultLoader}; real env and .env always win.
 */
final class VaultBootstrapper
{
    /**
     * Commands that must work without a key and never ask for one at boot. They decrypt only with a key from a source
     * that never prompts (the environment, vault/{env}.decrypt.key); a key that does not work is a warning, not a failure.
     */
    private const array SOFT_COMMANDS = ['config:clear', 'optimize:clear', 'vendor:publish', 'package:discover', 'list', 'help'];

    /**
     * Names this process loaded from a vault into the (process-wide) Env repository. They are not real environment
     * overrides, so exports must ignore them. Static like the repository: a second boot finds them already set.
     *
     * @var list<string>
     */
    private static array $loadedNames = [];

    /** Env marker listing the names loaded from a vault by this process or its ancestors. */
    public const string MARKER = 'VAULT_LOADED';

    /**
     * Names loaded from a vault by this process or an ancestor. The static list covers this process; the
     * VAULT_LOADED marker covers ancestors: the boot writes the values into $_SERVER/$_ENV/putenv, so a child
     * process (e.g. a worker running `php artisan vault:export staging`) inherits them as if they were real
     * environment values. The child skips vault loading for vault:* commands and has an empty static list, so
     * without the marker it would take another environment's secrets for overrides.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function loadedNames(): array
    {
        $inherited = array_map(trim(...), explode(',', (string) Env::get(self::MARKER)));

        return array_values(array_unique([...self::$loadedNames, ...array_filter($inherited, static fn (string $name): bool => $name !== '')]));
    }

    /** @internal for tests */
    public static function forgetLoadedNames(): void
    {
        self::$loadedNames = [];
        self::writeMarker(null);
    }

    /**
     * Written to $_SERVER, $_ENV and putenv directly: the immutable Env repository cannot overwrite a value
     * inherited from a parent, and the union with the inherited marker has to replace it.
     */
    private static function writeMarker(?string $value): void
    {
        if ($value === null) {
            unset($_SERVER[self::MARKER], $_ENV[self::MARKER]);
            putenv(self::MARKER);

            return;
        }

        $_SERVER[self::MARKER] = $_ENV[self::MARKER] = $value;
        putenv(self::MARKER.'='.$value);
    }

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

        if (! $vault->exists()) {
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

            // One snapshot of this environment for the whole boot: the signature is verified over, and the values are loaded
            // from, the same bytes (a deploy replacing a layer in between must not get an unverified version loaded, or
            // cached by config:cache). The policy is the container's (a custom binding is honoured), over the snapshot.
            $vault = $vault->frozen($env);

            if (! $soft) {
                $vault->assertLoadable($env, $variant);
            }

            if (! self::signatureAllowsLoad($app->make(SignaturePolicy::class)->withVault($vault), $env, $soft, $console)) {
                return;
            }

            $keys = match (true) {
                self::truthy('VAULT_SKIP_ENCRYPTED') => null,
                $soft => self::softKeys($app->make(KeyResolver::class), $env, $console),
                default => $app->make(KeyResolver::class),
            };

            try {
                $loaded = (new VaultLoader($vault, Env::getRepository(), $keys))->load($env, $variant);
            } catch (VaultException $e) {
                if (! $soft || $keys === null) {
                    throw $e;
                }

                // Decryption precedes any write to the repository, so nothing is half-loaded: redo it with plain values only.
                self::warn($e->getMessage().' Encrypted values are not loaded.', $console);
                $loaded = (new VaultLoader($vault, Env::getRepository(), null))->load($env, $variant);
            }

            self::$loadedNames = array_values(array_unique([...self::$loadedNames, ...$loaded]));

            if (($names = self::loadedNames()) !== []) {
                self::writeMarker(implode(',', $names));
            }
        } catch (VaultException $e) {
            self::writeErrorAndDie($e);
        }
    }

    /**
     * The resolver for a soft command, or null (plain values only): a key from a source that may prompt (a key command)
     * is never used, a missing key is silent, a key that does not work is a warning.
     */
    private static function softKeys(KeyResolver $keys, string $env, bool $console): ?KeyResolver
    {
        if ($keys->mayPrompt($env)) {
            return null;
        }

        try {
            return $keys->resolve($env) !== null ? $keys : null; // memoized: the loader does not resolve again
        } catch (VaultException $e) {
            self::warn($e->getMessage().' Encrypted values are not loaded.', $console);

            return null;
        }
    }

    /**
     * VAULT_SIGNATURE_MODE, before anything of the vault is loaded (also with VAULT_SKIP_ENCRYPTED).
     * Normal path: an Enforce failure or an invalid mode throws (the caller dies). Soft path (commands that only
     * describe, never fail on a missing key): the failure is a warning and the vault is not loaded.
     *
     * @return bool false: skip the load (soft path only)
     *
     * @throws VaultException
     */
    private static function signatureAllowsLoad(SignaturePolicy $policy, string $env, bool $soft, bool $console): bool
    {
        try {
            $policy->check($env, static fn (string $message) => self::warn($message, $console));
        } catch (VaultException $e) {
            if (! $soft) {
                throw $e;
            }

            self::warn($e->getMessage().' The vault is not loaded.', $console);

            return false;
        }

        return true;
    }

    /** A non-fatal message: stderr in a console, the error log otherwise. */
    private static function warn(string $message, bool $console): void
    {
        $message = '[config-vault] '.OutputSafe::clean($message);

        if ($console) {
            (new ConsoleOutput)->getErrorOutput()->writeln($message, OutputInterface::OUTPUT_RAW);

            return;
        }

        error_log($message);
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
        // raw: the message can carry repository-controlled text, so no console tags and no control characters
        $output->writeln(OutputSafe::clean($e->getMessage()), OutputInterface::OUTPUT_RAW);

        http_response_code(500);

        exit(1);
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
