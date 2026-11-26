<?php

declare(strict_types=1);

namespace Support\Vault;

/**
 * Writes files through a temporary file in the same directory, so readers never see a partial file.
 * The temporary file gets its final mode before any content is written.
 */
final class AtomicFile
{
    /**
     * @param  int|null  $mode  null keeps the mode of an existing file (new files follow the umask)
     */
    public static function write(string $path, #[\SensitiveParameter] string $contents, ?int $mode = null): void
    {
        $tmp = self::stage($path, $contents, $mode);

        try {
            self::commit($tmp, $path);
        } catch (VaultException $e) {
            self::discard($tmp);

            throw $e;
        }
    }

    /**
     * Writes the contents to a temporary file next to $path and returns its location.
     * Pass it to commit() to put it in place or to discard() to drop it.
     */
    public static function stage(string $path, #[\SensitiveParameter] string $contents, ?int $mode = null): string
    {
        return self::guard($path, static function () use ($path, $contents, $mode): string {
            $dir = dirname($path);

            if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new \RuntimeException('cannot create directory');
            }

            $mode ??= is_file($path) ? (fileperms($path) & 0777) : (0666 & ~umask());
            $tmp = tempnam($dir, '.vault-');

            if ($tmp === false) {
                throw new \RuntimeException('cannot create temporary file');
            }

            try {
                if (! chmod($tmp, $mode)) { // before the content lands in the file
                    throw new \RuntimeException('chmod failed');
                }

                $handle = fopen($tmp, 'wb');

                try {
                    if (fwrite($handle, $contents) !== strlen($contents) || ! fflush($handle)) {
                        throw new \RuntimeException('write failed');
                    }

                    fsync($handle);
                } finally {
                    fclose($handle);
                }
            } catch (\Throwable $e) {
                self::discard($tmp);

                throw $e;
            }

            return $tmp;
        });
    }

    /** On failure the temporary file stays, the caller decides whether to discard it. */
    public static function commit(string $tmp, string $path): void
    {
        self::guard($path, static function () use ($tmp, $path): void {
            if (! rename($tmp, $path)) {
                throw new \RuntimeException('rename failed');
            }
        });
    }

    public static function discard(string $tmp): void
    {
        if (is_file($tmp)) {
            unlink($tmp);
        }
    }

    /**
     * Runs the I/O with PHP warnings turned into exceptions, and reports any failure as a VaultException
     * (the original message may contain paths and is not shown).
     *
     * @template T
     *
     * @param  \Closure(): T  $io
     * @return T
     */
    private static function guard(string $path, \Closure $io): mixed
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            return $io();
        } catch (\Throwable) {
            throw VaultException::invalidFile(basename($path), 'cannot write file');
        } finally {
            restore_error_handler();
        }
    }
}
