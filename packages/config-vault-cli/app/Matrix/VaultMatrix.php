<?php

declare(strict_types=1);

namespace App\Matrix;

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layout\Layout;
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
        $comments = []; // column id => array<string, ?string> comment of the (last) entry of a name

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
            $comments[$id] = [];

            foreach ($document->entries() as $entry) {
                $comments[$id][$entry->name] = $entry->comment();
            }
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
                $rows[$name] = new MatrixRow($name, ($firstEntries[$name] ?? null)?->section, ($firstEntries[$name] ?? null)->comments ?? [], descriptionHint: ($firstEntries[$name] ?? null)?->comment(), descriptionHintColumn: $column->id);
            }
        }

        $disabled = [];
        $candidates = [];
        foreach ($columns as $column) {
            foreach ($documents[$column->id]->disabledEntries() as $entry) {
                $rows[$entry->name] ??= new MatrixRow($entry->name, $entry->section, $entry->comments, descriptionHint: $entry->comment(), descriptionHintColumn: $column->id, disabledOnly: true);
                $encrypted = Vault::isEncrypted($entry->value);
                $binary = ! mb_check_encoding($entry->value, 'UTF-8');
                $disabled[$column->id][$entry->name] = [
                    'value' => $encrypted || $binary ? null : $entry->value,
                    'kid' => $encrypted ? KeyPair::ciphertextKeyId($entry->value) : null,
                    'fingerprint' => $encrypted ? KeyPair::ciphertextFingerprint($entry->value) : KeyPair::fingerprint($entry->value),
                    'comment' => $entry->comment(),
                    'binary' => $binary,
                    'encrypted' => $encrypted,
                ];
            }
            foreach ($documents[$column->id]->commentedCandidates() as $entry) {
                $candidates[$column->id][$entry->name] = ($candidates[$column->id][$entry->name] ?? 0) + 1;
            }
        }

        $definitions = $rows;
        foreach ($candidates as $layerCandidates) {
            foreach (array_keys($layerCandidates) as $name) {
                $rows[$name] ??= new MatrixRow((string) $name, null, []);
            }
        }

        $cells = [];

        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $effective = self::cell($row->name, $column, $values, $comments);
                $cells[$row->name][$column->id] = new MatrixCell(
                    $effective->state,
                    $effective->value,
                    $effective->expression,
                    $effective->kid,
                    $effective->fingerprint,
                    $effective->inheritedFrom,
                    $effective->binary,
                    $effective->comment,
                    $disabled[$column->id][$row->name] ?? null,
                    ($candidates[$column->id][$row->name] ?? 0) === 1,
                );
            }
        }

        [$rows, $layout] = self::layout($vault, $rows, $definitions);

        return new Matrix($columns, $rows, $cells, $layout);
    }

    /**
     * @param  array<string, MatrixRow>  $rows
     * @param  array<string, MatrixRow>  $definitions  rows with active or parked assignments
     * @return array{list<MatrixRow>, array<string, mixed>}
     */
    private static function layout(Vault $vault, array $rows, array $definitions): array
    {
        $layout = $vault->layout();
        $effective = $layout;

        if (($layout->document['version'] ?? null) !== 1) {
            $sections = [];
            foreach ($rows as $row) {
                if ($row->section === null || trim($row->section) === '' || strlen($row->section) > 200
                    || ! mb_check_encoding($row->section, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $row->section) !== 0
                    || str_contains($row->section, '==')) {
                    continue;
                }
                $section = trim($row->section);
                $sections[$section] ??= ['name' => $section, 'items' => []];
                $sections[$section]['items'][] = ['key' => $row->name];
            }
            $effective = Layout::parse(['version' => 1, 'sections' => array_values($sections)]);
        }

        $positions = $effective->positions();
        $unassigned = array_diff_key($rows, $positions);
        $stale = array_diff_key($positions, $definitions);
        $ordered = [];

        foreach ($unassigned as $row) {
            $ordered[] = new MatrixRow($row->name, null, $row->comments, descriptionHint: $row->descriptionHint, descriptionHintColumn: $row->descriptionHintColumn, disabledOnly: $row->disabledOnly);
        }
        foreach (array_intersect_key($positions, $rows) as $key => $position) {
            $row = $rows[$key];
            $ordered[] = new MatrixRow($row->name, $position['section'], $row->comments, $position['subsection'], $position['description'], $row->descriptionHint, $row->descriptionHintColumn, $row->disabledOnly);
        }

        return [$ordered, [
            'source' => $layout->source,
            'etag' => $layout->etag,
            'writable' => $layout->reason === null,
            'reason' => $layout->reason,
            'document' => $effective->document,
            'problems' => $layout->problems,
            'unassigned' => array_map(strval(...), array_keys(array_intersect_key($unassigned, $definitions))),
            'stale' => array_map(strval(...), array_keys($stale)),
        ]];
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

    /**
     * @param  array<string, array<string, VaultEntry>>  $values
     * @param  array<string, array<string, ?string>>  $comments
     */
    private static function cell(string $name, MatrixColumn $column, array $values, array $comments): MatrixCell
    {
        $own = $values[$column->id][$name] ?? null;

        if ($own !== null) {
            return self::describe($own, null, $comments[$column->id][$name] ?? null);
        }

        $chain = match (true) {
            $column->env === null => [],
            $column->variant === null => ['default'],
            default => [$column->env, 'default'],
        };

        foreach ($chain as $id) {
            if (isset($values[$id][$name])) {
                return self::describe($values[$id][$name], $id, $comments[$id][$name] ?? null);
            }
        }

        return new MatrixCell(CellState::Missing);
    }

    private static function describe(VaultEntry $entry, ?string $inheritedFrom = null, ?string $comment = null): MatrixCell
    {
        $state = $inheritedFrom !== null ? CellState::Inherited : ($entry->encrypted ? CellState::Encrypted : CellState::Plain);

        if ($entry->encrypted) {
            return new MatrixCell($state, null, false, KeyPair::ciphertextKeyId($entry->rawValue), KeyPair::ciphertextFingerprint($entry->rawValue), $inheritedFrom, comment: $comment);
        }

        if (! mb_check_encoding($entry->rawValue, 'UTF-8')) {
            return new MatrixCell($state, null, false, null, KeyPair::fingerprint($entry->rawValue), $inheritedFrom, true, $comment);
        }

        return new MatrixCell(
            $state,
            $entry->rawValue,
            $entry->entry->getValue()->map(static fn ($v): bool => $v->getVars() !== [])->getOrElse(false),
            null,
            KeyPair::fingerprint($entry->rawValue),
            $inheritedFrom,
            comment: $comment,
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
