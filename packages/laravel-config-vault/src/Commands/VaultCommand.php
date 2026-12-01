<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Env;
use KDuma\ConfigVault\Exporter;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Signing\ManifestHint;
use KDuma\ConfigVault\Signing\ManifestVerifier;
use KDuma\ConfigVault\Signing\SignaturePolicy;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;
use KDuma\ConfigVault\VaultLister;
use KDuma\ConfigVault\VaultWriter;
use KDuma\LaravelConfigVault\ConfigVault;
use KDuma\LaravelConfigVault\VaultBootstrapper;
use Symfony\Component\Console\Output\OutputInterface;

abstract class VaultCommand extends Command
{
    abstract protected function perform(): int;

    public function handle(): int
    {
        try {
            return $this->perform();
        } catch (VaultException $e) {
            // one error block per line: Laravel's error component would join a multi-line message into one run-on line
            foreach (explode("\n", $e->getMessage()) as $line) {
                $this->writeError(OutputSafe::message($line));
            }

            return self::FAILURE;
        } catch (\Throwable $e) {
            // I/O failures (ErrorException etc.): class and location only, the message could carry anything
            $this->writeError(sprintf('Vault: unexpected error (%s at %s:%d), nothing else is known.', $e::class, basename($e->getFile()), $e->getLine()));

            return self::FAILURE;
        }
    }

    /** One error block of handle(); a command whose stdout is data (vault:export) writes it to stderr instead. */
    protected function writeError(string $line): void
    {
        $this->components->error($line);
    }

    protected function vault(): Vault
    {
        return $this->laravel->make(Vault::class);
    }

    protected function resolver(): KeyResolver
    {
        return $this->laravel->make(KeyResolver::class);
    }

    protected function policy(): SignaturePolicy
    {
        return $this->laravel->make(SignaturePolicy::class);
    }

    /**
     * Applies VAULT_SIGNATURE_MODE to the environment before it is decrypted or exported. Warn mode prints to stderr
     * (stdout stays the pure export); Enforce throws a VaultException, which handle() turns into an error.
     */
    protected function verifySignature(string $env, ?Vault $vault = null): void
    {
        // with a (frozen) vault: the policy reads exactly the bytes the caller goes on to load
        $policy = $vault instanceof Vault ? ConfigVault::policy($vault) : $this->policy();

        $policy->check($env, function (string $message): void {
            $this->output->getErrorStyle()->writeln('[config-vault] '.OutputSafe::clean($message), OutputInterface::OUTPUT_RAW);
        });
    }

    /**
     * Trust-free hint (never "signed") for the signature file of each given environment that has a vault/{env}.sig; take it before a write.
     *
     * @param  list<string>  $envs
     * @return array<string, ManifestHint>
     */
    protected function signatureHints(array $envs): array
    {
        $hints = [];

        try {
            $verifier = new ManifestVerifier($this->vault());

            foreach ($envs as $env) {
                if (is_file($this->vault()->signaturePath($env))) {
                    $hints[$env] = $verifier->hint($env);
                }
            }
        } catch (\Throwable) {
            // a note is a courtesy, never a reason to fail
        }

        return $hints;
    }

    /**
     * After a write: tells about every environment whose signature was in step with the files before and is out of step now.
     *
     * @param  list<string>  $envs  every environment the write can affect (all of them for default.env and config.json)
     * @param  array<string, ManifestHint>  $before  {@see self::signatureHints()} taken before the write
     */
    protected function noteStaleSignatures(array $envs, array $before): void
    {
        try {
            foreach ($this->signatureHints(array_values(array_filter($envs, static fn (string $env): bool => ($before[$env] ?? null) === ManifestHint::InStep))) as $env => $status) {
                if ($status === ManifestHint::OutOfStep) {
                    $this->components->warn(OutputSafe::message(sprintf('vault/%s.sig no longer matches the vault; review and run `config-vault sign %s` (or Sign in `config-vault edit` / `tui`).', $env, $env)));
                }
            }
        } catch (\Throwable) {
            // never fails the command
        }
    }

    /** One line before a key command may prompt for a PIN or a touch; silent when the key is memoized already or nothing would run. */
    protected function noteKeyResolution(string $env): void
    {
        $resolver = $this->resolver();

        if (! $resolver->isResolved($env) && $resolver->mayPrompt($env)) {
            $this->noteLine(OutputSafe::message(sprintf('Resolving the private key for %s… the terminal or YubiKey may ask for a PIN or touch.', $env)));
        }
    }

    /** An informational line; a command whose stdout is data writes it elsewhere. */
    protected function noteLine(string $line): void
    {
        $this->line($line);
    }

    protected function exporter(?Vault $vault = null): Exporter
    {
        return new Exporter($vault ?? $this->vault(), $this->resolver(), $this->editor(), Env::getRepository(), VaultBootstrapper::loadedNames());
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
