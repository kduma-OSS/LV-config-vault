<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\AtomicFile;
use KDuma\ConfigVault\VaultException;

/**
 * Several files that must change together (an envelope, its manifest, the signature of the manifest, a plain key): all of them are
 * staged first, so a failure while staging leaves nothing changed; the renames then follow back to back, and when one of them
 * fails the files already committed are put back as they were (content, mode, or removed when they did not exist).
 * The caller holds the {@see VaultLock}.
 */
final class FileTransaction
{
    /** @var array<string, string> path => staged file */
    private array $staged = [];

    /** @var list<string> */
    private array $removals = [];

    /** @var array<string, array{old: string|null, mode: int|null}> */
    private array $previous = [];

    /**
     * @param  (\Closure(string): bool)|null  $unlink  replaces unlink() (tests)
     * @param  (\Closure(string, string, int|null): void)|null  $restoreFile  replaces AtomicFile::write() when a file is put back (tests)
     */
    public function __construct(private readonly ?\Closure $unlink = null, private readonly ?\Closure $restoreFile = null) {}

    /** @throws VaultException when the file cannot be staged (everything staged so far is discarded) */
    public function add(string $path, #[\SensitiveParameter] string $contents, ?int $mode = null): void
    {
        try {
            $this->staged[$path] = AtomicFile::stage($path, $contents, $mode);
        } catch (VaultException $e) {
            $this->discard();

            throw $e;
        }

        $exists = is_file($path);
        $this->previous[$path] = ['old' => $exists ? (string) file_get_contents($path) : null, 'mode' => $exists ? fileperms($path) & 0777 : null];
    }

    /** Deletes the file after every rename succeeded (a stale copy that would shadow the new one); put back when anything fails. */
    public function remove(string $path): void
    {
        if (! is_file($path)) {
            return;
        }

        $this->previous[$path] = ['old' => (string) file_get_contents($path), 'mode' => fileperms($path) & 0777];
        $this->removals[] = $path;
    }

    /**
     * Commits in the order of add(). When a rename fails, every file committed before is restored and the failure is rethrown.
     *
     * @throws VaultException
     */
    public function commit(): void
    {
        $done = [];

        try {
            foreach ($this->staged as $path => $staged) {
                unset($this->staged[$path]); // commit() discards it when it fails
                AtomicFile::commit($staged, $path);
                $done[] = $path;
            }

            foreach ($this->removals as $path) {
                if (! $this->unlink($path)) {
                    // not done: the file is still there as it was, restoring it could only fail again and hide the rest
                    throw VaultException::invalidFile(basename($path), 'cannot remove file');
                }

                $done[] = $path;
            }
        } catch (VaultException $e) {
            $this->discard();
            $this->restore($done);

            throw $e;
        }
    }

    /** Removes the staged files that were not committed. */
    public function discard(): void
    {
        array_map(AtomicFile::discard(...), $this->staged);
        $this->staged = [];
        $this->removals = [];
    }

    /**
     * Puts the files back as they were before commit() (also for a failure the caller notices after it, such as a plain key that
     * cannot be removed). Safe to call after a failed commit(): then the files are restored already and this does it once more.
     *
     * @param  list<string>|null  $paths  default: every file of the transaction
     *
     * @throws VaultException when a file cannot be put back
     */
    public function restore(?array $paths = null): void
    {
        $failed = [];

        // a file that cannot be put back must not stop the others from being restored
        foreach (array_reverse($paths ?? array_keys($this->previous)) as $path) {
            ['old' => $old, 'mode' => $mode] = $this->previous[$path];

            try {
                if ($old === null) {
                    if (is_file($path) && ! $this->unlink($path)) {
                        throw VaultException::invalidFile(basename($path), 'cannot remove file');
                    }
                } elseif ($this->restoreFile !== null) {
                    ($this->restoreFile)($path, $old, $mode);
                } else {
                    AtomicFile::write($path, $old, $mode);
                }
            } catch (VaultException $e) {
                $failed[] = basename($path).' ('.$e->getMessage().')';
            }
        }

        if ($failed !== []) {
            throw VaultException::writeFailed('Could not put back: '.implode(', ', $failed).'.', null);
        }
    }

    private function unlink(string $path): bool
    {
        if ($this->unlink !== null) {
            return ($this->unlink)($path);
        }

        set_error_handler(static fn (): bool => true);

        try {
            return unlink($path);
        } finally {
            restore_error_handler();
        }
    }
}
