<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use Illuminate\Console\Command;
use KDuma\LaravelConfigVault\KeyResolver;
use KDuma\LaravelConfigVault\Vault;
use KDuma\LaravelConfigVault\VaultException;
use KDuma\LaravelConfigVault\VaultFileEditor;

abstract class VaultCommand extends Command
{
    abstract protected function perform(): int;

    public function handle(): int
    {
        try {
            return $this->perform();
        } catch (VaultException $e) {
            $this->components->error($e->getMessage());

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
        return $this->laravel->make(KeyResolver::class);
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
