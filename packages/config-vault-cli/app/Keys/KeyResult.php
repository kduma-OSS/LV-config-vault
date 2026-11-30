<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\KeyPair;

/** Outcome of {@see KeyManager::generate()}. */
final readonly class KeyResult
{
    public function __construct(
        public KeyPair $pair,
        public bool $rotated,
        /** The private key is stored only age-encrypted (and has to be shown once). */
        public bool $wrapped,
        /** Number of layer files re-encrypted (rotation only). */
        public int $reencryptedFiles,
        /** A plain {env}.decrypt.key of the old pair was removed (after wrapping). */
        public bool $removedStaleKey,
    ) {}
}
