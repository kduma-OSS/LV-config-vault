<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/**
 * Writes files through a temporary file in the same directory, so readers never see a partial file.
 * The temporary file gets its final mode before any content is written.
 */
final class AtomicFile
{
    /**
     * Runs the I/O with PHP warnings turned into exceptions and reports any failure as a VaultException
     * (the original message may contain paths and is not shown).
     *
     * @param  int|null  $mode  null keeps the mode of an existing file (new files follow the umask)
     */
    public static function write(string $path, #[\SensitiveParameter] string $contents, ?int $mode = null): void
    {
        self::commit(self::stage($path, $contents, $mode), $path);
    }

    /**
     * First half of write(): puts the content into a temporary file next to $path (final mode, fsynced) and returns its path.
     * Hand it to commit() or discard().
     *
     * @param  int|null  $mode  null keeps the mode of an existing file (new files follow the umask)
     */
    public static function stage(string $path, #[\SensitiveParameter] string $contents, ?int $mode = null): string
    {
        $tmp = null;

        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $dir = dirname($path);

            if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new \RuntimeException('cannot create directory');
            }

            $mode ??= is_file($path) ? (fileperms($path) & 0777) : (0666 & ~umask());
            $tmp = tempnam($dir, '.vault-');
            chmod($tmp, $mode); // before the content lands in the file
            $handle = fopen($tmp, 'wb');

            try {
                if (fwrite($handle, $contents) !== strlen($contents) || ! fflush($handle)) {
                    throw new \RuntimeException('write failed');
                }

                fsync($handle);
            } finally {
                fclose($handle);
            }

            return $tmp;
        } catch (\Throwable) {
            if ($tmp !== null && is_file($tmp)) {
                unlink($tmp);
            }

            throw VaultException::invalidFile(basename($path), 'cannot write file');
        } finally {
            restore_error_handler();
        }
    }

    /** Second half of write(): atomically moves a staged file over $path. The staged file is removed when that fails. */
    public static function commit(string $staged, string $path): void
    {
        set_error_handler(static fn (): bool => true); // the reason may contain paths; only the outcome matters

        try {
            $renamed = rename($staged, $path);
        } finally {
            restore_error_handler();
        }

        if (! $renamed) {
            self::discard($staged);

            throw VaultException::invalidFile(basename($path), 'cannot write file');
        }
    }

    /** Removes a staged file that will not be committed. */
    public static function discard(string $staged): void
    {
        if (is_file($staged)) {
            @unlink($staged);
        }
    }
}
