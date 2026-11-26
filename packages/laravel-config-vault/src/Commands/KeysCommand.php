<?php

declare(strict_types=1);

namespace App\Console\Commands\Vault;

use Support\Vault\AtomicFile;
use Support\Vault\KeyPair;
use Support\Vault\KeyResolver;
use Support\Vault\Vault;
use Support\Vault\VaultException;
use Support\Vault\VaultLock;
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
        $env = $this->envArgument();
        $vault = $this->vault();

        // the whole operation (checks, prompts, staging, commit) runs under the lock of vault:set/remove, no waiting
        return VaultLock::run($vault->directory(), fn (): int => $this->generate($env, $vault), wait: false);
    }

    private function generate(string $env, Vault $vault): int
    {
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

        // Everything is computed and staged first; the files are renamed into place only when all of it worked.
        $layers = $rotate ? $this->reencrypt($vault, $env, $pair) : [];
        $wrapped = $age !== null ? $this->wrapWithAge($age, $recipients, $pair) : null;
        $files = [
            $wrapped !== null ? [$agePath, $wrapped, 0644] : [$decryptPath, $pair->secretKey()."\n", 0600],
            ...array_map(static fn (string $path, string $content): array => [$path, $content, null], array_keys($layers), $layers),
            [$publicPath, $pair->publicKey()."\n", 0644],
        ];

        $backup = $decryptPath.'.bak';
        $hadOldKey = is_file($decryptPath);
        $this->writeAll($files, $hadOldKey ? $decryptPath : null, $backup);

        if ($wrapped !== null && $exists && is_file($decryptPath)) {
            unlink($decryptPath);
            $this->components->warn(basename($decryptPath).' belonged to the old key pair and was removed.');
        }

        if ($hadOldKey) { // every rename succeeded, the old key is no longer needed
            unlink($backup);
        }

        $this->components->info(sprintf('%s key pair for "%s" written to %s.', $rotate ? 'New' : 'Generated', $env, $vault->directory()));
        $this->printInstructions($env, $pair, $wrapped !== null, (bool) $this->option('show'), $rotate, count($layers));

        return self::SUCCESS;
    }

    /**
     * Stages all files as temporary files, then renames them in the given order
     * (private key, layers, public key). A failure while staging leaves everything untouched.
     * The old private key is copied to $backup first. A failure while renaming keeps the not yet renamed
     * temporary files and the backup, and reports them: the vault is then half rotated and needs manual recovery.
     *
     * @param  list<array{0: string, 1: string, 2: int|null}>  $files  path, content, mode
     */
    private function writeAll(array $files, ?string $oldKey, string $backup): void
    {
        $staged = [];

        try {
            foreach ($files as [$path, $content, $mode]) {
                $staged[$path] = AtomicFile::stage($path, $content, $mode);
            }

            if ($oldKey !== null) {
                AtomicFile::write($backup, (string) file_get_contents($oldKey), 0600);
            }
        } catch (\Throwable $e) {
            array_map(AtomicFile::discard(...), $staged);

            throw $e;
        }

        foreach ($staged as $path => $tmp) {
            try {
                AtomicFile::commit($tmp, $path);
            } catch (VaultException) {
                throw VaultException::commitFailed(array_values($staged), is_file($backup) ? $backup : null);
            }

            unset($staged[$path]);
        }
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

        $encrypted = [];

        foreach ($vault->environmentLayerPaths($env) as $path) {
            $names = array_filter($vault->readLayer($path), static fn ($entry): bool => $entry->encrypted);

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

        $editor = $this->editor();
        $contents = [];

        foreach ($encrypted as $path => $entries) {
            $values = [];

            foreach ($entries as $name => $entry) {
                $values[(string) $name] = KeyPair::seal($env, (string) $name, $old->openEntry($entry, $env), $new->publicKey());
            }

            $contents[$path] = $editor->render($path, $values);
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
            $this->line(sprintf('Re-encrypted %d file(s). Old ciphertexts and the new key are incompatible with the old ones: commit/deploy the vault files and update VAULT_DECRYPTION_KEY on servers at the same time.', $files));
        }
    }
}
