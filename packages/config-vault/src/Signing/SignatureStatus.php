<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

enum SignatureStatus: string
{
    /** A signature verifies under a trusted key. */
    case Valid = 'valid';
    /** There is no signature file. */
    case Missing = 'missing';
    /** The vault changed after it was signed. */
    case Stale = 'stale';
    /** The vault is signed, but by none of the trusted keys. */
    case Untrusted = 'untrusted';
    /** The signature file is malformed or a signature does not verify. */
    case Invalid = 'invalid';
}
