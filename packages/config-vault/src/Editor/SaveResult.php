<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

final readonly class SaveResult
{
    /** @param  list<string>  $saved  names of the files written */
    public function __construct(public array $saved) {}
}
