<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * Exclusive lock that serialises the writes of one vault (editor saves, key generation, re-wrapping, recipient changes).
 * The file is never deleted (that would race); `.vault-*` is gitignored. flock() is not re-entrant across handles:
 * never acquire the lock again while holding it.
 */
final class VaultLock
{
    /** @param  resource|null  $handle */
    private function __construct(private $handle) {}

    /** @throws VaultException when the lock cannot be taken */
    public static function acquire(string $directory): self
    {
        if (! is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        $handle = @fopen($directory.'/.vault-lock', 'c');

        if ($handle === false || ! flock($handle, LOCK_EX)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw new VaultException('Vault: cannot lock the vault for saving; nothing was saved.');
        }

        return new self($handle);
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
