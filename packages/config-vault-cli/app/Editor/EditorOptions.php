<?php

declare(strict_types=1);

namespace App\Editor;

final readonly class EditorOptions
{
    /**
     * @param  int  $port  port on 127.0.0.1 (0 = random free port)
     * @param  int  $idleSeconds  the server stops after this long without an authenticated request
     * @param  bool  $reveal  allow revealing single secrets (needs a KeyResolver)
     * @param  int  $keyTtlSeconds  the private key is forgotten this long after the last reveal
     * @param  int  $signingKeySeconds  an unlocked signing key nobody signed with is forgotten this long after the unlock (never the reveal TTL)
     * @param  int  $readTimeoutSeconds  a request must be complete this long after the connection was accepted
     */
    public function __construct(
        public int $port = 0,
        public int $idleSeconds = 900,
        public int $readTimeoutSeconds = 10,
        public int $maxHeaderBytes = 16384,
        public int $maxBodyBytes = 1048576,
        public int $maxConnections = 16,
        public bool $reveal = false,
        public int $keyTtlSeconds = 300,
        public int $signingKeySeconds = 60,
    ) {
        if ($port < 0 || $port > 65535) {
            throw new \InvalidArgumentException('The port must be between 0 and 65535.');
        }

        foreach (['idle seconds' => $idleSeconds, 'read timeout' => $readTimeoutSeconds, 'maximum header size' => $maxHeaderBytes, 'maximum connections' => $maxConnections, 'key TTL' => $keyTtlSeconds, 'signing key deadline' => $signingKeySeconds] as $label => $value) {
            if ($value < 1) {
                throw new \InvalidArgumentException(sprintf('The %s must be at least 1.', $label));
            }
        }

        if ($maxBodyBytes < 0) {
            throw new \InvalidArgumentException('The maximum body size cannot be negative.');
        }
    }
}
