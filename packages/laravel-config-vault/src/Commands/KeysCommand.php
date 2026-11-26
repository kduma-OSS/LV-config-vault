<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;
use Support\Vault\KeyPair;
use Support\Vault\Vault;
use Support\Vault\VaultException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class KeysCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:keys {env : Environment name} {--rotate : Re-encrypt every layer of the env with a new key pair} {--force : Overwrite an existing key pair without rotating (existing ciphertexts become unreadable)} {--wrap-age=* : age recipient(s); the private key is stored only as {env}.decrypt.key.age}';

    #[\Override]
    protected $description = 'Generate (or rotate) the key pair of a config vault environment';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument();
        $vault = $this->vault();
        $rotate = (bool) $this->option('rotate');
        $force = (bool) $this->option('force');
        $publicPath = $vault->publicKeyPath($env);
        $exists = is_file($publicPath);

        $recipients = array_values(array_filter(array_map(strval(...), (array) $this->option('wrap-age'))));
        $age = null;

        if ($recipients !== []) {
            foreach ($recipients as $recipient) {
                if (preg_match('/^(age1[a-z0-9]+|ssh-\S+ \S+)$/', $recipient) !== 1) {
                    $this->components->error('Invalid age recipient: '.$recipient);

                    return self::FAILURE;
                }
            }

            $age = (new ExecutableFinder)->find('age');

            if ($age === null) {
                $this->components->error('The "age" binary is not installed (https://github.com/FiloSottile/age); it is required for --wrap-age.');

                return self::FAILURE;
            }
        }

        if (($rotate || $force) && $recipients === [] && is_file($vault->directory().'/'.$env.'.decrypt.key.age')) {
            $this->components->error(sprintf('%s.decrypt.key.age would keep the old key. Pass --wrap-age again (same recipients) or delete it first.', $env));

            return self::FAILURE;
        }

        if ($rotate && ! $exists) {
            $this->components->error(sprintf('No public key for "%s" yet, nothing to rotate. Run vault:keys %s first.', $env, $env));

            return self::FAILURE;
        }

        if ($exists && ! $rotate) {
            if (! $force) {
                $this->components->error(sprintf('%s already exists. Use --rotate to re-encrypt with a new key (safe), or --force to overwrite.', basename($publicPath)));

                return self::FAILURE;
            }

            if (! $this->confirm('Overwriting the key pair makes every existing encrypted value of this environment unreadable. Continue?')) {
                $this->components->warn('Aborted.');

                return self::FAILURE;
            }
        }

        $pair = KeyPair::generate();
        $updates = $rotate ? $this->reencrypt($vault, $env, $pair) : [];
        $wrapped = $age !== null ? $this->wrapWithAge($age, $recipients, $pair) : null;

        foreach ($updates as $path => $values) {
            foreach ($values as $name => $value) {
                $this->editor()->set($path, $name, $value);
            }
        }

        $this->writeFile($publicPath, $pair->publicKey()."\n", 0644);

        $decryptPath = $vault->directory().'/'.$env.'.decrypt.key';

        if ($wrapped !== null) {
            $this->writeFile($vault->directory().'/'.$env.'.decrypt.key.age', $wrapped, 0644);

            if ($rotate && is_file($decryptPath)) {
                unlink($decryptPath);
                $this->components->warn(basename($decryptPath).' belonged to the old key pair and was removed.');
            }
        } else {
            $this->writeFile($decryptPath, $pair->secretKey()."\n", 0600);
        }

        $this->components->info(sprintf('%s key pair for "%s" written to %s.', $rotate ? 'New' : 'Generated', $env, $vault->directory()));
        $this->printInstructions($env, $pair, $wrapped !== null, $rotate, count($updates));

        return self::SUCCESS;
    }

    /**
     * Decrypts every encrypted value of the env layers and seals it with the new key. Nothing is written here.
     *
     * @return array<string, array<string, string>> path => name => new ciphertext
     */
    private function reencrypt(Vault $vault, string $env, KeyPair $new): array
    {
        $default = $vault->directory().'/default.env';

        if (is_file($default) && array_filter($this->parse($default), static fn (string $raw): bool => Vault::isEncrypted($raw)) !== []) {
            throw VaultException::invalidFile('default.env', 'it belongs to all environments and must contain plain values only; move encrypted values to {env}.env');
        }

        $files = array_values(array_unique([
            $vault->layerPath($env, null),
            ...(glob($vault->directory().'/'.$env.'.*.env') ?: []),
        ]));

        $encrypted = [];

        foreach ($files as $path) {
            if (! is_file($path)) {
                continue;
            }

            $names = array_filter($this->parse($path), static fn (string $raw): bool => Vault::isEncrypted($raw));

            if ($names !== []) {
                $encrypted[$path] = $names;
            }
        }

        if ($encrypted === []) {
            return [];
        }

        $old = $this->resolver()->resolve($env);

        if ($old === null) {
            $names = array_merge(...array_map(array_keys(...), array_values($encrypted)));

            throw VaultException::missingKey($env, array_map(strval(...), $names));
        }

        $updates = [];

        foreach ($encrypted as $path => $values) {
            foreach ($values as $name => $raw) {
                try {
                    $plain = $old->open($raw);
                } catch (VaultException) {
                    throw VaultException::cannotDecrypt((string) $name, $env);
                }

                $updates[$path][(string) $name] = KeyPair::seal($plain, $new->publicKey());
            }
        }

        return $updates;
    }

    /**
     * @return array<string, string> name => raw value
     */
    private function parse(string $path): array
    {
        try {
            $entries = (new Parser)->parse((string) file_get_contents($path));
        } catch (InvalidFileException $e) {
            throw VaultException::invalidFile(basename($path), $e->getMessage());
        }

        $values = [];

        foreach ($entries as $entry) {
            $values[$entry->getName()] = $entry->getValue()->map(static fn ($value): string => $value->getChars())->getOrElse('');
        }

        return $values;
    }

    /**
     * @param  list<string>  $recipients
     */
    private function wrapWithAge(string $age, array $recipients, KeyPair $pair): string
    {
        $command = [$age, '-e', '-a'];

        foreach ($recipients as $recipient) {
            array_push($command, '-r', $recipient);
        }

        $process = new Process($command);
        $process->setInput($pair->secretKey()."\n");
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || trim($process->getOutput()) === '') {
            throw new VaultException('Vault: age failed to encrypt the private key: '.trim($process->getErrorOutput()));
        }

        return $process->getOutput();
    }

    private function writeFile(string $path, string $content, int $mode): void
    {
        $dir = dirname($path);

        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw VaultException::invalidFile(basename($path), 'cannot create directory');
        }

        if (! touch($path) || ! chmod($path, $mode) || file_put_contents($path, $content) === false) {
            throw VaultException::invalidFile(basename($path), 'cannot write file');
        }
    }

    private function printInstructions(string $env, KeyPair $pair, bool $wrapped, bool $rotated, int $files): void
    {
        $this->newLine();
        $this->line('Private key (shown ONCE, not stored in plain text'.($wrapped ? '' : ' except '.$env.'.decrypt.key').'):');
        $this->line('  '.$pair->secretKey());
        $this->newLine();

        if ($wrapped) {
            $this->components->warn(sprintf('The private key is stored only encrypted in %s.decrypt.key.age. Put the key above into Forge/Cloud as VAULT_DECRYPTION_KEY now, then discard it.', $env));
            $this->line(sprintf('Local use: VAULT_DECRYPTION_KEY_COMMAND="age -d -i <identity> vault/%s.decrypt.key.age"', $env));
        } else {
            $this->line(sprintf('Servers: set VAULT_DECRYPTION_KEY to the key above (Forge Environment / Cloud Secret). vault/%s.decrypt.key is gitignored, never commit it.', $env));
        }

        if ($rotated) {
            $this->newLine();
            $this->line(sprintf('Re-encrypted %d file(s). Old ciphertexts and the new key are incompatible with the old ones: commit/deploy the vault files and update VAULT_DECRYPTION_KEY on servers at the same time.', $files));
        }
    }
}
