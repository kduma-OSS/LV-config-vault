<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

/** The result of the changes does not pass Vault::check(); nothing was written. */
final class SaveRejected extends \RuntimeException
{
    /** @param  list<string>  $messages */
    public function __construct(public readonly array $messages)
    {
        parent::__construct('Vault: the result has problems.');
    }
}
