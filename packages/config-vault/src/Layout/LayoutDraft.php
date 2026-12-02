<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layout;

use KDuma\ConfigVault\VaultException;

/**
 * A layout draft preserves local group identities across renames and reorderings. Headings and separators stay where they are
 * when keys move: a key lands relative to the other keys (before a key, or after the last key of the group).
 */
final class LayoutDraft
{
    /** @var array<string, mixed> */
    private array $sections = [];

    /** @param array<string, mixed> $document */
    public function __construct(array $document)
    {
        foreach ($document['sections'] ?? [] as $section) {
            $id = 'section:'.$section['name'];
            $items = [];
            foreach ($section['items'] as $number => $item) {
                $items[match (true) {
                    isset($item['key']) => 'key:'.$item['key'],
                    isset($item['heading']) => 'heading:'.$item['heading'],
                    isset($item['separator']) => 'separator:'.$number,
                    default => 'group:'.strlen($id).':'.$id.$item['group'],
                }] = $item;
            }
            $this->sections[$id] = ['name' => $section['name'], 'items' => $items] + (isset($section['note']) ? ['note' => $section['note']] : []);
        }
    }

    /** @return array<string, string> group id to display label */
    public function groups(bool $sectionsOnly = false): array
    {
        $groups = [];
        foreach ($this->sections as $id => $section) {
            $groups[$id] = $section['name'];
            foreach ($section['items'] as $child => $item) {
                if (! $sectionsOnly && isset($item['group'])) {
                    $groups[$child] = $section['name'].' / '.$item['group'];
                }
            }
        }

        return $groups;
    }

    /** @return list<string> Direct variable keys in the destination group (headings and separators are not listed). */
    public function keysIn(string $id): array
    {
        $parent = $this->parent($id);
        $items = $parent === '' ? ($this->sections[$id]['items'] ?? []) : ($this->sections[$parent]['items'][$id]['items'] ?? []);

        return array_values(array_column($items, 'key'));
    }

    public function parent(string $id): string
    {
        foreach ($this->sections as $sectionId => $section) {
            if (isset($section['items'][$id])) {
                return $sectionId;
            }
        }

        return '';
    }

    /** @return array<string, mixed> */
    public function document(): array
    {
        return ['version' => 1, 'sections' => array_values(array_map(
            static fn (array $section): array => ['name' => $section['name']] + (isset($section['note']) ? ['note' => $section['note']] : []) + ['items' => array_values($section['items'])],
            $this->sections,
        ))];
    }

    /** @param array<string, string|null> $edit */
    public function withEdit(array $edit): self
    {
        $draft = clone $this;
        $draft->apply($edit);

        return $draft;
    }

    /** @param array<string, string|null> $edit */
    private function apply(array $edit): void
    {
        $op = $edit['op'];
        $id = (string) ($edit['id'] ?? '');
        $section = (string) ($edit['parent'] ?? '');
        $label = (string) ($edit['text'] ?? '');

        if ($op === 'layout-add') {
            $items = &$this->siblings($section);
            if (isset($items[$id])) {
                throw new VaultException('This group already exists.');
            }
            $items[$id] = [$section === '' ? 'name' : 'group' => trim($label), 'items' => []];
        } elseif (in_array($op, ['layout-move', 'layout-description', 'layout-forget'], true)) {
            $this->editKey((string) $edit['name'], $op, $id, $section, $label, $edit['before'] ?? null);
        } elseif (in_array($op, ['layout-rename', 'layout-remove', 'layout-reorder'], true)) {
            $this->editGroup($op, $id, $section, trim($label));
        } else {
            throw new VaultException('Unknown layout edit.');
        }

        Layout::parse($this->document());
    }

    /** @return array<string,mixed> */
    private function &siblings(string $section): array
    {
        if ($section === '') {
            return $this->sections;
        }

        if (isset($this->sections[$section])) {
            return $this->sections[$section]['items'];
        }

        throw new VaultException('The target section no longer exists.');
    }

