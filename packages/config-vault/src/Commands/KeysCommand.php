<?php

declare(strict_types=1);

namespace KDuma\LaravelConfigVault\Commands;

use KDuma\LaravelConfigVault\AtomicFile;
use KDuma\LaravelConfigVault\KeyPair;
use KDuma\LaravelConfigVault\KeyResolver;
use KDuma\LaravelConfigVault\Vault;
use KDuma\LaravelConfigVault\VaultEntry;
use KDuma\LaravelConfigVault\VaultException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class KeysCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'vault:keys {env : Environment name} {--rotate : Re-encrypt every layer of the env with a new key pair} {--force : Overwrite an existing key pair without rotating (existing ciphertexts become unreadable)} {--wrap-age=* : age recipient(s); the private key is stored only as {env}.decrypt.key.age (and printed once)} {--show : Print the private key (always printed with --wrap-age)}';

    #[\Override]
    protected $description = 'Generate (or rotate) the key pair of a config vault environment';

    #[\Override]
    protected function perform(): int
    {
        $env = $this->envArgument(mustExist: false);
        $vault = $this->vault();
        $rotate = (bool) $this->option('rotate');
        $force = (bool) $this->option('force');
        $publicPath = $vault->publicKeyPath($env);
        $exists = is_file($publicPath);

        $recipients = array_values(array_filter(array_map(strval(...), (array) $this->option('wrap-age'))));
        $age = null;

        if ($recipients !== []) {
            foreach ($recipients as $recipient) {
                if (preg_match('/^(age1[a-z0-9]+|ssh-\S+ \S+)\z/', $recipient) !== 1) {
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
        $decryptPath = $vault->directory().'/'.$env.'.decrypt.key';
        $agePath = $decryptPath.'.age';

        // Everything is computed first; the files are then written one by one: private key, layers, public key.
        $layers = $rotate ? $this->reencrypt($vault, $env, $pair) : [];
        $wrapped = $age !== null ? $this->wrapWithAge($age, $recipients, $pair) : null;
        $files = [
            $wrapped !== null ? [$agePath, $wrapped, 0644] : [$decryptPath, $pair->secretKey()."\n", 0600],
            ...array_map(static fn (string $path, string $content): array => [$path, $content, null], array_keys($layers), $layers),
            [$publicPath, $pair->publicKey()."\n", 0644],
        ];

        $vault->ensureGitignore(); // before any private key lands in the directory

        $backup = $decryptPath.'.bak';
        $hadOldKey = is_file($decryptPath);

        if ($hadOldKey) {
            AtomicFile::write($backup, (string) file_get_contents($decryptPath), 0600);
        }

        try {
            foreach ($files as [$path, $content, $mode]) {
                AtomicFile::write($path, $content, $mode);
            }
        } catch (VaultException $e) {
            throw VaultException::writeFailed($e->getMessage(), $hadOldKey ? $backup : null);
        }

        if ($wrapped !== null && $exists && is_file($decryptPath)) {
            unlink($decryptPath);
            $this->components->warn(basename($decryptPath).' belonged to the old key pair and was removed.');
        }

        if ($hadOldKey) { // everything was written, the old key is no longer needed
            unlink($backup);
        }

        $this->components->info(sprintf('%s key pair for "%s" written to %s.', $rotate ? 'New' : 'Generated', $env, $vault->directory()));
        $this->printInstructions($env, $pair, $wrapped !== null, (bool) $this->option('show'), $rotate, count($layers));

        return self::SUCCESS;
    }

    /**
     * Decrypts every encrypted value of the env layers and seals it with the new key. Nothing is written here.
     *
     * @return array<string, string> layer path => new file content
     */
    private function reencrypt(Vault $vault, string $env, KeyPair $new): array
    {
        if (is_file($vault->defaultPath())) {
            $vault->readLayer($vault->defaultPath()); // rejects encrypted values
        }

        $contents = [];

        foreach ($vault->environmentLayerPaths($env) as $path) {
            $encrypted = array_filter($vault->readLayer($path), static fn (VaultEntry $entry): bool => $entry->encrypted);

            if ($encrypted === []) {
                continue;
            }

            $values = [];

            foreach ($vault->decrypt($env, $encrypted, $this->resolver()) as $name => $plain) {
                $values[(string) $name] = KeyPair::seal($env, (string) $name, $plain, $new->publicKey());
            }

            $contents[$path] = $this->editor()->render($path, $values);
        }

        return $contents;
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

    private function printInstructions(string $env, KeyPair $pair, bool $wrapped, bool $show, bool $rotated, int $files): void
    {
        $this->newLine();

        if ($wrapped || $show) {
            $this->line('Private key (printed only now'.($wrapped ? ', the repository keeps it only encrypted in '.$env.'.decrypt.key.age' : ', also stored in vault/'.$env.'.decrypt.key').'):');
            $this->line('  '.$pair->secretKey());
            $this->newLine();
        }

        if ($wrapped) {
            $this->components->warn(sprintf('The private key is stored only encrypted in %s.decrypt.key.age. Put the key above into Forge/Cloud as VAULT_DECRYPTION_KEY now, then discard it.', $env));
            $this->line(sprintf('Local use: VAULT_DECRYPTION_KEY_COMMAND_%s="age -d -i <identity> vault/%s.decrypt.key.age"', KeyResolver::variableSuffix($env), $env));
        } else {
            $this->line(sprintf('Private key: vault/%s.decrypt.key (mode 0600, gitignored, never commit it). It is not printed; use --show or `cat vault/%s.decrypt.key`.', $env, $env));
            $this->line('Servers: set VAULT_DECRYPTION_KEY to its content (Forge Environment / Cloud Secret).');
        }

        if ($rotated) {
            $this->newLine();
            $this->line(sprintf('Re-encrypted %d file(s). Old ciphertexts and the new key are incompatible with the old ones: first set the new VAULT_DECRYPTION_KEY on the servers, then deploy the commit with the vault files (pause auto-deploy in between).', $files));
        }
    }
}
