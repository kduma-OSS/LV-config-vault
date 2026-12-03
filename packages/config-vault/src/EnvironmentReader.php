<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Repository\Adapter\ReaderInterface;
use Dotenv\Repository\RepositoryInterface;
use PhpOption\Option;

/**
 * Read-only view of a dotenv repository (the real environment) for a repository built from adapters.
 * Reserved names (key variables, trust settings: {@see Vault::isReservedName()}) always read as undefined, so
 * ${VAR} interpolation can never copy them into another variable.
 * Names in $hidden read as undefined (e.g. values the environment holds only because a vault was loaded into it).
 *
 * @internal
 */
final readonly class EnvironmentReader implements ReaderInterface
{
    /** @param  list<string>  $hidden */
    public function __construct(
        private RepositoryInterface $environment,
        private array $hidden = [],
    ) {}

    /**
     * @param  non-empty-string  $name
     * @return Option<string>
     */
    #[\Override]
    public function read(string $name): Option
    {
        if (in_array($name, $this->hidden, true) || Vault::isReservedName($name)) {
            return Option::fromValue(null);
        }

        return Option::fromValue($this->environment->get($name), null);
    }
}
