<?php

declare(strict_types=1);

namespace App\Editor;

/** An environment changed on disk since the manifest hash the user reviewed was taken; nothing was signed. */
final class SignConflict extends \RuntimeException
{
    /** @param  list<string>  $envs */
    public function __construct(public readonly array $envs)
    {
        parent::__construct(sprintf('Vault: %s changed since it was reviewed; nothing was signed. Review the changes and try again.', implode(', ', array_map(static fn (string $env): string => '"'.$env.'"', $envs))));
    }
}
