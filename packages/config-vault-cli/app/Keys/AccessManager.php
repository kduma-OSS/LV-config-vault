<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\AtomicFile;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use Symfony\Component\Process\Process;

/**
 * Who can read the private key of an environment: the named recipients of vault/{env}.recipients.json and the
 * envelope vault/{env}.decrypt.key.age that is wrapped for them.
 *
 * Every change is "plan, then apply": the caller gets the complete resulting list from {@see RecipientsEditor::with()} /
 * {@see RecipientsEditor::without()}, shows it and asks (the manifest is an unauthenticated repository file), and only then
 * calls {@see self::apply()}. Under the {@see VaultLock} the envelope is written first, then the manifest; an
 * interruption leaves a hash mismatch that {@see self::problem()} reports and {@see self::sync()} repairs.
 */
final readonly class AccessManager
{
    public function __construct(
        private Vault $vault,
        private KeyManager $keys,
        private KeyResolver $resolver,
        private ?SigningKeyResolver $signing = null,
    ) {}

    /** The manifest of the key, null when it has none. @throws VaultException when the file is invalid */
    public function find(KeyTarget $target): ?Recipients
    {
        $path = $target->recipientsPath();

        return is_file($path) ? Recipients::read($path) : null;
    }

    /** @throws VaultException when the key has no manifest or it is invalid */
    public function current(KeyTarget $target): Recipients
    {
        return $this->find($target) ?? throw new VaultException(sprintf('Vault: %s has no recipients manifest (vault/%s). Create it with `config-vault access init %s <name>=<recipient>...`.', $target->label, $target->recipientsFile(), $target->label));
    }

    /** What `init` has to do for an environment or the signing key. @throws VaultException when it cannot */
    public function initMode(KeyTarget $target): InitMode
    {
        if (is_file($target->recipientsPath())) {
            throw new VaultException(sprintf('Vault: vault/%s already exists; change it with `config-vault access add|remove` (or repair it with `sync`).', $target->recipientsFile()));
        }

        if ($target->isSigning()) {
            // vault/signing.key or vault/signing.key.age: wrap that key; none: generate one. (The envelope alone is a key too.)
            return $target->exists() ? InitMode::Rewrap : InitMode::Generate;
        }

        $env = $target->label;

        if (is_file($this->vault->publicKeyPath($env))) {
            return InitMode::Rewrap;
        }

        if (is_file($target->envelopePath())) {
            throw new VaultException(sprintf('Vault: vault/%s exists but %s.public.key does not; refusing to overwrite the envelope.', $target->envelopeFile(), $env));
        }

        $this->keys->assertNoShadowingKey($env);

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
     * @param  string|null  $acknowledgedProblem  the {@see self::problem()} the user explicitly confirmed (null: there was none); a different state under the lock aborts
     * @return string content of the written envelope
     *
     * @throws VaultException
     */
    public function apply(KeyTarget $target, Recipients $recipients, ?string $plannedFileSha256, ?string $acknowledgedProblem = null): string
    {
        // The key is resolved first: it may wait for a PIN or touch. The signing key is a seed, wrapped as it is.
        $seed = $target->isSigning() ? $this->signingSeed() : null;
        $pair = $seed === null ? $this->keys->resolveKey($target->label, $recipients->values(), $this->resolver) : null;
        $manifestPath = $target->recipientsPath();
        $envelopePath = $target->envelopePath();
        $this->vault->ensureGitignore($target->isSigning() ? [Vault::SIGNING_KEY_PATTERN] : []);
        $lock = VaultLock::acquire($this->vault->directory());
        $staged = [];

        try {
            $now = is_file($manifestPath) ? hash('sha256', (string) file_get_contents($manifestPath)) : null;

            if ($now !== $plannedFileSha256) {
                throw new VaultException(sprintf('Vault: vault/%s changed while you were confirming; nothing was written, run the command again.', $target->recipientsFile()));
            }

            if ($this->problem($target) !== $acknowledgedProblem) {
                throw new VaultException(sprintf('Vault: the state of %s and %s differs from what you confirmed; nothing was written, run the command again.', $target->envelopeFile(), $target->recipientsFile()));
            }

            $wrapped = $seed !== null ? $this->keys->wrapSecret($seed, $recipients->values()) : $this->keys->wrapCurrent($target->label, $recipients->values(), $this->resolver, $pair);
            $old = is_file($envelopePath) ? (string) file_get_contents($envelopePath) : null;
            $staged[$envelopePath] = AtomicFile::stage($envelopePath, $wrapped, 0644);
            $staged[$manifestPath] = AtomicFile::stage($manifestPath, RecipientsEditor::render($recipients, $wrapped), 0644);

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

    /**
     * Re-wraps for exactly the manifest's list (repair after an interrupted write or a merge conflict).
     *
     * @param  string|null  $acknowledgedProblem  see {@see self::apply()}
     */
    public function sync(KeyTarget $target, ?string $acknowledgedProblem = null): string
    {
        $current = $this->current($target);

        return $this->apply($target, $current, $current->fileSha256(), $acknowledgedProblem);
    }

    /** The manifest as committed in git HEAD; null outside a git repository, when it is not committed yet, or when git fails. */
    public function committed(KeyTarget $target): ?Recipients
    {
        $file = $target->recipientsFile();

        try {
            $process = new Process(['git', '-C', $this->vault->directory(), 'show', 'HEAD:./'.$file], null, ['GIT_OPTIONAL_LOCKS' => '0']);
            $process->setTimeout(10);
            $process->run();

            return $process->isSuccessful() ? Recipients::parse($process->getOutput(), $file) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * How a list differs from the manifest committed in git HEAD, by name: "new", "changed" (another recipient under
     * an existing name) and "removed". Empty when it cannot be told (no git, not committed) or nothing differs.
     *
     * @return array<string, array{status: 'new'|'changed'|'removed', was: string|null}>
     */
    public function changesFromCommitted(KeyTarget $target, Recipients $new): array
    {
        $old = $this->committed($target);

        if ($old === null) {
            return [];
        }

        $changes = [];

        foreach ($new->all() as $name => $recipient) {
            if (! $old->has($name)) {
                $changes[$name] = ['status' => 'new', 'was' => null];
            } elseif ($old->all()[$name] !== $recipient) {
                $changes[$name] = ['status' => 'changed', 'was' => $old->all()[$name]];
            }
        }

        foreach ($old->all() as $name => $recipient) {
            if (! $new->has($name)) {
                $changes[$name] = ['status' => 'removed', 'was' => $recipient];
            }
        }

        return $changes;
    }

    /** What is wrong between manifest and envelope (null: consistent or no manifest). Needs no key. */
    public function problem(KeyTarget $target): ?string
    {
        $path = $target->recipientsPath();

        if (! is_file($path)) {
            return null;
        }

        try {
            $recipients = Recipients::read($path);
        } catch (VaultException $e) {
            return $e->getMessage();
        }

        return Recipients::consistencyProblem($target->label, $recipients, $target->envelopePath(), $target->envelopeFile(), $target->recipientsFile(), $target->label);
    }

    /** The seed of the signing key, base64 (never printed). @throws VaultException when there is no signing key */
    private function signingSeed(): string
    {
        $resolver = $this->signing ?? throw new \LogicException('Managing the recipients of the signing key needs a SigningKeyResolver.');

        return ($resolver->resolve() ?? throw SigningKeyResolver::missingKey($resolver->envelopeHint()))->seed();
    }
}
