<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Generates and rotates the key pair of an environment. Files are written one by one in a fixed order:
 * private key, layers, public key (a failure halfway keeps a .bak copy of the old private key).
 */
final readonly class KeyManager
{
    private const string AGE_RECIPIENT_PATTERN = '/^(age1[a-z0-9]+|ssh-\S+ \S+)\z/';

    public function __construct(
        private Vault $vault,
        private KeyResolver $keys,
        private VaultFileEditor $editor = new VaultFileEditor,
    ) {}

    /**
     * @param  list<string>  $ageRecipients  when given, the private key is stored only age-encrypted ({env}.decrypt.key.age)
     * @param  (\Closure(): bool)|null  $confirmOverwrite  asked before --force overwrites an existing pair (false aborts, nothing is written)
     * @return KeyResult|null null when the overwrite was not confirmed
     *
     * @throws VaultException on every precondition that is not met
     */
    public function generate(string $env, bool $rotate = false, bool $force = false, array $ageRecipients = [], ?\Closure $confirmOverwrite = null): ?KeyResult
    {
        $vault = $this->vault;
        $publicPath = $vault->publicKeyPath($env);
        $exists = is_file($publicPath);
        $age = null;

        if ($ageRecipients !== []) {
            $age = $this->requireAge($ageRecipients);
        }

        if (($rotate || $force) && $ageRecipients === [] && is_file($vault->directory().'/'.$env.'.decrypt.key.age')) {
            throw new VaultException(sprintf('%s.decrypt.key.age would keep the old key. Pass --wrap-age again (same recipients) or delete it first.', $env));
        }

        if ($rotate && ! $exists) {
            throw new VaultException(sprintf('No public key for "%s" yet, nothing to rotate. Generate the key pair of the environment first.', $env));
        }

        if ($exists && ! $rotate) {
            if (! $force) {
                throw new VaultException(sprintf('%s already exists. Use --rotate to re-encrypt with a new key (safe), or --force to overwrite.', basename($publicPath)));
            }

            if ($confirmOverwrite !== null && ! $confirmOverwrite()) {
                return null;
            }
        }

        $pair = KeyPair::generate();
        $decryptPath = $vault->directory().'/'.$env.'.decrypt.key';
        $agePath = $decryptPath.'.age';

        // Everything is computed first; the files are then written one by one: private key, layers, public key.
        $layers = $rotate ? $this->reencrypt($env, $pair) : [];
        $wrapped = $age !== null ? $this->wrapWithAge($age, $ageRecipients, $pair) : null;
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

        $removedStaleKey = false;

        if ($wrapped !== null && $exists && is_file($decryptPath)) {
            unlink($decryptPath);
            $removedStaleKey = true;
        }

        if ($hadOldKey) { // everything was written, the old key is no longer needed
            unlink($backup);
        }

        return new KeyResult($pair, $rotate, $wrapped !== null, count($layers), $removedStaleKey);
    }

    /**
     * Re-encrypts the current private key for a new set of age recipients (adds or removes a YubiKey) without
     * rotating: the key pair, the layers and the secrets stay untouched.
     *
     * @param  list<string>  $ageRecipients  the complete new recipient set (at least one)
     * @return string path of the written {env}.decrypt.key.age
     *
     * @throws VaultException on every precondition that is not met
     */
    public function rewrap(string $env, array $ageRecipients, KeyResolver $keys): string
    {
        $vault = $this->vault;

        if (! is_file($vault->publicKeyPath($env))) {
            throw new VaultException(sprintf('No public key for "%s" yet, nothing to re-wrap. Generate the key pair of the environment first.', $env));
        }

        if ($ageRecipients === []) {
            throw new VaultException('Re-wrapping needs at least one age recipient (age1...).');
        }

        $age = $this->requireAge($ageRecipients);
        $pair = $keys->resolve($env) ?? throw VaultException::missingKeyForRewrap($env, $keys->ignoredGenericKey($env));
        $wrapped = $this->wrapWithAge($age, $ageRecipients, $pair);

        if (! str_contains($wrapped, '-----BEGIN AGE ENCRYPTED FILE-----')) {
            throw new VaultException('Vault: age did not produce an armored encrypted file.');
        }

        $path = $vault->directory().'/'.$env.'.decrypt.key.age';
        $vault->ensureGitignore();
        AtomicFile::write($path, $wrapped, 0644);

        return $path;
    }

    /**
     * Validates the recipients and finds the age binary.
     *
     * @param  list<string>  $ageRecipients
     */
    private function requireAge(array $ageRecipients): string
    {
        foreach ($ageRecipients as $recipient) {
            if (trim($recipient) === '') {
                throw new VaultException('An age recipient is empty (age1...); is the variable it came from unset?');
            }

            if (preg_match(self::AGE_RECIPIENT_PATTERN, $recipient) !== 1) {
                throw new VaultException('Invalid age recipient: '.$recipient);
            }
        }

        return (new ExecutableFinder)->find('age')
            ?? throw new VaultException('The "age" binary is not installed (https://github.com/FiloSottile/age); it is required for --wrap-age.');
    }

    /**
     * Decrypts every encrypted value of the env layers and seals it with the new key. Nothing is written here.
     *
     * @return array<string, string> layer path => new file content
     */
    private function reencrypt(string $env, KeyPair $new): array
    {
        $vault = $this->vault;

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

            foreach ($vault->decrypt($env, $encrypted, $this->keys) as $name => $plain) {
                $values[(string) $name] = KeyPair::seal($env, (string) $name, $plain, $new->publicKey());
            }

            $contents[$path] = $this->editor->render($path, $values);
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
}
