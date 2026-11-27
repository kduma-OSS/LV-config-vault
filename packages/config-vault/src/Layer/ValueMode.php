<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layer;

enum ValueMode
{
    /** Written as a literal: no ${VAR} interpolation. */
    case Literal;
    /** Written with ${VAR} references kept, they interpolate when the vault is loaded. */
    case Expression;
    /** The value is a vault:v1 ciphertext, written as it is. */
    case Ciphertext;
}
