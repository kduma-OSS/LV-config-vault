<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layout;

use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\VaultException;

/**
 * The validator of a structure document (see VaultStructure::document()): sections, groups, notes, keys, descriptions, and the
 * headings ({heading, note?}) and separators ({separator: true}) between the keys of a group (names unique within their group).
 * Nothing is stored.
 */
final readonly class Layout
{
    /**
     * @param  array<string, mixed>  $document
     */
    private function __construct(
        public array $document,
        public ?string $reason = null,
    ) {}

    /** @return array<string,mixed> */
    private static function object(\stdClass $data): array
    {
        $map = get_object_vars($data);
        foreach ($map as $name => $value) {
            if (is_array($value)) {
                $map[$name] = array_map(static fn (mixed $item): mixed => $item instanceof \stdClass ? self::object($item) : null, $value);
            }
        }

        return $map;
    }

    public static function parse(mixed $data): self
    {
        if ($data instanceof \stdClass) {
            $data = self::object($data);
        }
        if (! is_array($data) || ! is_int($data['version'] ?? null) || $data['version'] < 1) {
            throw new VaultException('Layout requires a positive integer version.');
        }

        if ($data['version'] !== 1) {
            return new self($data, 'Unsupported layout version.');
        }

        $unknown = array_diff(array_keys($data), ['version', 'sections']) !== [];
        $keys = [];
        $sections = self::groups($data['sections'] ?? null, 'name', $keys, $unknown);

        return new self(['version' => 1, 'sections' => $sections], $unknown ? 'Layout contains unknown fields.' : null);
    }

    /**
     * @param  array<string, true>  $keys
     * @return list<array<string,mixed>>
     */
    private static function groups(mixed $items, string $field, array &$keys, bool &$unknown): array
    {
        if (! is_array($items) || ! array_is_list($items)) {
            throw new VaultException('Layout sections and items must be lists.');
        }

        $names = [];
        $headings = [];
        $result = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new VaultException('Layout entries must be objects.');
            }

            $discriminators = array_intersect(['name', 'group', 'key', 'heading', 'separator'], array_keys($item));
            if (count($discriminators) > 1) {
                throw new VaultException('Layout entries must have only one of name, group, key, heading or separator.');
            }

            if ($field !== 'name' && array_key_exists('heading', $item)) {
                $heading = $item['heading'];
                if (! is_string($heading) || ! LayerDocument::isValidTitle($heading) || isset($headings[trim($heading)])) {
                    throw new VaultException('Layout contains an invalid or duplicate heading.');
                }
                $heading = trim($heading);
                $headings[$heading] = true;
                $unknown = $unknown || array_diff(array_keys($item), ['heading', 'note']) !== [];
                $entry = ['heading' => $heading];

                if (array_key_exists('note', $item)) {
                    $note = self::validateNote($item['note']);

                    if ($note !== null) {
                        $entry['note'] = $note;
                    }
                }
                $result[] = $entry;

                continue;
            }

            if ($field !== 'name' && array_key_exists('separator', $item)) {
                if ($item['separator'] !== true) {
                    throw new VaultException('Layout contains an invalid separator.');
                }
                $unknown = $unknown || array_diff(array_keys($item), ['separator']) !== [];
                $result[] = ['separator' => true];

                continue;
            }

            if ($field !== 'name' && array_key_exists('key', $item)) {
                $key = $item['key'];
                if (! is_string($key) || preg_match('/\A[A-Za-z0-9_.]+\z/', $key) !== 1 || isset($keys[$key])) {
                    throw new VaultException('Layout contains an invalid or duplicate key.');
                }
                $keys[$key] = true;
                $unknown = $unknown || array_diff(array_keys($item), ['key', 'description']) !== [];
                $entry = ['key' => $key];
                if (array_key_exists('description', $item)) {
                    $description = $item['description'];
                    self::validateDescription($description);
                    $entry['description'] = $description;
                }
                $result[] = $entry;

                continue;
            }

            $name = $item[$field] ?? null;
            if ($field === '' || ! is_string($name) || trim($name) === '' || strlen($name) > 200 || ! mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $name) !== 0 || str_contains($name, '==') || isset($names[trim($name)])) {
                throw new VaultException('Layout contains an invalid or duplicate group name.');
            }
            $name = trim($name);

            if ($field === 'name' && $name === LayerDocument::UNASSIGNED) {
                throw new VaultException('Layout: the section name "Unassigned" is reserved (keys that belong to no group are not listed).');
            }
            $names[$name] = true;
            $unknown = $unknown || array_diff(array_keys($item), [$field, 'items', 'note']) !== [];
            $group = [$field => $name];

            if (array_key_exists('note', $item)) {
                $note = self::validateNote($item['note']);

                if ($note !== null) {
                    $group['note'] = $note;
                }
            }
            $result[] = $group + ['items' => self::groups($item['items'] ?? null, $field === 'name' ? 'group' : '', $keys, $unknown)];
        }

        return $result;
    }

    /** A description of a key: several lines allowed, the limits of {@see CommentText}. */
    public static function validateDescription(mixed $description): void
    {
        if (! is_string($description) || ! mb_check_encoding($description, 'UTF-8')) {
            throw new VaultException('Layout contains an invalid description.');
        }

        CommentText::validate($description, true);
    }

    /**
     * A note of a section or group (Markdown text, several lines allowed, the limits of {@see CommentText}).
     *
     * @return ?string the normalised note, null when it is empty
     */
    public static function validateNote(mixed $note): ?string
    {
        if (! is_string($note) || ! mb_check_encoding($note, 'UTF-8')) {
            throw new VaultException('Layout contains an invalid note.');
        }

        return CommentText::note($note);
    }

    /** @return array<string,array{section:string,subsection:?string,description:?string}> */
    public function positions(): array
    {
        $positions = [];
        if (($this->document['version'] ?? null) !== 1) {
            return $positions;
        }
        foreach ($this->document['sections'] ?? [] as $section) {
            foreach ($section['items'] as $item) {
                if (isset($item['key'])) {
                    $positions[$item['key']] = ['section' => $section['name'], 'subsection' => null, 'description' => $item['description'] ?? null];
                } elseif (isset($item['group'])) {
                    foreach ($item['items'] as $entry) {
                        if (isset($entry['key'])) {
                            $positions[$entry['key']] = ['section' => $section['name'], 'subsection' => $item['group'], 'description' => $entry['description'] ?? null];
                        }
                    }
                }
            }
        }

        return $positions;
    }
}
