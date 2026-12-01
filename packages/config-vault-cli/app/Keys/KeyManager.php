<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\AtomicFile;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Signing\SigningKey;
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
    /** @param  (\Closure(): void)|null  $beforeLock  test seam: runs right before the lock is taken (the window another process can use) */
    public function __construct(
        private Vault $vault,
        private KeyResolver $keys,
        private VaultFileEditor $editor = new VaultFileEditor,
        private ?\Closure $beforeLock = null,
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
        $state = $this->keyState($env);

        if ($managed !== null) {
            $ageRecipients = $managed->values();
        } else {
            $this->assertUnmanaged($env, $state['manifest'] !== null);
        }

        $exists = $state['public'] !== null;
        $hadOldKey = $state['private'] !== null;
        $age = null;

        if ($ageRecipients !== []) {
            $age = $this->requireAge($ageRecipients);
        }

        if (($rotate || $force) && $ageRecipients === [] && $state['envelope'] !== null) {
            throw new VaultException(sprintf('%s.decrypt.key.age would keep the old key. Pass --wrap-age again (same recipients) or delete it first.', $env));
        }

        if ($rotate && ! $exists) {
            throw new VaultException(sprintf('No public key for "%s" yet, nothing to rotate. Generate the key pair of the environment first.', $env));
        }

        if ($exists && ! $rotate) {
            if (! $force) {
                throw new VaultException(sprintf('%s.public.key already exists. Use --rotate to re-encrypt with a new key (safe), or --force to overwrite.', $env));
            }

            if ($confirmOverwrite !== null && ! $confirmOverwrite()) {
                return null;
            }
        }

        if ($age !== null && ! $exists) {
            $this->assertNoPlainKey($env, $hadOldKey);
        }

        if ($rotate) {
            // Re-encrypting reads the current key, which may mean a PIN or touch prompt: ask before taking the lock
            // (the resolver remembers the key for the rest of the run).
            $this->keys->resolve($env);
        }

        $vault->ensureGitignore(); // before any private key lands in the directory, and before the lock file is created
        ($this->beforeLock)?->__invoke();
        $lock = VaultLock::acquire($vault->directory());

        try {
            if ($this->keyState($env) !== $state) {
                throw new VaultException(sprintf('Vault: key files for "%s" changed by another process; nothing was written, run the command again.', $env));
            }

            $this->assertManagedManifest($env, $managed, $exists, $state['manifest']);

            return $this->write($env, $rotate, $exists, $ageRecipients, $age, $managed, $hadOldKey);
        } finally {
            $lock->release();
        }
    }

    /** @return array{public: ?string, private: ?string, envelope: ?string, manifest: ?string} */
    private function keyState(string $env): array
    {
        $vault = $this->vault;
        $target = KeyTarget::env($vault, $env);

        return [
            'public' => $this->fileSha256($vault->publicKeyPath($env)),
            'private' => $this->fileSha256($target->plainKeyPath()),
            'envelope' => $this->fileSha256($target->envelopePath()),
            'manifest' => $this->fileSha256($vault->recipientsPath($env)),
        ];
    }

    private function fileSha256(string $path): ?string
    {
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return null;
        }

        $hash = @hash_file('sha256', $path);

        return $hash !== false ? $hash : throw VaultException::invalidFile(basename($path), 'cannot read the file');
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
        $this->assertNoPlainKey($env, is_file(KeyTarget::env($this->vault, $env)->plainKeyPath()));
    }

    private function assertNoPlainKey(string $env, bool $exists): void
    {
        if ($exists) {
            throw new VaultException(sprintf('Vault: vault/%s.decrypt.key exists without %s.public.key; the new key pair would be shadowed by it, and deleting it could lose the key of existing values. Restore %s.public.key, or delete vault/%s.decrypt.key if it is no longer needed, then run the command again.', $env, $env, $env, $env));
        }
    }

    /**
     * Under the lock, verify the caller's manifest against the file and check its envelope before replacing an existing key.
     */
    private function assertManagedManifest(string $env, ?Recipients $managed, bool $exists, ?string $manifestSha256): void
    {
        if ($managed === null) {
            return;
        }

        if ($manifestSha256 !== $managed->fileSha256()) {
            throw new VaultException(sprintf('Vault: vault/%s.recipients.json changed while the command was running; nothing was written, run it again.', $env));
        }

        if ($exists && $manifestSha256 !== null && ($problem = Recipients::consistencyProblem($env, Recipients::read($this->vault->recipientsPath($env)), KeyTarget::env($this->vault, $env)->envelopePath())) !== null) {
            throw new VaultException($problem.' Nothing was written.');
        }
    }

    /**
     * @param  list<string>  $ageRecipients
     */
    private function write(string $env, bool $rotate, bool $exists, array $ageRecipients, ?string $age, ?Recipients $managed, bool $hadOldKey): KeyResult
    {
        $vault = $this->vault;
        $publicPath = $vault->publicKeyPath($env);
        $pair = KeyPair::generate();
        $target = KeyTarget::env($vault, $env);
        $decryptPath = $target->plainKeyPath();
        $agePath = $target->envelopePath();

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

        if ($hadOldKey) {
            $oldKey = @file_get_contents($decryptPath);

            if ($oldKey === false) {
                throw VaultException::invalidFile(basename($decryptPath), 'cannot read the file');
            }

            AtomicFile::write($backup, $oldKey, 0600);
        }

        try {
            foreach ($files as [$path, $content, $mode]) {
                AtomicFile::write($path, $content, $mode);
            }
        } catch (VaultException $e) {
            throw VaultException::writeFailed($e->getMessage(), $hadOldKey ? $backup : null);
        }

        $removedStaleKey = false;

        if ($wrapped !== null && $exists && $hadOldKey) {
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
        $target = KeyTarget::env($this->vault, $env);
        $prepared = $target->state(); // before the key is read: a rotation by another process in between must not be undone
        $this->assertUnmanaged($env, is_file($this->vault->recipientsPath($env))); // after the state: a manifest that appears later changes the state, which is checked under the lock
        $pair = $this->resolveKey($env, $ageRecipients, $keys); // may wait for a PIN or touch: not under the lock
        $this->vault->ensureGitignore();
        $lock = VaultLock::acquire($this->vault->directory());

        try {
            if ($target->state() !== $prepared) {
                throw new VaultException(sprintf('Vault: the key files of "%s" were changed by another process (a rotation or a re-wrap) after this command read the key; nothing was written, run it again.', $env));
            }

            return $this->writeEnvelope($target, $this->wrapCurrent($env, $ageRecipients, $keys, $pair));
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

        return $this->wrapSecret($pair->secretKey(), $ageRecipients);
    }

    /**
     * Encrypts a secret (one line, a newline is appended) for exactly these age recipients and returns the armored output.
     * Nothing is written. Used for the private key of an environment and, later, for the signing seed.
     *
     * @param  list<string>  $recipients  the complete recipient set (at least one)
     * @param  string  $what  for the error message: what is being encrypted
     *
     * @throws VaultException when a recipient is invalid, age is missing or fails
     */
    public function wrapSecret(#[\SensitiveParameter] string $secret, array $recipients, string $what = 'the private key'): string
    {
        if ($recipients === []) {
            throw new VaultException('Re-wrapping needs at least one age recipient (age1...).');
        }

        $wrapped = $this->encrypt($this->requireAge($recipients), $recipients, $secret, $what);

        if (! str_contains($wrapped, '-----BEGIN AGE ENCRYPTED FILE-----')) {
            throw new VaultException('Vault: age did not produce an armored encrypted file.');
        }

        return $wrapped;
    }

    /**
     * Generates the signing key: vault/signing.key (mode 0600), or, with age recipients (or a manifest, whose recipients replace
     * them), only vault/signing.key.age (and the manifest with the new envelope hash). An existing key is replaced only with $force.
     * vault/.gitignore is written first. Nothing is printed here: the seed never leaves the files.
     *
     * @param  list<string>  $ageRecipients
     * @param  (\Closure(): bool)|null  $confirmOverwrite  asked before $force replaces an existing key (false aborts, nothing is written)
     * @return SigningKey|null null when the overwrite was not confirmed
     *
     * @throws VaultException on every precondition that is not met
     */
    public function generateSigning(array $ageRecipients = [], bool $force = false, ?\Closure $confirmOverwrite = null, ?Recipients $managed = null): ?SigningKey
    {
        $vault = $this->vault;
        $target = KeyTarget::signing($vault);

        if ($managed !== null) {
            $ageRecipients = $managed->values();
        } else {
            $this->assertUnmanagedSigning($target);
        }

        $prepared = $target->state(); // what the checks below (and the confirmation) are made against; compared again under the lock
        $exists = $target->exists();
        $age = $ageRecipients !== [] ? $this->requireAge($ageRecipients) : null;

        if ($exists && ! $force) {
            throw new VaultException(sprintf('vault/%s already exists. Use --force to replace the signing key (every vault/*.sig then needs `config-vault sign --all` and servers need the new public key in VAULT_SIGNING_PUBLIC_KEYS).', is_file($target->plainKeyPath()) ? KeyTarget::SIGNING : $target->envelopeFile()));
        }

        if ($force && $age === null && is_file($target->envelopePath())) {
            throw new VaultException('signing.key.age would keep the old key. Pass --wrap-age again (same recipients) or delete it first.');
        }

        if ($exists && $confirmOverwrite !== null && ! $confirmOverwrite()) {
            return null;
        }

        $vault->ensureGitignore([Vault::SIGNING_KEY_PATTERN]); // before any private key lands in the directory

        if ($this->beforeLock !== null) {
            ($this->beforeLock)();
        }

        $lock = VaultLock::acquire($vault->directory());

        try {
            // A key (or a manifest) that appeared since the checks above is somebody else's: it was not what --force was confirmed for.
            if ($target->state() !== $prepared) {
                throw new VaultException(sprintf('Vault: the signing key files changed while the command was running (another process generated, replaced or re-wrapped the key); nothing was written. Look at vault/%s and run the command again.', $target->envelopeFile()));
            }

            $this->assertSigningManifestUnchanged($target, $managed, $exists);

            $key = SigningKey::generate();
            $wrapped = $age !== null ? $this->wrapSecret($key->seed(), $ageRecipients, 'the signing key') : null;

            // Every file is staged first and the renames follow together; when one fails the previous files are put back
            // (a failed replacement must not leave the only envelope of the old key overwritten).
            $transaction = new FileTransaction;

            try {
                if ($wrapped !== null) {
                    $transaction->add($target->envelopePath(), $wrapped, 0644);

                    if ($managed !== null) {
                        $manifest = RecipientsEditor::render($managed, $wrapped);
                        $transaction->add($target->recipientsPath(), $manifest, 0644); // a mismatch is reported by check and repaired by `access sync`
                        $transaction->add(RecipientsSignature::path($target), RecipientsSignature::sign($key, $manifest), 0644); // the new key vouches for the new list
                    }

                    $transaction->remove($target->plainKeyPath()); // it would shadow the envelope
                } else {
                    $transaction->add($target->plainKeyPath(), $key->seed()."\n", 0600);
                }

                $transaction->commit();
            } finally {
                $transaction->discard();
            }

            return $key;
        } finally {
            $lock->release();
        }
    }

    /**
     * Re-wraps the signing key for the recipients (no manifest). The key was resolved before (it may wait for a PIN or touch,
     * which must not hold the lock); only the envelope is written.
     *
     * @param  list<string>  $ageRecipients  the complete new recipient set (at least one)
     * @param  string|null  $preparedFingerprint  {@see SigningKeyResolver::storedFingerprint()} of the key files the key was read from; they must be unchanged under the lock
     *
     * @throws VaultException
     */
    public function rewrapSigning(SigningKey $key, array $ageRecipients, ?string $preparedFingerprint = null): WrappedKey
    {
        $target = KeyTarget::signing($this->vault);
        $this->assertUnmanagedSigning($target);
        $wrapped = $this->wrapSecret($key->seed(), $ageRecipients, 'the signing key');
        $this->vault->ensureGitignore([Vault::SIGNING_KEY_PATTERN]);
        $preparedFingerprint ??= SigningKeyResolver::fingerprint($this->vault->directory());

        if ($this->beforeLock !== null) {
            ($this->beforeLock)();
        }

        $lock = VaultLock::acquire($this->vault->directory());

        try {
            if (SigningKeyResolver::fingerprint($this->vault->directory()) !== $preparedFingerprint) {
                throw new VaultException('Vault: the signing key files were changed by another process (a rotation or a re-wrap) after this command read the key; nothing was written, run it again.');
            }

            if (is_file($target->recipientsPath())) { // a checkout can bring the manifest in while the key was being read
                throw new VaultException(sprintf('Vault: vault/%s appeared (changed by another process) after this command read the key, so the recipients of the signing key are managed now; nothing was written. Use `config-vault access ... signing.key`.', $target->recipientsFile()));
            }

            return $this->writeEnvelope($target, $wrapped);
        } finally {
            $lock->release();
        }
    }

    private function assertUnmanagedSigning(KeyTarget $target): void
    {
        if (is_file($target->recipientsPath())) {
            throw new VaultException(sprintf('Vault: vault/%s exists, so the recipients of the signing key are managed: change them with `config-vault access ... signing.key`.', $target->recipientsFile()));
        }
    }

    /** Under the lock: the manifest is the file the plan was made against, and an existing envelope still agrees with it. */
    private function assertSigningManifestUnchanged(KeyTarget $target, ?Recipients $managed, bool $exists): void
    {
        if ($managed === null) {
            return;
        }

        $path = $target->recipientsPath();
        $now = is_file($path) ? hash('sha256', (string) file_get_contents($path)) : null;

        if ($now !== $managed->fileSha256()) {
            throw new VaultException(sprintf('Vault: vault/%s changed while the command was running; nothing was written, run it again.', $target->recipientsFile()));
        }

        if ($exists && is_file($target->envelopePath()) && ($problem = Recipients::consistencyProblem($target->label, Recipients::read($path), $target->envelopePath(), $target->envelopeFile(), $target->recipientsFile(), $target->label)) !== null) {
            throw new VaultException($problem.' Nothing was written.');
        }
    }

    private function assertUnmanaged(string $env, bool $manifestExists): void
    {
        if ($manifestExists) {
            throw new VaultException(sprintf('Vault: vault/%s.recipients.json exists, so the recipients of "%s" are managed: change them with `config-vault access` (AccessManager), rotate with the manifest.', $env, $env));
        }
    }

    /** Writes the envelope of the target ({env}.decrypt.key.age); the caller holds the {@see VaultLock}. */
    public function writeEnvelope(KeyTarget $target, string $wrapped): WrappedKey
    {
        $path = $target->envelopePath();
        $this->vault->ensureGitignore($target->isSigning() ? [Vault::SIGNING_KEY_PATTERN] : []);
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
        return $this->encrypt($age, $recipients, $pair->secretKey());
    }

    /**
     * @param  list<string>  $recipients
     */
    private function encrypt(string $age, array $recipients, #[\SensitiveParameter] string $secret, string $what = 'the private key'): string
    {
        $command = [$age, '-e', '-a'];

        foreach ($recipients as $recipient) {
            array_push($command, '-r', $recipient);
        }

        $process = new Process($command, null, Age::processEnvironment());
        $process->setInput($secret."\n");
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || trim($process->getOutput()) === '') {
            throw new VaultException(sprintf('Vault: age failed to encrypt %s: ', $what).trim($process->getErrorOutput()));
        }

        return $process->getOutput();
    }
}
