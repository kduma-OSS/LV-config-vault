<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Repository\Adapter\ReaderInterface;
use Dotenv\Repository\RepositoryInterface;
use PhpOption\Option;

/**
 * Read-only view of a dotenv repository (the real environment) for a repository built from adapters.
 *
 * @internal
 */
final readonly class EnvironmentReader implements ReaderInterface
{
    public function __construct(private RepositoryInterface $environment) {}

    /**
     * @param  non-empty-string  $name
     * @return Option<string>
     */
    #[\Override]
    public function read(string $name): Option
    {
        return Option::fromValue($this->environment->get($name), null);
    }
}
