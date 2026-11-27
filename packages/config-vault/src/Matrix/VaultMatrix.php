<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Matrix;

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultEntry;
use KDuma\ConfigVault\VaultException;

/**
 * Builds the matrix of a vault without any private key. Rows: the names of default.env in file order, then names in order of
 * first appearance going through the columns (default, then every environment followed by its variants).
 */
final class VaultMatrix
{
    public static function build(Vault $vault): Matrix
    {
        $columns = [];
        $values = []; // column id => array<string, VaultEntry>
        $documents = []; // column id => LayerDocument

        foreach (self::layers($vault) as [$id, $env, $variant]) {
            $path = $env === null ? $vault->defaultPath() : $vault->layerPath($env, $variant);
            $link = is_link($path); // never read through a symlink
            $document = $link ? LayerDocument::parse(basename($path), '') : LayerDocument::read($path);
            $exists = is_file($path);
            $reason = $link ? 'is a symbolic link; edit it by hand' : $document->reason();
            $entries = [];

            if ($exists && ! $link) {
                try {
                    $entries = $vault->readLayer($path);
                } catch (VaultException $e) {
                    $reason = $e->getMessage();
                }
            }

            $values[$id] = $entries;
            $documents[$id] = $document;
            $columns[] = new MatrixColumn($id, $env, $variant, basename($path), $exists, $exists && ! $link ? $document->etag() : null, $reason === null, $reason, $exists && ! $link ? self::sectionInfo($document) : []);
        }

        $rows = [];

        foreach ($columns as $column) {
            $firstEntries = [];

            foreach ($documents[$column->id]->entries() as $entry) {
                $firstEntries[$entry->name] ??= $entry;
            }

            foreach (array_keys($values[$column->id]) as $name) {
                $name = (string) $name;

                if (isset($rows[$name])) {
                    continue;
                }
                $rows[$name] = new MatrixRow($name, ($firstEntries[$name] ?? null)?->section, ($firstEntries[$name] ?? null)->comments ?? []);
            }
        }

        $cells = [];

        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $cells[$row->name][$column->id] = self::cell($row->name, $column, $values);
            }
        }

        return new Matrix($columns, array_values($rows), $cells);
    }

    /**
     * @return list<array{0: string, 1: ?string, 2: ?string}> [column id, env, variant]
     */
    private static function layers(Vault $vault): array
    {
        $layers = [['default', null, null]];

        foreach ($vault->environments() as $env) {
            $layers[] = [$env, $env, null];

            foreach ($vault->variants($env) as $variant) {
                $layers[] = [$env.'.'.$variant, $env, $variant];
            }
        }

        return $layers;
    }

    /** @param  array<string, array<string, VaultEntry>>  $values */
    private static function cell(string $name, MatrixColumn $column, array $values): MatrixCell
    {
        $own = $values[$column->id][$name] ?? null;

        if ($own !== null) {
            return self::describe($own);
        }

        $chain = match (true) {
            $column->env === null => [],
            $column->variant === null => ['default'],
            default => [$column->env, 'default'],
        };

        foreach ($chain as $id) {
            if (isset($values[$id][$name])) {
                return self::describe($values[$id][$name], $id);
            }
        }

        return new MatrixCell(CellState::Missing);
    }

    private static function describe(VaultEntry $entry, ?string $inheritedFrom = null): MatrixCell
    {
        $state = $inheritedFrom !== null ? CellState::Inherited : ($entry->encrypted ? CellState::Encrypted : CellState::Plain);

        if ($entry->encrypted) {
            return new MatrixCell($state, null, false, KeyPair::ciphertextKeyId($entry->rawValue), KeyPair::ciphertextFingerprint($entry->rawValue), $inheritedFrom);
        }

        if (! mb_check_encoding($entry->rawValue, 'UTF-8')) {
            return new MatrixCell($state, null, false, null, KeyPair::fingerprint($entry->rawValue), $inheritedFrom, true);
        }

        return new MatrixCell(
            $state,
            $entry->rawValue,
            $entry->entry->getValue()->map(static fn ($v): bool => $v->getVars() !== [])->getOrElse(false),
            null,
            KeyPair::fingerprint($entry->rawValue),
            $inheritedFrom,
        );
    }

    /** @return list<array{name: string, entries: int, keys: list<string>}> */
    private static function sectionInfo(LayerDocument $document): array
    {
        $keys = [];
        foreach ($document->entries() as $entry) {
            if ($entry->section !== null) {
                $keys[$entry->section][] = $entry->name;
            }
        }

        return array_map(static fn (string $name): array => ['name' => $name, 'entries' => count($keys[$name] ?? []), 'keys' => $keys[$name] ?? []], $document->sections());
    }
}
