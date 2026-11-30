<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * Decrypts exactly one encrypted entry of a column's own layer file: the only place where an editor (web or terminal) gets a plaintext.
 * Rules: the column must exist in the matrix, `default` has nothing encrypted, a symbolic link is never read through, inherited cells are
 * revealed in the column that defines them. Messages never contain values.
 */
final readonly class CellRevealer
{
    /** @param  ?\Closure(): void  $onReveal  called when a reveal needs the private key (resets the key TTL) */
    public function __construct(
        private Vault $vault,
        private KeyResolver $keys,
        private ?\Closure $onReveal = null,
    ) {}

    /**
     * Validates the request (column, layer file, encrypted entry) without touching any key.
     *
     * @return array{env: string, name: string, rawValue: string}
     *
     * @throws VaultException
     */
    public function locate(string $column, string $name): array
    {
        $columns = ChangeSet::columns($this->vault);

        if (! isset($columns[$column]) || ! Vault::isValidVariableName($name)) {
            throw new VaultException('Vault: reveal needs a "column" and a "name" of a variable.');
        }
        [$env, $variant] = $columns[$column];

        if ($env === null) {
            throw new VaultException('Vault: default.env holds no encrypted values.');
        }

        $path = $this->vault->layerPath($env, $variant);

        if (is_link($path)) {
            throw new VaultException(sprintf('Vault: the file of column "%s" is a symbolic link; the editor does not read through it.', $column));
        }

        $entry = is_file($path) ? ($this->vault->readLayer($path)[$name] ?? null) : null;

        if ($entry === null) {
            throw new VaultException(sprintf('Vault: %s is not defined in the file of column "%s"; if it is inherited, reveal it in the column that defines it.', $name, $column));
        }

        if (! $entry->encrypted) {
            throw new VaultException(sprintf('Vault: %s is not encrypted in column "%s".', $name, $column));
        }

        return ['env' => $env, 'name' => $name, 'rawValue' => $entry->rawValue];
    }

    /** @throws VaultException */
    public function reveal(string $column, string $name): string
    {
        ['env' => $env, 'rawValue' => $rawValue] = $this->locate($column, $name);

        $key = $this->keys->resolve($env)
            ?? throw VaultException::missingKey($env, [$name], $this->keys->ignoredGenericKey($env), $this->keys->envelopeNeedsSetup($env));

        if ($this->onReveal !== null) {
            ($this->onReveal)();
        }

        return $key->open($env, $name, $rawValue);
    }
}
