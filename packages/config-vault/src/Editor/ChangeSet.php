<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/**
 * The validated, typed form of the JSON "changes" of a request. Nothing is encrypted or written here.
 * To add an operation (PR 4: sections) add it to OPERATIONS, a case in parseOne() and a matching edit in SavePlan.
 *
 * @implements \IteratorAggregate<int, Change>
 */
final readonly class ChangeSet implements \Countable, \IteratorAggregate
{
    private const array OPERATIONS = [
        Change::SET => ['op', 'column', 'name', 'value', 'mode', 'section', 'after'],
        Change::REMOVE => ['op', 'column', 'name'],
    ];

    private const array MODES = [Change::LITERAL, Change::EXPRESSION, Change::SECRET];

    /** @param  list<Change>  $changes */
    private function __construct(private array $changes) {}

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

        foreach ($raw as $index => $item) {
            $changes[] = self::parseOne($item, $index + 1, $columns, $vault);
        }

        return new self($changes);
    }

    /** @return list<Change> */
    public function all(): array
    {
        return $this->changes;
    }

    public function count(): int
    {
        return count($this->changes);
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

        if (! is_string($name) || ! Vault::isValidVariableName($name)) {
            throw new VaultException(sprintf('Vault: %s has an invalid variable name (use A-Z, 0-9 and _).', $where));
        }

        $path = $env === null ? $vault->defaultPath() : $vault->layerPath($env, $variant);

        if (is_link($path)) {
            throw new VaultException(sprintf('Vault: %s is a symbolic link; edit it by hand.', basename($path)));
        }

        self::assertEditable($vault, $path, $name, $where);

        if ($op === Change::REMOVE) {
            return new Change($op, $column, basename($path), $path, $env, $name);
        }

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

            if (Vault::isPublicName($name)) {
                throw new VaultException(Vault::publicNameMessage($name));
            }
        } elseif (Vault::isEncrypted($value)) {
            throw new VaultException(sprintf('Vault: %s sets a plain value starting with "vault:" (that prefix marks encrypted values).', $where));
        }

        $section = self::optionalString($item, 'section', $where);
        $after = self::optionalString($item, 'after', $where);

        if ($section !== null && (trim($section) === '' || strlen($section) > 200 || preg_match('/[\x00-\x1F\x7F]/', $section) === 1 || str_contains($section, '=='))) {
            throw new VaultException(sprintf('Vault: %s has an invalid section name.', $where));
        }

        if ($after !== null && ! Vault::isValidVariableName($after)) {
            throw new VaultException(sprintf('Vault: %s has an invalid "after" name.', $where));
        }

        return new Change($op, $column, basename($path), $path, $env, $name, $value, $mode, $section === null ? null : trim($section), $after);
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
    private static function columns(Vault $vault): array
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
