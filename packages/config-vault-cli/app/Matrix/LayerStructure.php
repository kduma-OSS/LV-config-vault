<?php

declare(strict_types=1);

namespace App\Matrix;

use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Structure\VaultStructure;
use KDuma\ConfigVault\Vault;

/** The merged structure of a vault like {@see Vault::structure()} (read through the Vault, so the snapshot of a frozen one), except that a layer file that is a symbolic link is never read (it counts as empty and makes the structure read-only). */
final class LayerStructure
{
    public static function read(Vault $vault): VaultStructure
    {
        $documents = [];
        $linked = [];

        foreach (VaultStructure::layerPaths($vault) as $path) {
            $file = basename($path);
            $linked[$file] = is_link($path);
            $documents[$file] = $linked[$file] ? LayerDocument::parse($file, '') : $vault->readDocument($path);
        }

        return VaultStructure::fromDocuments($documents, $linked);
    }
}
