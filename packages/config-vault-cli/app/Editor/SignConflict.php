<?php

declare(strict_types=1);

namespace App\Editor;

/** An environment changed on disk since the manifest hash the user reviewed was taken; nothing was signed, except the $signed environments in the rare case that the change happened while signing. */
final class SignConflict extends \RuntimeException
{
    /**
     * @param  list<string>  $envs  changed since they were reviewed
     * @param  list<string>  $signed  signed before the change was found (empty: nothing was signed)
     */
    public function __construct(public readonly array $envs, public readonly array $signed = [])
    {
        $quote = static fn (array $names): string => implode(', ', array_map(static fn (string $env): string => '"'.$env.'"', $names));

        parent::__construct(sprintf('Vault: %s changed since it was reviewed; %s. Review the changes and try again.', $quote($envs), $signed === [] ? 'nothing was signed' : 'already signed: '.$quote($signed).' (commit their .sig files or sign again)'));
    }
}
