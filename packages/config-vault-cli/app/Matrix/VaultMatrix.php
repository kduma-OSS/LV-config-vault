<?php

declare(strict_types=1);

namespace App\Matrix;

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layout\Layout;
use KDuma\ConfigVault\Structure\VaultStructure;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultEntry;
use KDuma\ConfigVault\VaultException;

/**
 * Builds the matrix of a vault without any private key. Rows follow the merged structure of the layer files (see
 * {@see VaultStructure}): Unassigned keys first, then every section with its own keys before its subsections.
 */
final class VaultMatrix
{
    public static function build(Vault $vault): Matrix
    {
        $columns = [];
        $values = []; // column id => array<string, VaultEntry>
        $documents = []; // column id => LayerDocument
        $notes = []; // column id => array<string, ?string> layer note (inline comment) of the entry of a name

        foreach (self::layers($vault) as [$id, $env, $variant]) {
            $path = $env === null ? $vault->defaultPath() : $vault->layerPath($env, $variant);
            $link = is_link($path); // never read through a symlink
            // the content comes from the Vault (the snapshot of a frozen one), never straight from the disk; only the symlink check is live (a snapshot has no links)
            $content = $link ? null : $vault->readFile($path);
            $document = LayerDocument::parse(basename($path), $content ?? '');
            $exists = $link ? is_file($path) : $content !== null;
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
            $notes[$id] = [];

            foreach ($document->entries() as $entry) {
                $notes[$id][$entry->name] = $entry->note();
            }
            $candidates = [];
            if ($reason === null) {
                $counts = array_count_values(array_column($document->commentedCandidates(), 'name'));
                $parked = array_fill_keys(array_column($document->disabledEntries(), 'name'), true);
                $candidates = array_keys(array_diff_key(array_filter($counts, static fn (int $count): bool => $count === 1), $parked));
            }

            $columns[] = new MatrixColumn($id, $env, $variant, basename($path), $exists, $exists && ! $link ? $document->etag() : null, $reason === null, $reason, $exists && ! $link ? self::sectionInfo($document) : [], $candidates);
        }

        $structure = LayerStructure::read($vault);
        $layout = self::layout($structure, $columns);
        $placement = self::placement($layout['document']);

        foreach ($structure->descriptions() as $key => $text) { // keys that belong to no group keep their description
            if (! isset($placement[$key])) {
                try {
                    Layout::validateDescription($text);
                    $placement[$key] = [null, null, $text, null];
                } catch (VaultException) {
                    // shown without it
                }
            }
        }
        $known = []; // names with a value, a parked definition or a placeholder (default.env) in a layer that could be read

        foreach ($columns as $column) {
            foreach ([...array_keys($values[$column->id]), ...array_column($documents[$column->id]->disabledEntries(), 'name'), ...array_column($documents[$column->id]->placeholders(), 'name')] as $name) {
                $known[(string) $name] = true;
            }
        }
        $names = array_map(strval(...), array_keys(array_intersect_key(array_fill_keys($structure->unassigned(), true) + $placement, $known) + $known)); // keys in no group first

        $rows = [];

        foreach ($names as $name) {
            [$section, $subsection, $description, $heading] = $placement[$name] ?? [null, null, null, null];
            $rows[$name] = new MatrixRow($name, $section, $subsection, $description, false, $heading);
        }

        $disabled = [];
        foreach ($columns as $column) {
            foreach ($documents[$column->id]->disabledEntries() as $entry) {
                $encrypted = Vault::isEncrypted($entry->value);
                $binary = ! mb_check_encoding($entry->value, 'UTF-8');
                $disabled[$column->id][$entry->name] = [
                    'value' => $encrypted || $binary ? null : $entry->value,
                    'kid' => $encrypted ? KeyPair::ciphertextKeyId($entry->value) : null,
                    'fingerprint' => $encrypted ? KeyPair::ciphertextFingerprint($entry->value) : KeyPair::fingerprint($entry->value),
                    'comment' => $entry->note(),
                    'binary' => $binary,
                    'encrypted' => $encrypted,
                ];
            }
        }

        $cells = [];

        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $effective = self::cell($row->name, $column, $values, $notes);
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
                    in_array($row->name, $column->commentedCandidates, true),
                );
            }
        }

        $rows = array_values(array_map(
            static fn (MatrixRow $row): MatrixRow => new MatrixRow($row->name, $row->section, $row->subsection, $row->description, ! array_any($columns, static fn (MatrixColumn $column): bool => isset($values[$column->id][$row->name])) && array_any($columns, static fn (MatrixColumn $column): bool => isset($disabled[$column->id][$row->name])), $row->heading),
            $rows,
        ));

        return new Matrix($columns, $rows, $cells, $layout);
    }

    /**
     * Where every key sits in the structure document.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, array{0: ?string, 1: ?string, 2: ?string, 3: ?string}> key => [section, subsection, shared description, heading]; section null = Unassigned
     */
    private static function placement(array $document): array
    {
        $placement = [];

        foreach ($document['sections'] as $section) {
            $heading = null;

            foreach ($section['items'] as $item) {
                if (isset($item['key'])) {
                    $placement[$item['key']] = [$section['name'], null, $item['description'] ?? null, $heading];
                } elseif (isset($item['heading']) || isset($item['separator'])) {
                    $heading = $item['heading'] ?? null; // a separator ends the run of the heading above it
                } else {
                    $heading = null;

                    foreach ($item['items'] as $child) {
                        if (isset($child['key'])) {
                            $placement[$child['key']] = [$section['name'], $item['group'], $child['description'] ?? null, $heading];
                        } else {
                            $heading = $child['heading'] ?? null;
                        }
                    }
                }
            }
        }

        return $placement;
    }

    /**
     * @param  list<MatrixColumn>  $columns
     * @return array<string, mixed>
     */
    private static function layout(VaultStructure $structure, array $columns): array
    {
        $reason = $structure->reason();

        foreach ($columns as $column) {
            if ($reason === null && $column->exists && ! $column->editable) {
                $reason = $column->file.': '.($column->reason ?? 'cannot be edited');
            }
        }

        $etags = [];

        foreach ($columns as $column) {
            $etags[$column->file] = $column->etag;
        }

        $document = $structure->document();

        try {
            Layout::parse($document);
        } catch (VaultException) { // a stored description or note the editors would refuse (a control character): shown cleaned, never rewritten
            $document = self::cleaned($document);
            $reason ??= 'a description or note has characters the editors cannot keep; edit the layer files by hand';
        }

        return [
            'source' => 'layers',
            'writable' => $reason === null,
            'reason' => $reason,
            'document' => $document,
            'drift' => $structure->drift(),
            'inlineCandidates' => $structure->inlineDescriptionCandidates(),
            'etags' => $etags,
        ];
    }

    /**
     * The document with every description and note that cannot be edited shown with its control characters as spaces (dropped when
     * it still is not valid).
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private static function cleaned(array $document): array
    {
        $clean = static function (?string $text, bool $description): ?string {
            if ($text === null) {
                return null;
            }

            try {
                $description ? Layout::validateDescription($text) : Layout::validateNote($text);

                return $text;
            } catch (VaultException) {
                $text = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', ' ', mb_scrub($text, 'UTF-8'));

                try {
                    $description ? Layout::validateDescription($text) : Layout::validateNote($text);

                    return $text;
                } catch (VaultException) {
                    return null;
                }
            }
        };
        $cleanItem = static function (array $item) use ($clean): array {
            if (isset($item['separator'])) {
                return $item;
            }

            if (isset($item['heading'])) {
                $note = $clean($item['note'] ?? null, false);

                return $note === null ? ['heading' => $item['heading']] : ['heading' => $item['heading'], 'note' => $note];
            }
            $text = $clean($item['description'] ?? null, true);
            unset($item['description']);

            return $text === null ? $item : $item + ['description' => $text];
        };

        foreach ($document['sections'] as $i => $section) {
            $note = $clean($section['note'] ?? null, false);
            unset($section['note']);

            foreach ($section['items'] as $j => $item) {
                if (isset($item['group'])) {
                    $groupNote = $clean($item['note'] ?? null, false);
                    unset($item['note']);
                    $item['items'] = array_map($cleanItem, $item['items']);
                    $section['items'][$j] = $groupNote === null ? $item : ['group' => $item['group'], 'note' => $groupNote, 'items' => $item['items']];
                } else {
                    $section['items'][$j] = $cleanItem($item);
                }
            }
            $document['sections'][$i] = $note === null ? $section : ['name' => $section['name'], 'note' => $note, 'items' => $section['items']];
        }

        return $document;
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
     * @param  array<string, array<string, ?string>>  $notes
     */
    private static function cell(string $name, MatrixColumn $column, array $values, array $notes): MatrixCell
    {
        $own = $values[$column->id][$name] ?? null;

        if ($own !== null) {
            return self::describe($own, null, $notes[$column->id][$name] ?? null);
        }

        $chain = match (true) {
            $column->env === null => [],
            $column->variant === null => ['default'],
            default => [$column->env, 'default'],
        };

        foreach ($chain as $id) {
            if (isset($values[$id][$name])) {
                return self::describe($values[$id][$name], $id, $notes[$id][$name] ?? null);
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
        foreach ([...$document->entries(), ...$document->placeholders()] as $entry) {
            if ($entry->section !== null) {
                $keys[$entry->section][] = $entry->name;
            }
        }

        return array_map(static fn (string $name): array => ['name' => $name, 'entries' => count($keys[$name] ?? []), 'keys' => $keys[$name] ?? []], $document->sections());
    }
}
