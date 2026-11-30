<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

/** A key command for another environment is still running (the editor unlocks one key at a time). */
final class KeyBusy extends \RuntimeException
{
    public function __construct(public readonly string $env)
    {
        parent::__construct(sprintf('Vault: the key of environment "%s" is being unlocked.', $env));
    }
}
