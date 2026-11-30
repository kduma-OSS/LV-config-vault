<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

/** How `vault:access init` brings an environment under a recipients manifest. */
enum InitMode
{
    /** No key pair yet: generate it, wrapped for the recipients (the private key is shown once). */
    case Generate;

    /** A key pair exists (envelope, plain file or server-only): wrap the current key for the recipients. */
    case Rewrap;
}