    private function editGroup(?string $op, string $id, string $section, string $label): void
    {
        $items = &$this->siblings($section);
        if (! isset($items[$id])) {
            throw new VaultException('The target group no longer exists.');
        }

        if ($op === 'layout-rename') {
            $items[$id][$section === '' ? 'name' : 'group'] = $label;
        } elseif ($op === 'layout-remove') {
            if ($items[$id]['items'] !== []) {
                throw new VaultException('Only empty groups can be removed.');
            }
            unset($items[$id]);
        } elseif ($op === 'layout-reorder') {
            $keys = array_keys($items);
            $index = (int) array_search($id, $keys, true);
            $other = $index + (int) $label;
            if (isset($keys[$other])) {
                [$keys[$index], $keys[$other]] = [$keys[$other], $id];
                $items = array_replace(array_fill_keys($keys, null), $items);
            }
        }
    }

    private function editKey(string $name, ?string $op, string $id, string $parent, string $label, ?string $before): void
    {
        $entry = ['key' => $name];
        $found = false;

        foreach ($this->sections as &$section) {
            foreach ($section['items'] as $itemId => &$item) {
                if (($item['key'] ?? null) === $name) {
                    $entry = $item;
                    if ($op === 'layout-description') {
                        $this->describe($item, $label);
                    } else {
                        unset($section['items'][$itemId]);
                    }
                    $found = true;
                } elseif (isset($item['group'])) {
                    foreach ($item['items'] as $index => &$child) {
                        if (($child['key'] ?? null) === $name) {
                            $entry = $child;
                            if ($op === 'layout-description') {
                                $this->describe($child, $label);
                            } else {
                                array_splice($item['items'], $index, 1);
                            }
                            $found = true;
                            break;
                        }
                    }
                    unset($child);
                }
            }
            unset($item);
        }
        unset($section);

        if ($op === 'layout-forget' || ($op === 'layout-description' && $found)) {
            return;
        }

        if ($op === 'layout-description') {
            $this->describe($entry, $label);
        }

        if ($id === '') {
            if (isset($entry['description'])) {
                throw new VaultException('Assign the variable to a section to keep its description.');
            }

            return;
        }

        $items = &$this->siblings($parent === '' ? $id : $parent);
        if ($parent === '') {
            if ($before !== null) {
                $index = array_search('key:'.$before, array_keys($items), true);
                if ($index === false) {
                    throw new VaultException('The target position no longer exists.');
                }
                $items = array_slice($items, 0, $index, true) + ['key:'.$name => $entry] + array_slice($items, $index, null, true);
            } else {
                $items = $this->atEnd($items, 'key:'.$name, $entry);
            }
        } elseif (isset($items[$id]['group'])) {
            $children = &$items[$id]['items'];
            $index = $before === null ? $this->afterLastKey($children) : array_search($before, array_map(static fn (array $child): ?string => $child['key'] ?? null, $children), true);
            if ($index === false) {
                throw new VaultException('The target position no longer exists.');
            }
            array_splice($children, $index, 0, [$entry]);
        } else {
            throw new VaultException('The target subsection no longer exists.');
        }
    }

    /**
     * The index after the last key of a list of items, the end when it has none.
     *
     * @param  array<int, array<string, mixed>>  $children
     */
    private function afterLastKey(array $children): int
    {
        $after = null;

        foreach (array_values($children) as $index => $child) {
            if (isset($child['key'])) {
                $after = $index + 1;
            }
        }

        return $after ?? count($children);
    }

    /**
     * Adds a key to the items of a section after its last own key, else before its first subsection (own items come first).
     *
     * @param  array<string, mixed>  $items
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function atEnd(array $items, string $id, array $entry): array
    {
        $after = null;
        $first = count($items);

        foreach (array_values($items) as $index => $item) {
            if (isset($item['key'])) {
                $after = $index + 1;
            } elseif (isset($item['group']) && $first === count($items)) {
                $first = $index;
            }
        }
        $at = $after ?? $first;

        return array_slice($items, 0, $at, true) + [$id => $entry] + array_slice($items, $at, null, true);
    }

    /** @param array<string, mixed> $entry */
    private function describe(array &$entry, string $description): void
    {
        if ($description === '') {
            unset($entry['description']);
        } else {
            $entry['description'] = $description;
        }
    }
}
