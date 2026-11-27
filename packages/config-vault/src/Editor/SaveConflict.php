<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

/** A file changed on disk since its etag was read (or was created meanwhile). */
final class SaveConflict extends \RuntimeException
{
    /** @param  list<string>  $files */
    public function __construct(public readonly array $files)
    {
        parent::__construct('Vault: files changed on disk since they were read: '.implode(', ', $files));
    }
}
