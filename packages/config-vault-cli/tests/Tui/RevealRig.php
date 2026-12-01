<?php

declare(strict_types=1);

namespace Tests\Tui;

use App\Tui\SecretReveal;
use KDuma\ConfigVault\KeyResolver;

/** What a reveal test holds on to: the session, the resolver behind it and the vault directory (see tests/Unit/Tui/SecretRevealTest.php). */
final class RevealRig
{
    public SecretReveal $reveal;

    public function __construct(
        public readonly TuiSession $s,
        public readonly KeyResolver $keys,
        public readonly string $dir,
    ) {}

    /** How often the counting key command ran. */
    public function runs(): int
    {
        $file = $this->dir.'/count.txt';

        return is_file($file) ? count(file($file)) : 0;
    }
}
