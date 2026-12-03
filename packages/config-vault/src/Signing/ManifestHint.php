<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Signing;

/** What the files alone say about vault/{env}.sig, without any key (see {@see ManifestVerifier::hint()}). Never "signed". */
enum ManifestHint: string
{
    /** There is no signature file. */
    case Missing = 'missing';
    /** The signature file or a layer cannot be read or parsed. */
    case Unreadable = 'unreadable';
    /** The recorded manifest hash equals the current manifest. Unverified: anyone can write that hash. */
    case InStep = 'in-step';
    /** The vault changed since the recorded manifest hash. */
    case OutOfStep = 'out-of-step';
}
