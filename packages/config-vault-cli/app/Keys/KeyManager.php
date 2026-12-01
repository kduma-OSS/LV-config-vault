<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\AtomicFile;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultEntry;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;
use Symfony\Component\Process\Process;

/**
 * Generates and rotates the key pair of an environment. Files are written one by one in a fixed order:
 * private key, layers, public key (a failure halfway keeps a .bak copy of the old private key).
 */
final readonly class KeyManager
{
    public function __construct(
        private Vault $vault,
        private KeyResolver $keys,
        private VaultFileEditor $editor = new VaultFileEditor,
    ) {}

    /**
     * @param  list<string>  $ageRecipients  when given, the private key is stored only age-encrypted ({env}.decrypt.key.age)
     * @param  (\Closure(): bool)|null  $confirmOverwrite  asked before --force overwrites an existing pair (false aborts, nothing is written)
     * @param  Recipients|null  $managed  the manifest of the environment: its recipients replace $ageRecipients and the manifest is rewritten with the new envelope hash
     * @return KeyResult|null null when the overwrite was not confirmed
     *
     * @throws VaultException on every precondition that is not met
     */
    public function generate(string $env, bool $rotate = false, bool $force = false, array $ageRecipients = [], ?\Closure $confirmOverwrite = null, ?Recipients $managed = null): ?KeyResult
    {
        $vault = $this->vault;

        if ($managed !== null) {
            $ageRecipients = $managed->values();
        } else {
            $this->assertUnmanaged($env);
        }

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

        if ($age !== null && ! $exists) {
            $this->assertNoShadowingKey($env);
        }

        if ($rotate) {
            // Re-encrypting reads the current key, which may mean a PIN or touch prompt: ask before taking the lock
            // (the resolver remembers the key for the rest of the run).
            $this->keys->resolve($env);
        }

        $vault->ensureGitignore(); // before any private key lands in the directory, and before the lock file is created
        $lock = VaultLock::acquire($vault->directory());

        try {
            $this->assertManifestUnchanged($env, $managed, $exists);

            return $this->write($env, $rotate, $exists, $ageRecipients, $age, $managed);
        } finally {
            $lock->release();
        }
    }

    /**
     * A new key pair wrapped with age is stored only as {env}.decrypt.key.age, but the resolver prefers a plain
     * {env}.decrypt.key: a leftover one (a pair whose public key is gone) would shadow the new key. Removing it could lose
     * the only copy of the key of existing ciphertexts, so the user decides.
     *
     * @throws VaultException
     */
    public function assertNoShadowingKey(string $env): void
    {
        if (is_file($this->vault->directory().'/'.$env.'.decrypt.key')) {
            throw new VaultException(sprintf('Vault: vault/%s.decrypt.key exists without %s.public.key; the new key pair would be shadowed by it, and deleting it could lose the key of existing values. Restore %s.public.key, or delete vault/%s.decrypt.key if it is no longer needed, then run the command again.', $env, $env, $env, $env));
        }
    }

    /**
     * Under the lock: the manifest is the file the plan was made against (it may have changed during a prompt or a
     * confirmation), and when an existing key is replaced it is consistent with its envelope (nothing was edited behind our back).
     */
    private function assertManifestUnchanged(string $env, ?Recipients $managed, bool $exists): void
    {
        if ($managed === null) {
            return;
        }

        $path = $this->vault->recipientsPath($env);
        $now = is_file($path) ? hash('sha256', (string) file_get_contents($path)) : null;

        if ($now !== $managed->fileSha256()) {
            throw new VaultException(sprintf('Vault: vault/%s.recipients.json changed while the command was running; nothing was written, run it again.', $env));
        }

        if ($exists && $now !== null && ($problem = Recipients::consistencyProblem($env, Recipients::read($path), $this->vault->directory().'/'.$env.'.decrypt.key.age')) !== null) {
            throw new VaultException($problem.' Nothing was written.');
        }
    }

    /**
     * @param  list<string>  $ageRecipients
     */
    private function write(string $env, bool $rotate, bool $exists, array $ageRecipients, ?string $age, ?Recipients $managed): KeyResult
    {
        $vault = $this->vault;
        $publicPath = $vault->publicKeyPath($env);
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
            // last: an interruption leaves a hash mismatch that Vault::check() reports (and `config-vault access sync` repairs)
            ...($wrapped !== null && $managed !== null ? [[$vault->recipientsPath($env), RecipientsEditor::render($managed, $wrapped), 0644]] : []),
        ];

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
     * rotating: the key pair, the layers and the secrets stay untouched. Writes only the envelope, so it refuses
     * environments with a recipients manifest: those go through {@see AccessManager}, which keeps the manifest in step.
     *
     * @param  list<string>  $ageRecipients  the complete new recipient set (at least one)
     *
     * @throws VaultException on every precondition that is not met
     */
    public function rewrap(string $env, array $ageRecipients, KeyResolver $keys): WrappedKey
    {
        $this->assertUnmanaged($env);
        $pair = $this->resolveKey($env, $ageRecipients, $keys); // may wait for a PIN or touch: not under the lock
        $this->vault->ensureGitignore();
        $lock = VaultLock::acquire($this->vault->directory());

        try {
            return $this->writeEnvelope($env, $this->wrapCurrent($env, $ageRecipients, $keys, $pair));
        } finally {
            $lock->release();
        }
    }

    /**
     * Checks the preconditions of a re-wrap and looks up the current private key (which may prompt for a PIN or touch,
     * so callers do it before they take the {@see VaultLock}).
     *
     * @param  list<string>  $ageRecipients
     *
     * @throws VaultException
     */
    public function resolveKey(string $env, array $ageRecipients, KeyResolver $keys): KeyPair
    {
        $vault = $this->vault;

        if (! is_file($vault->publicKeyPath($env))) {
            throw new VaultException(sprintf('No public key for "%s" yet, nothing to re-wrap. Generate the key pair of the environment first.', $env));
        }

        if ($ageRecipients === []) {
            throw new VaultException('Re-wrapping needs at least one age recipient (age1...).');
        }

        $this->requireAge($ageRecipients);

        return $keys->resolve($env) ?? throw VaultException::missingKeyForRewrap($env, $keys->ignoredGenericKey($env), $keys->envelopeHint($env));
    }

    /**
     * Wraps the current private key for the recipients and returns the armored envelope. Nothing is written.
     *
     * @param  list<string>  $ageRecipients  the complete recipient set (at least one)
     * @param  KeyPair|null  $pair  the key from {@see self::resolveKey()}; looked up here when null
     * @return string the content of {env}.decrypt.key.age
     *
     * @throws VaultException on every precondition that is not met, or when age fails
     */
    public function wrapCurrent(string $env, array $ageRecipients, KeyResolver $keys, ?KeyPair $pair = null): string
    {
        $pair ??= $this->resolveKey($env, $ageRecipients, $keys);
        $wrapped = $this->wrapWithAge($this->requireAge($ageRecipients), $ageRecipients, $pair);

        if (! str_contains($wrapped, '-----BEGIN AGE ENCRYPTED FILE-----')) {
            throw new VaultException('Vault: age did not produce an armored encrypted file.');
        }

        return $wrapped;
    }

    private function assertUnmanaged(string $env): void
    {
        if (is_file($this->vault->recipientsPath($env))) {
            throw new VaultException(sprintf('Vault: vault/%s.recipients.json exists, so the recipients of "%s" are managed: change them with `config-vault access` (AccessManager), rotate with the manifest.', $env, $env));
        }
    }

    /** Writes {env}.decrypt.key.age; the caller holds the {@see VaultLock}. */
    public function writeEnvelope(string $env, string $wrapped): WrappedKey
    {
        $path = $this->vault->directory().'/'.$env.'.decrypt.key.age';
        $this->vault->ensureGitignore();
        AtomicFile::write($path, $wrapped, 0644);

        return new WrappedKey($path, $wrapped);
    }

    /**
     * Validates the recipients and finds the age binary.
     *
     * @param  list<string>  $ageRecipients
     */
    private function requireAge(array $ageRecipients): string
    {
        Recipients::assertRecipients($ageRecipients);

        return Age::find()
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
            $vault->readDisabledLayer($vault->defaultPath());
        }

        $contents = [];

        foreach ($vault->environmentLayerPaths($env) as $path) {
            $encrypted = array_filter($vault->readLayer($path), static fn (VaultEntry $entry): bool => $entry->encrypted);

            $disabled = array_filter($vault->readDisabledLayer($path), static fn (VaultEntry $entry): bool => $entry->encrypted);

            if ($encrypted === [] && $disabled === []) {
                continue;
            }

            $values = [];

            foreach ($vault->decrypt($env, $encrypted, $this->keys) as $name => $plain) {
                $values[(string) $name] = KeyPair::seal($env, (string) $name, $plain, $new->publicKey());
            }

            $disabledValues = [];

            foreach ($vault->decrypt($env, $disabled, $this->keys) as $name => $plain) {
                $disabledValues[(string) $name] = KeyPair::seal($env, (string) $name, $plain, $new->publicKey());
            }

            $contents[$path] = $this->editor->render($path, $values, $disabledValues);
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

        $process = new Process($command, null, Age::processEnvironment());
        $process->setInput($pair->secretKey()."\n");
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || trim($process->getOutput()) === '') {
            throw new VaultException('Vault: age failed to encrypt the private key: '.trim($process->getErrorOutput()));
        }

        return $process->getOutput();
    }
}
