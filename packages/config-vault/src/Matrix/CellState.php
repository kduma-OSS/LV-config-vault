<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Matrix;

enum CellState: string
{
    /** Defined in the column's own layer, plain. */
    case Plain = 'plain';
    /** Defined in the column's own layer, encrypted. */
    case Encrypted = 'encrypted';
    /** Not defined in the column's layer; the effective value comes from a lower layer. */
    case Inherited = 'inherited';
    /** Defined nowhere in the column's chain. */
    case Missing = 'missing';
}
