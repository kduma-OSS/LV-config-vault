<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Env;
use KDuma\ConfigVault\AgeEnvelope;
use KDuma\ConfigVault\AgeIdentities;
use KDuma\ConfigVault\Exporter;
use KDuma\ConfigVault\KeyManager;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\UserConfig;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;
use KDuma\ConfigVault\VaultLister;
use KDuma\ConfigVault\VaultWriter;
use KDuma\LaravelConfigVault\VaultBootstrapper;

abstract class VaultCommand extends Command
{
    /** Seconds a key command or the age envelope may take (same as the KeyResolver default). */
    private const int KEY_COMMAND_TIMEOUT = 120;

    abstract protected function perform(): int;

    public function handle(): int
    {
        try {
            return $this->perform();
        } catch (VaultException $e) {
            // one error block per line: Laravel's error component would join a multi-line message into one run-on line
            foreach (explode("\n", $e->getMessage()) as $line) {
                $this->components->error(OutputSafe::message($line));
            }

            return self::FAILURE;
        } catch (\Throwable $e) {
            // I/O failures (ErrorException etc.): class and location only, the message could carry anything
            $this->components->error(sprintf('Vault: unexpected error (%s at %s:%d), nothing else is known.', $e::class, basename($e->getFile()), $e->getLine()));

            return self::FAILURE;
        }
    }

    protected function vault(): Vault
    {
        return $this->laravel->make(Vault::class);
    }

    protected function resolver(): KeyResolver
    {
        $resolver = $this->laravel->make(KeyResolver::class);

        // The only place that turns the age envelope on: commands may wait for a PIN or touch, the application boot never does.
        if (! $resolver->hasEnvelope()) {
            $resolver->useEnvelope(new AgeEnvelope($this->vault()->directory(), new AgeIdentities(UserConfig::ignoringDotenv(app()->environmentFilePath())), self::KEY_COMMAND_TIMEOUT));
        }

        return $resolver;
    }

    /** One line before a key command or the age envelope may prompt for a PIN or a touch; silent when the key is memoized already or nothing would run. */
    protected function noteKeyResolution(string $env): void
    {
        $resolver = $this->resolver();

        if (! $resolver->isResolved($env) && $resolver->mayPrompt($env)) {
            $this->line(OutputSafe::message(sprintf('Resolving the private key for %s… the terminal or YubiKey may ask for a PIN or touch.', $env)));
        }
    }

    protected function keyManager(): KeyManager
    {
        return new KeyManager($this->vault(), $this->resolver(), $this->editor());
    }

    protected function exporter(): Exporter
    {
        return new Exporter($this->vault(), $this->resolver(), $this->editor(), Env::getRepository(), VaultBootstrapper::loadedNames());
    }

    protected function lister(): VaultLister
    {
        return new VaultLister($this->vault(), $this->resolver());
    }

    protected function writer(): VaultWriter
    {
        return new VaultWriter($this->vault(), $this->editor());
    }

    protected function editor(): VaultFileEditor
    {
        return new VaultFileEditor;
    }

    protected function envArgument(bool $mustExist = true): string
    {
        $env = (string) $this->argument('env');

        if ($env === 'default') {
            throw VaultException::invalidName('environment', $env);
        }

        if ($mustExist && ! $this->vault()->isKnownEnvironment($env)) {
            throw VaultException::unknownEnvironment($env);
        }

        return $env;
    }

    protected function variantOption(): ?string
    {
        $variant = $this->options()['variant'] ?? null; // not every vault command has --variant

        return is_string($variant) && $variant !== '' ? $variant : null;
    }
}
