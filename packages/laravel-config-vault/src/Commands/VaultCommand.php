<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

use Illuminate\Console\Command;
use Support\Vault\KeyPair;
use Support\Vault\KeyResolver;
use Support\Vault\Vault;
use Support\Vault\VaultEntry;
use Support\Vault\VaultException;
use Support\Vault\VaultFileEditor;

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

    protected function envArgument(): string
    {
        $env = (string) $this->argument('env');

        if ($env === 'default') {
            throw VaultException::invalidName('environment', $env);
        }

        return $env;
    }

    /**
     * Decrypts the encrypted entries; the key is needed only when there are any.
     *
     * @param  array<string, VaultEntry>  $entries
     * @return array<string, string> name => plaintext value
     */
    protected function decryptAll(string $env, array $entries): array
    {
        $encrypted = array_filter($entries, static fn (VaultEntry $e): bool => $e->encrypted);
        $key = null;

        if ($encrypted !== []) {
            $key = $this->resolver()->resolve($env);

            if ($key === null) {
                throw VaultException::missingKey($env, array_keys($encrypted));
            }
        }

        $values = [];

        foreach ($entries as $name => $entry) {
            $values[$name] = $this->decryptEntry($key, $env, $entry);
        }

        return $values;
    }

    protected function decryptEntry(?KeyPair $key, string $env, VaultEntry $entry): string
    {
        if (! $entry->encrypted) {
            return $entry->rawValue;
        }

        return $key !== null ? $key->openEntry($entry, $env) : throw VaultException::missingKey($env, [$entry->name]);
    }
}
