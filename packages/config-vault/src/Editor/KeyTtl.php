<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

/** Remembers when the private key was last used, so the editor can forget it after the TTL. */
final class KeyTtl
{
    private ?float $last = null;

    public function touch(): void
    {
        $this->last = hrtime(true) / 1e9;
    }

    /** True once (then it resets) when $seconds passed since the last touch. */
    public function expired(int $seconds): bool
    {
        if ($this->last === null || hrtime(true) / 1e9 - $this->last < $seconds) {
            return false;
        }

        $this->last = null;

        return true;
    }
}
