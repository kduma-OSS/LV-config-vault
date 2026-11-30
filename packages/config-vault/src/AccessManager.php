<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/**
 * Who can read the private key of an environment: the named recipients of vault/{env}.recipients.json and the
 * envelope vault/{env}.decrypt.key.age that is wrapped for them.
 *
 * Every change is "plan, then apply": the caller gets the complete resulting list from {@see Recipients::with()} /
 * {@see Recipients::without()}, shows it and asks (the manifest is an unauthenticated repository file), and only then
 * calls {@see self::apply()}. Under the {@see VaultLock} the envelope is written first, then the manifest; an
 * interruption leaves a hash mismatch that {@see self::problem()} reports and {@see self::sync()} repairs.
 */
final readonly class AccessManager
{
    public function __construct(
        private Vault $vault,
        private KeyManager $keys,
        private KeyResolver $resolver,
    ) {}

    /** The manifest of the environment, null when it has none. @throws VaultException when the file is invalid */
    public function find(string $env): ?Recipients
    {
        $path = $this->vault->recipientsPath($env);

        return is_file($path) ? Recipients::read($path) : null;
    }

    /** @throws VaultException when the environment has no manifest or it is invalid */
    public function current(string $env): Recipients
    {
        return $this->find($env) ?? throw new VaultException(sprintf('Vault: %s has no recipients manifest (vault/%s.recipients.json). Create it with `vault:access init %s <name>=<recipient>...`.', $env, $env, $env));
    }

    /** What `init` has to do for an environment. @throws VaultException when it cannot */
    public function initMode(string $env): InitMode
    {
        if (is_file($this->vault->recipientsPath($env))) {
            throw new VaultException(sprintf('Vault: vault/%s.recipients.json already exists; change it with `vault:access add|remove` (or repair it with `sync`).', $env));
        }

        if (is_file($this->vault->publicKeyPath($env))) {
            return InitMode::Rewrap;
        }

        if (is_file($this->envelopePath($env))) {
            throw new VaultException(sprintf('Vault: vault/%s.decrypt.key.age exists but %s.public.key does not; refusing to overwrite the envelope.', $env, $env));
        }

        return InitMode::Generate;
    }

    /**
     * Wraps the current private key for exactly this set and writes the envelope, then the manifest. All or nothing:
     *
     * 1. the key is resolved first (it may wait for a PIN or touch, which must not hold the lock);
     * 2. under the {@see VaultLock} the manifest the plan was made against is compared with the file (it may have been
     *    changed while the user was confirming), age wraps the key and both files are staged;
     * 3. the two renames follow back to back; when the manifest cannot be committed the old envelope is put back.
     *
     * @param  string|null  $plannedFileSha256  {@see Recipients::fileSha256()} of the manifest the new list was planned from; null when none existed (init)
     * @return string content of the written envelope
     *
     * @throws VaultException
     */
    public function apply(string $env, Recipients $recipients, ?string $plannedFileSha256): string
    {
        $pair = $this->keys->resolveKey($env, $recipients->values(), $this->resolver);
        $manifestPath = $this->vault->recipientsPath($env);
        $envelopePath = $this->envelopePath($env);
        $this->vault->ensureGitignore();
        $lock = VaultLock::acquire($this->vault->directory());
        $staged = [];

        try {
            $now = is_file($manifestPath) ? hash('sha256', (string) file_get_contents($manifestPath)) : null;

            if ($now !== $plannedFileSha256) {
                throw new VaultException(sprintf('Vault: vault/%s.recipients.json changed while you were confirming; nothing was written, run the command again.', $env));
            }

            $wrapped = $this->keys->wrapCurrent($env, $recipients->values(), $this->resolver, $pair);
            $old = is_file($envelopePath) ? (string) file_get_contents($envelopePath) : null;
            $staged[$envelopePath] = AtomicFile::stage($envelopePath, $wrapped, 0644);
            $staged[$manifestPath] = AtomicFile::stage($manifestPath, $recipients->render($wrapped), 0644);

            AtomicFile::commit($staged[$envelopePath], $envelopePath);
            unset($staged[$envelopePath]);

            try {
                AtomicFile::commit($staged[$manifestPath], $manifestPath);
                unset($staged[$manifestPath]);
            } catch (VaultException $e) {
                unset($staged[$manifestPath]); // commit() discarded it

                try {
                    $old !== null ? AtomicFile::write($envelopePath, $old, 0644) : @unlink($envelopePath);
                } catch (VaultException) {
                    throw VaultException::writeFailed($e->getMessage(), null);
                }

                throw $e;
            }
        } finally {
            array_map(AtomicFile::discard(...), $staged);
            $lock->release();
        }

        return $wrapped;
    }

    /** Re-wraps for exactly the manifest's list (repair after an interrupted write or a merge conflict). */
    public function sync(string $env): string
    {
        $current = $this->current($env);

        return $this->apply($env, $current, $current->fileSha256());
    }

    /** What is wrong between manifest and envelope (null: consistent or no manifest). Needs no key. */
    public function problem(string $env): ?string
    {
        $path = $this->vault->recipientsPath($env);

        if (! is_file($path)) {
            return null;
        }

        try {
            $recipients = Recipients::read($path);
        } catch (VaultException $e) {
            return $e->getMessage();
        }

        return self::consistencyProblem($env, $recipients, $this->envelopePath($env));
    }

    /** @internal shared with {@see Vault::check()} */
    public static function consistencyProblem(string $env, Recipients $recipients, string $envelopePath): ?string
    {
        if (! is_file($envelopePath)) {
            return sprintf('Vault: %s.recipients.json exists but %s.decrypt.key.age does not (run vault:access sync, or init again after deleting the manifest).', $env, $env);
        }

        $envelope = (string) file_get_contents($envelopePath);

        if (Recipients::hashOf($envelope) !== $recipients->envelopeSha256()) {
            return sprintf('Vault: %s.decrypt.key.age changed outside vault:access (hash mismatch with %s.recipients.json); run vault:access sync or review the change.', $env, $env);
        }

        // The hash does not cover the manifest: someone may have edited only the list. Without any key the envelope still tells for how many recipients it is wrapped.
        $stanzas = self::stanzaCount($envelope);

        if ($stanzas !== null && $stanzas !== $recipients->count()) {
            return sprintf('Vault: %s.decrypt.key.age is wrapped for %d recipient(s), but %s.recipients.json lists %d; review vault/%s.recipients.json (git diff), then run vault:access sync.', $env, $stanzas, $env, $recipients->count(), $env);
        }

        return null;
    }

    /**
     * Number of recipient stanzas ("-> type ...") in the header of an armored age file, null when it cannot be read
     * (then nothing is claimed). age writes one stanza per recipient (X25519, ssh-ed25519, ssh-rsa, plugin types such as
     * piv-p256); stanzas whose type contains "grease" (random filler other implementations may add) are not counted.
     *
     * @internal
     */
    public static function stanzaCount(string $armored): ?int
    {
        if (preg_match('/-----BEGIN AGE ENCRYPTED FILE-----\s*(.*?)\s*-----END AGE ENCRYPTED FILE-----/s', str_replace("\r\n", "\n", $armored), $m) !== 1) {
            return null;
        }

        $binary = base64_decode(preg_replace('/\s+/', '', $m[1]) ?? '', true);

        if ($binary === false || ! str_starts_with($binary, "age-encryption.org/v1\n")) {
            return null;
        }

        $end = strpos($binary, "\n--- ");

        if ($end === false) {
            return null;
        }

        $count = 0;

        foreach (explode("\n", substr($binary, 0, $end)) as $line) {
            if (str_starts_with($line, '-> ') && ! str_contains(strtolower((string) strtok(substr($line, 3), ' ')), 'grease')) {
                $count++;
            }
        }

        return $count;
    }

    private function envelopePath(string $env): string
    {
        return $this->vault->directory().'/'.$env.'.decrypt.key.age';
    }
}
