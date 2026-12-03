<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Dotenv\Repository\RepositoryInterface;

/**
 * A repository that reads reserved names ({@see Vault::isReservedName()}) as undefined and passes everything else through.
 * The loader interpolates ${VAR} through get(), so key material of the real environment cannot leak into another variable.
 *
 * @internal
 */
final readonly class ReservedHidingRepository implements RepositoryInterface
{
    public function __construct(private RepositoryInterface $inner) {}

    #[\Override]
    public function has(string $name): bool
    {
        return ! Vault::isReservedName($name) && $this->inner->has($name);
    }

    #[\Override]
    public function get(string $name): ?string
    {
        return Vault::isReservedName($name) ? null : $this->inner->get($name);
    }

    #[\Override]
    public function set(string $name, string $value): bool
    {
        return $this->inner->set($name, $value);
    }

    #[\Override]
    public function clear(string $name): bool
    {
        return $this->inner->clear($name);
    }
}
