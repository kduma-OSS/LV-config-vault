<?php

declare(strict_types=1);

namespace Support\Vault;

/**
 * Exclusive flock on vault/.lock: read-modify-write of two vault commands must not interleave.
 */
final class VaultLock
{
    /**
     * @template T
     *
     * @param  \Closure(): T  $action
     * @param  bool  $wait  false fails at once with a VaultException when somebody else holds the lock
     * @return T
     */
    public static function run(string $directory, \Closure $action, bool $wait = true): mixed
    {
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw VaultException::invalidFile(basename($directory), 'cannot create the vault directory');
        }

        $lock = fopen($directory.'/.lock', 'c');

        if ($lock === false) {
            throw VaultException::invalidFile('.lock', 'cannot open the lock file');
        }

        if (! flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($lock);

            throw $wait ? VaultException::invalidFile('.lock', 'cannot lock the vault directory') : VaultException::locked();
        }

        try {
            return $action();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
