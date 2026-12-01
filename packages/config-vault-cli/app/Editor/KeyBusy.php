<?php

declare(strict_types=1);

namespace App\Editor;

/** A key command for another key is still running (the editor unlocks one key at a time). */
final class KeyBusy extends \RuntimeException
{
    /** @param  string  $env  label of the key being unlocked (the `env` field of the API error) */
    public function __construct(public readonly string $env, ?string $displayName = null)
    {
        parent::__construct(sprintf('Vault: the key of %s is being unlocked.', $displayName ?? sprintf('environment "%s"', $env)));
    }
}
