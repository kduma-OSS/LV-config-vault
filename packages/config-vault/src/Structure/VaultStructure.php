<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Structure;

use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LayerGroup;
use KDuma\ConfigVault\Vault;

/**
 * The structure of a vault (sections, subsections, notes, key order and descriptions) merged from every layer file, with
 * the differences between the layers (drift). The layer files are the only store; nothing here is persisted.
 *
 * Layers in order: default.env, then each environment file sorted by name, each variant after its environment. The
 * canonical order of sections, subsections and keys is the first layer's order; an item first seen in a later layer goes
 * right after the nearest preceding item of that layer that is canonical already (at the start if there is none).
 */
final readonly class VaultStructure
{
    /** The name of the document section that holds keys before the first header of their files. */
    public const string UNASSIGNED = LayerDocument::UNASSIGNED;

    /**
     * @param  list<string>  $files
     * @param  array<string, string>  $etags
     * @param  list<string>  $sections
     * @param  array<string, list<string>>  $subsections  section => subsections
     * @param  array<string, list<string>>  $keys  group id => keys
     * @param  array<string, string>  $descriptions  key => description
     * @param  array<string, string>  $notes  group id => note
     * @param  list<string>  $drift
     * @param  array<string, string>  $inlineCandidates
     */
    private function __construct(
        private array $files,
        private array $etags,
        private array $sections,
        private array $subsections,
        private array $keys,
        private array $descriptions,
        private array $notes,
        private array $drift,
        private ?string $reason,
        private array $inlineCandidates = [],
    ) {}

    /**
     * The existing layer files in layer order: default.env, then each environment file sorted by name, each variant after
     * its environment.
     *
     * @return list<string>
     */
    public static function layerPaths(Vault $vault): array
    {
        $paths = [];

        if (is_file($vault->defaultPath())) {
            $paths[] = $vault->defaultPath();
        }

        foreach ($vault->environments() as $env) {
            foreach ([null, ...$vault->variants($env)] as $variant) {
                $path = $vault->layerPath($env, $variant);

                if (is_file($path)) {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }

    /** Reads every layer file of the vault. */
    public static function read(Vault $vault): self
    {
        $documents = [];
        $linked = [];

        foreach (self::layerPaths($vault) as $path) {
            $documents[basename($path)] = LayerDocument::read($path);
            $linked[basename($path)] = is_link($path);
        }

        return self::fromDocuments($documents, $linked);
    }

    /**
     * @param  array<string, LayerDocument>  $documents  file name => document, in layer order
     * @param  array<string, bool>  $linked  file names that are symbolic links (read only)
     */
    public static function fromDocuments(array $documents, array $linked = []): self
    {
        $views = [];

        foreach ($documents as $file => $document) {
            $views[$file] = self::view($document);
        }

        $sections = [];
        $subsections = [];
        $keys = [];
        $keyGroup = [];
        $keyFile = [];
        $meta = ['' => [null, null]];

        foreach ($views as $file => $view) {
            self::merge($sections, $view['sections']);

            foreach ($view['subsections'] as $section => $list) {
                $subsections[$section] ??= [];
                self::merge($subsections[$section], $list);
            }

            foreach ($view['meta'] as $id => $pair) {
                $meta[$id] = $pair;
            }

            foreach ($view['keys'] as $key => $item) {
                if (! isset($keyGroup[$key])) {
                    $keyGroup[$key] = $item['group'];
                    $keyFile[$key] = $file;
                }
            }
        }

        foreach ($views as $view) {
            $bySeq = [];

            foreach ($view['keys'] as $key => $item) {
                $bySeq[$keyGroup[$key]][] = $key;
            }

            foreach ($bySeq as $id => $seq) {
                $keys[$id] ??= [];
                self::merge($keys[$id], $seq);
            }
        }

        $descriptions = [];
        $notes = [];
        $inline = [];

        foreach ($views as $view) {
            foreach ($view['keys'] as $key => $item) {
                if ($item['description'] !== null) {
                    $descriptions[$key] ??= $item['description'];
                }

                if ($item['note'] !== null) {
                    $inline[$key][] = $item['note'];
                }
            }

            foreach ($view['notes'] as $id => $note) {
                $notes[$id] ??= $note;
            }
        }

        // inline comments are always layer notes; these could become the description if the user decides so (explicit import)
        $candidates = [];

        foreach ($inline as $key => $texts) {
            if (! isset($descriptions[$key]) && count(array_unique($texts)) === 1) {
                $candidates[$key] = $texts[0];
            }
        }

        $labels = ['' => self::UNASSIGNED];

        foreach ($meta as $id => [$section, $subsection]) {
            $labels[$id] = $section === null ? self::UNASSIGNED : ($subsection === null ? $section : $section.' / '.$subsection);
        }

        $reason = null;
        $drift = [];

        foreach ($views as $file => $view) {
            $problem = $documents[$file]->structureReason() ?? (($linked[$file] ?? false) ? 'the file is a symbolic link' : null);

            if ($problem !== null) {
                $reason ??= $file.': '.$problem;
                $drift[] = sprintf('%s: structure is read-only (%s)', $file, $problem);
            }
        }

        array_push($drift, ...self::differences($views, $sections, $subsections, $keys, $keyGroup, $keyFile, $descriptions, $notes, $labels));

        $etags = array_map(static fn (LayerDocument $document): string => $document->etag(), $documents);

        return new self(array_keys($documents), $etags, $sections, $subsections, $keys, $descriptions, $notes, $drift, $reason, $candidates);
    }

    /** @return list<string> layer file names in layer order */
    public function files(): array
    {
        return $this->files;
    }

    /** @return array<string, string> layer file name => etag of its content */
    public function etags(): array
    {
        return $this->etags;
    }

    /** Whether every layer can be rewritten (false when any layer is read-only for structure, see reason()). */
    public function writable(): bool
    {
        return $this->reason === null;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    /**
     * Stable warnings about layers that disagree with the merged structure (no values or texts in them). Empty when every
     * layer carries the same structure.
     *
     * @return list<string>
     */
    public function drift(): array
    {
        return $this->drift;
    }

    /**
     * Keys without a description above them in any layer whose inline comment (layer note) is the same in every layer that has one
     * (a key in a single layer counts). Setting such a text as the description in a structure document imports it: it moves above
     * the key and the identical inline copies are dropped.
     *
     * @return array<string, string> key => text
     */
    public function inlineDescriptionCandidates(): array
    {
        return $this->inlineCandidates;
    }

    /**
     * The keys that belong to no group (before the first header of their files), in canonical order (first appearance).
     *
     * @return list<string>
     */
    public function unassigned(): array
    {
        return $this->keys[''] ?? [];
    }

    /** @return array<string, string> key => description, for the keys that have one */
    public function descriptions(): array
    {
        return $this->descriptions;
    }

    /**
     * The structure as a layout document: the sections with their own keys before their subsections. Keys that belong to no group
     * are not listed (see unassigned()).
     *
     * @return array{version: int, sections: list<array<string, mixed>>}
     */
    public function document(): array
    {
        $items = fn (string $id): array => array_map(
            fn (string $key): array => isset($this->descriptions[$key]) ? ['key' => $key, 'description' => $this->descriptions[$key]] : ['key' => $key],
            $this->keys[$id] ?? [],
        );
        $sections = [];

        foreach ($this->sections as $section) {
            $entry = ['name' => $section];

            if (isset($this->notes[self::sectionId($section)])) {
                $entry['note'] = $this->notes[self::sectionId($section)];
            }
            $children = $items(self::sectionId($section));

            foreach ($this->subsections[$section] ?? [] as $subsection) {
                $id = self::subsectionId($section, $subsection);
                $group = ['group' => $subsection];

                if (isset($this->notes[$id])) {
                    $group['note'] = $this->notes[$id];
                }
                $children[] = $group + ['items' => $items($id)];
            }

            $sections[] = $entry + ['items' => $children];
        }

        return ['version' => 1, 'sections' => $sections];
    }

    public static function sectionId(string $section): string
    {
        return 'S:'.$section;
    }

    public static function subsectionId(string $section, string $subsection): string
    {
        return 'U:'.$section."\0".$subsection;
    }

    /**
     * One layer as plain lists.
     *
     * @return array{sections: list<string>, subsections: array<string, list<string>>, meta: array<string, array{0: ?string, 1: ?string}>, notes: array<string, string>, keys: array<string, array{group: string, description: ?string, note: ?string}>}
     */
    private static function view(LayerDocument $document): array
    {
        $view = ['sections' => [], 'subsections' => [], 'meta' => [], 'notes' => [], 'keys' => []];

        foreach ($document->groups() as $group) {
            $id = self::groupId($group);

            if ($group->headerStart !== null && $group->section !== null) {
                $view['meta'][$id] = [$group->section, $group->subsection];

                if ($group->subsection === null) {
                    $view['sections'][] = $group->section;
                } else {
                    $view['subsections'][$group->section][] = $group->subsection;
                }

                $note = $document->note($group);

                if ($note !== null) {
                    $view['notes'][$id] = $note;
                }
            }

            foreach ($group->blocks as $block) {
                $view['keys'][$block->key] ??= ['group' => $id, 'description' => $document->description($block), 'note' => $document->inlineNote($block)];
            }
        }

        return $view;
    }

    private static function groupId(LayerGroup $group): string
    {
        return match (true) {
            $group->section === null => '',
            $group->subsection === null => self::sectionId($group->section),
            default => self::subsectionId($group->section, $group->subsection),
        };
    }

    /**
     * Inserts what is new in a layer's sequence right after the layer's preceding item (at the start if it has none).
     *
     * @param  list<string>  $canonical
     * @param  list<string>  $sequence
     *
     * @param-out list<string>  $canonical
     */
    private static function merge(array &$canonical, array $sequence): void
    {
        $previous = null;

        foreach ($sequence as $item) {
            if (! in_array($item, $canonical, true)) {
                $at = $previous === null ? 0 : (int) array_search($previous, $canonical, true) + 1;
                array_splice($canonical, $at, 0, [$item]);
            }
            $previous = $item;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $views
     * @param  list<string>  $sections
     * @param  array<string, list<string>>  $subsections
     * @param  array<string, list<string>>  $keys
     * @param  array<string, string>  $keyGroup
     * @param  array<string, string>  $keyFile
     * @param  array<string, string>  $descriptions
     * @param  array<string, string>  $notes
     * @param  array<string, string>  $labels
     * @return list<string>
     */
    private static function differences(array $views, array $sections, array $subsections, array $keys, array $keyGroup, array $keyFile, array $descriptions, array $notes, array $labels): array
    {
        $drift = [];
        $filtered = static fn (array $canonical, array $present): array => array_values(array_filter($canonical, static fn (string $item): bool => in_array($item, $present, true)));

        foreach ($views as $file => $view) {
            if ($filtered($sections, $view['sections']) !== $view['sections'] || array_any(array_keys($view['subsections']), static fn (string $section): bool => $filtered($subsections[$section] ?? [], $view['subsections'][$section]) !== $view['subsections'][$section])) {
                $drift[] = sprintf('%s: group order differs', $file);
            }

            foreach ($sections as $section) {
                foreach ([self::sectionId($section), ...array_map(static fn (string $sub): string => self::subsectionId($section, $sub), $subsections[$section] ?? [])] as $id) {
                    if (isset($view['meta'][$id]) && ($view['notes'][$id] ?? null) !== ($notes[$id] ?? null)) {
                        $drift[] = sprintf('note of "%s" differs in %s', $labels[$id], $file);
                    }
                }
            }

            $own = [];

            foreach ($view['keys'] as $key => $item) {
                if ($item['group'] === $keyGroup[$key]) {
                    $own[$item['group']][] = $key;
                }
            }

            foreach ($own as $id => $sequence) {
                if ($filtered($keys[$id] ?? [], $sequence) !== $sequence) {
                    $drift[] = sprintf('%s: key order differs', $file);

                    break;
                }
            }
        }

        foreach ($keyGroup as $key => $id) {
            foreach ($views as $file => $view) {
                if (! isset($view['keys'][$key])) {
                    continue;
                }
                $item = $view['keys'][$key];

                if ($item['group'] !== $id) {
                    $drift[] = sprintf('%s is in "%s" in %s but in "%s" in %s', $key, $labels[$id], $keyFile[$key], $labels[$item['group']], $file);
                }

                if (isset($descriptions[$key]) && $item['description'] !== $descriptions[$key]) {
                    $drift[] = sprintf('%s has a different description in %s', $key, $file);
                }
            }
        }

        return $drift;
    }
}
