<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor\Http;

/**
 * A request that cannot be served; the status is sent as an empty response and the connection is closed.
 * The message is for tests and debugging only and never reaches the client.
 */
final class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message !== '' ? $message : 'HTTP '.$status);
    }
}
