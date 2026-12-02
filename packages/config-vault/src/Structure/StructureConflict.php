<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Structure;

use KDuma\ConfigVault\VaultException;

/** The comment above a key in one layer differs from its description and cannot be kept as that layer's note. */
final class StructureConflict extends VaultException
{
    public function __construct(public readonly string $key, public readonly string $layerFile)
    {
        parent::__construct(sprintf(
            'Vault: the comment above %s in %s differs from its description and is not a single line (or the key already has a layer note); resolve it first.',
            $key,
            $layerFile,
        ));
    }
}
