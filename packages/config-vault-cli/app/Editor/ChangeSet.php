<?php

declare(strict_types=1);

namespace App\Editor;

use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layout\Layout;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * The validated, typed form of the JSON "changes" of a request. Nothing is encrypted or written here.
 * To add an operation add it to OPERATIONS, a case in parseOne() and a matching edit in SavePlan.
 * Operations: set, remove, comment (the layer note: one line of public text or null to remove, any column), add-section, remove-section,
 * disable/enable/remove-disabled/convert-commented, and layout (the structure document, validated by Layout::parse and written into every layer).
 *
 * @implements \IteratorAggregate<int, Change>
 */
final readonly class ChangeSet implements \Countable, \IteratorAggregate
{
    private const array OPERATIONS = [
        Change::DISABLE => ['op', 'column', 'name'],
        Change::ENABLE => ['op', 'column', 'name'],
        Change::REMOVE_DISABLED => ['op', 'column', 'name'],
        Change::CONVERT_COMMENTED => ['op', 'column', 'name'],
        Change::SET => ['op', 'column', 'name', 'value', 'mode', 'section', 'after'],
        Change::REMOVE => ['op', 'column', 'name'],
        Change::COMMENT => ['op', 'column', 'name', 'comment'],
        Change::ADD_SECTION => ['op', 'column', 'name', 'before'],
        Change::REMOVE_SECTION => ['op', 'column', 'name'],
    ];

    private const array MODES = [Change::LITERAL, Change::EXPRESSION, Change::SECRET];

    /** @param  list<Change>  $changes */
    private function __construct(private array $changes, private ?Layout $layout) {}

    /**
     * @throws VaultException with a message that never contains a value
     */
    public static function parse(#[\SensitiveParameter] mixed $raw, Vault $vault): self
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new VaultException('Vault: "changes" must be a list of change objects.');
        }

        if ($raw === []) {
            throw new VaultException('Vault: there are no changes.');
        }

        $columns = self::columns($vault);
        $changes = [];

        $layout = null;

        foreach ($raw as $index => $item) {
            if (is_array($item) && ($item['op'] ?? null) === 'layout') {
                if ($layout !== null || array_diff(array_keys($item), ['op', 'document']) !== []) {
                    throw new VaultException('Vault: expected one layout operation with a document.');
                }

                $layout = Layout::parse($item['document'] ?? null);
                if ($layout->reason !== null) {
                    throw new VaultException('Vault: '.$layout->reason);
                }

                continue;
            }

            $changes[] = self::parseOne($item, $index + 1, $columns, $vault);
        }

        return new self($changes, $layout);
    }

    /** @return list<Change> */
    public function all(): array
    {
        return $this->changes;
    }

    public function layout(): ?Layout
    {
        return $this->layout;
    }

    public function count(): int
    {
        return count($this->changes) + (int) ($this->layout !== null);
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->changes);
    }

    /**
     * @param  array<string, array{0: ?string, 1: ?string}>  $columns  column id => [env, variant]
     */
    private static function parseOne(#[\SensitiveParameter] mixed $item, int $number, array $columns, Vault $vault): Change
    {
        $where = sprintf('change %d', $number);

        if (! is_array($item) || array_is_list($item) && $item !== []) {
            throw new VaultException(sprintf('Vault: %s must be an object.', $where));
        }

        $op = $item['op'] ?? null;

        if (! is_string($op) || ! isset(self::OPERATIONS[$op])) {
            throw new VaultException(sprintf('Vault: %s has an unknown "op".', $where));
        }

        foreach (array_keys($item) as $field) {
            if (! in_array($field, self::OPERATIONS[$op], true)) {
                throw new VaultException(sprintf('Vault: %s has an unknown field "%s" for op "%s".', $where, self::label((string) $field), $op));
            }
        }

        $column = $item['column'] ?? null;

        if (! is_string($column) || ! isset($columns[$column])) {
            throw new VaultException(sprintf('Vault: %s refers to an unknown column.', $where));
        }
        [$env, $variant] = $columns[$column];

        $name = $item['name'] ?? null;
        $before = null;
        $isSectionOp = $op === Change::ADD_SECTION || $op === Change::REMOVE_SECTION;

        if ($isSectionOp) {
            $name = self::sectionName($name, 'name', $where);
            $before = $op === Change::ADD_SECTION ? self::sectionName($item['before'] ?? null, 'before', $where, true) : null;
        } elseif (! is_string($name) || ! Vault::isValidVariableName($name)) {
            throw new VaultException(sprintf('Vault: %s has an invalid variable name (use A-Z, 0-9 and _).', $where));
        }

        $path = $env === null ? $vault->defaultPath() : $vault->layerPath($env, $variant);

        if (is_link($path)) {
            throw new VaultException(sprintf('Vault: %s is a symbolic link; edit it by hand.', basename($path)));
        }

        if ($isSectionOp) {
            return new Change($op, $column, basename($path), $path, $env, (string) $name, before: $before);
        }

        if (in_array($op, [Change::DISABLE, Change::ENABLE, Change::REMOVE_DISABLED, Change::CONVERT_COMMENTED], true)) {
            return new Change($op, $column, basename($path), $path, $env, (string) $name);
        }

        if ($op !== Change::COMMENT) { // a comment never touches the value
            self::assertEditable($vault, $path, (string) $name, $where);
        }

        if ($op === Change::REMOVE) {
            return new Change($op, $column, basename($path), $path, $env, (string) $name);
        }

        if ($op === Change::COMMENT) {
            if (! array_key_exists('comment', $item) || $item['comment'] !== null && ! is_string($item['comment'])) {
                throw new VaultException(sprintf('Vault: %s needs a string or null "comment" (the layer note).', $where));
            }

            try {
                $comment = CommentText::prepare($item['comment']);

                if ($comment !== null && str_contains($comment, "\n")) {
                    throw new VaultException('Vault: a layer note must be a single line.');
                }
            } catch (VaultException $e) {
                throw new VaultException(sprintf('Vault: %s has an invalid layer note: %s', $where, preg_replace('/^Vault: /', '', $e->getMessage())));
            }

            return new Change($op, $column, basename($path), $path, $env, (string) $name, comment: $comment);
        }

        $name = (string) $name;
        $value = $item['value'] ?? null;
        $mode = $item['mode'] ?? Change::LITERAL;

        if (! is_string($value)) {
            throw new VaultException(sprintf('Vault: %s needs a string "value".', $where));
        }

        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            throw new VaultException(sprintf('Vault: %s has an unknown "mode" (literal, expression or secret).', $where));
        }

        if ($mode === Change::SECRET) {
            if ($env === null) {
                throw new VaultException(sprintf('Vault: %s sets a secret in default.env; secrets belong to an environment (default.env is shared by all of them).', $where));
            }

            if ($vault->isPublicName($name)) {
                throw new VaultException($vault->publicNameMessage($name));
            }
        } elseif (Vault::isEncrypted($value)) {
            throw new VaultException(sprintf('Vault: %s sets a plain value starting with "vault:" (that prefix marks encrypted values).', $where));
        }

        $section = self::sectionName($item['section'] ?? null, 'section', $where, true);
        $after = self::optionalString($item, 'after', $where);

        if ($after !== null && ! Vault::isValidVariableName($after)) {
            throw new VaultException(sprintf('Vault: %s has an invalid "after" name.', $where));
        }

        return new Change($op, $column, basename($path), $path, $env, $name, $value, $mode, $section, $after);
    }

    /** A valid section name (trimmed), or null when it is optional and absent. */
    private static function sectionName(mixed $value, string $field, string $where, bool $optional = false): ?string
    {
        if ($value === null && $optional) {
            return null;
        }

        if (! is_string($value)) {
            throw new VaultException(sprintf('Vault: %s has a missing or non-string "%s".', $where, $field));
        }

        if (trim($value) === '' || strlen($value) > 200 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || str_contains($value, '==')) {
            throw new VaultException(sprintf('Vault: %s has an invalid section name.', $where));
        }

        return trim($value);
    }

    /** A value that is not valid UTF-8 cannot be shown, so it is never overwritten or removed through the editor. */
    private static function assertEditable(Vault $vault, string $path, string $name, string $where): void
    {
        if (! is_file($path)) {
            return;
        }

        try {
            $current = $vault->readLayer($path)[$name] ?? null;
        } catch (VaultException) {
            return; // the file does not parse: the save reports that
        }

        if ($current !== null && ! $current->encrypted && ! mb_check_encoding($current->rawValue, 'UTF-8')) {
            throw new VaultException(sprintf('Vault: %s changes %s in %s, whose value is not valid UTF-8; edit the file by hand.', $where, $name, basename($path)));
        }
    }

    /** @param  array<mixed>  $item */
    private static function optionalString(array $item, string $field, string $where): ?string
    {
        $value = $item[$field] ?? null;

        if ($value !== null && ! is_string($value)) {
            throw new VaultException(sprintf('Vault: %s has a non-string "%s".', $where, $field));
        }

        return $value;
    }

    /** Field names come from the client: keep the message short and printable. */
    private static function label(string $field): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_.-]/', '?', $field) ?? '', 0, 40);
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string}> column id => [env, variant] of the columns that exist in the matrix
     */
    public static function columns(Vault $vault): array
    {
        $columns = ['default' => [null, null]];

        foreach ($vault->environments() as $env) {
            $columns[$env] = [$env, null];

            foreach ($vault->variants($env) as $variant) {
                $columns[$env.'.'.$variant] = [$env, $variant];
            }
        }

        return $columns;
    }
}
