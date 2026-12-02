<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Layout;

use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\VaultException;

final readonly class Layout
{
    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $problems
     */
    private function __construct(
        public array $document,
        public string $source,
        public ?string $etag = null,
        public ?string $reason = null,
        public array $problems = [],
    ) {}

    public static function read(string $path): self
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            return new self([], 'invalid', reason: 'Layout is a symbolic link.');
        }

        if (! file_exists($path)) {
            return new self([], 'derived');
        }

        $raw = is_file($path) ? @file_get_contents($path) : false;
        if ($raw === false) {
            return self::invalid('Cannot read layout.json.', null);
        }

        $etag = hash('sha256', $raw);
        try {
            $data = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);

            return self::parse($data, $etag);
        } catch (\JsonException) {
            return self::invalid('Invalid layout JSON.', $etag);
        } catch (VaultException $e) {
            return self::invalid($e->getMessage(), $etag);
        }
    }

    private static function invalid(string $message, ?string $etag): self
    {
        return new self([], 'invalid', $etag, $message, ['Vault: layout.json: '.$message]);
    }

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

    public static function parse(mixed $data, ?string $etag = null): self
    {
        if ($data instanceof \stdClass) {
            $data = self::object($data);
        }
        if (! is_array($data) || ! is_int($data['version'] ?? null) || $data['version'] < 1) {
            throw new VaultException('Layout requires a positive integer version.');
        }

        if ($data['version'] !== 1) {
            return new self($data, 'file', $etag, 'Unsupported layout version.');
        }

        $unknown = array_diff(array_keys($data), ['version', 'sections']) !== [];
        $keys = [];
        $sections = self::groups($data['sections'] ?? null, 'name', $keys, $unknown);

        return new self(['version' => 1, 'sections' => $sections], 'file', $etag, $unknown ? 'Layout contains unknown fields.' : null);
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
        $result = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new VaultException('Layout entries must be objects.');
            }

            $discriminators = array_intersect(['name', 'group', 'key'], array_keys($item));
            if (count($discriminators) > 1) {
                throw new VaultException('Layout entries must have only one of name, group or key.');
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
                } else {
                    foreach ($item['items'] as $entry) {
                        $positions[$entry['key']] = ['section' => $section['name'], 'subsection' => $item['group'], 'description' => $entry['description'] ?? null];
                    }
                }
            }
        }

        return $positions;
    }

    public function serialize(): string
    {
        if ($this->reason !== null || ($this->document['version'] ?? null) !== 1) {
            throw new VaultException('Vault: layout is read-only.');
        }

        $encode = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sections = [];

        foreach ($this->document['sections'] as $section) {
            $items = [];
            foreach ($section['items'] as $item) {
                if (isset($item['key'])) {
                    $items[] = '        '.$encode($item);
                } else {
                    $children = array_map(static fn (array $entry): string => '          '.$encode($entry), $item['items']);
                    $items[] = '        {"group": '.$encode($item['group']).(isset($item['note']) ? ', "note": '.$encode($item['note']) : '').', "items": ['.($children === [] ? ']}' : "\n".implode(",\n", $children)."\n        ]}");
                }
            }
            $sections[] = '    {"name": '.$encode($section['name']).(isset($section['note']) ? ', "note": '.$encode($section['note']) : '').', "items": ['.($items === [] ? ']}' : "\n".implode(",\n", $items)."\n    ]}");
        }

        return "{\n  \"version\": 1,\n  \"sections\": [".($sections === [] ? "]\n}\n" : "\n".implode(",\n", $sections)."\n  ]\n}\n");
    }
}
