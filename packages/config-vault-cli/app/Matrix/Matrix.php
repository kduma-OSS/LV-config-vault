<?php

declare(strict_types=1);

namespace App\Matrix;

use KDuma\ConfigVault\VaultException;

/** Names (rows) x layers (columns). Holds no private key and no plaintext of encrypted values. */
final readonly class Matrix
{
    /**
     * @param  list<MatrixColumn>  $columns
     * @param  list<MatrixRow>  $rows
     * @param  array<string, mixed>  $layout
     * @param  array<string, array<string, MatrixCell>>  $cells  row name => column id => cell
     */
    public function __construct(
        private array $columns,
        private array $rows,
        private array $cells,
        private array $layout = [],
    ) {}

    /** @return array<string, mixed> */
    public function layout(): array
    {
        return $this->layout;
    }

    /** @return list<MatrixColumn> default first, then every environment followed by its variants */
    public function columns(): array
    {
        return $this->columns;
    }

    /** @return list<MatrixRow> */
    public function rows(): array
    {
        return $this->rows;
    }

    /** @return list<?string> distinct sections of the rows in row order (null = no section) */
    public function sections(): array
    {
        $sections = [];

        foreach ($this->rows as $row) {
            if (! in_array($row->section, $sections, true)) {
                $sections[] = $row->section;
            }
        }

        return $sections;
    }

    public function cell(string $row, string $column): MatrixCell
    {
        return $this->cells[$row][$column]
            ?? throw new VaultException(sprintf('Vault: no cell for row "%s" in column "%s".', $row, $column));
    }

    /** @return array<string, mixed> JSON-ready */
    public function toArray(): array
    {
        return [
            'layout' => $this->layout,
            'columns' => array_map(static fn (MatrixColumn $column): array => $column->toArray(), $this->columns),
            'sections' => $this->sections(),
            'rows' => array_map(fn (MatrixRow $row): array => [
                'name' => $row->name,
                'section' => $row->section,
                'subsection' => $row->subsection,
                'description' => $row->description,
                'descriptionHint' => $row->descriptionHint,
                'descriptionHintColumn' => $row->descriptionHintColumn,
                'disabledOnly' => $row->disabledOnly,
                'comments' => $row->comments,
                'cells' => array_map(static fn (MatrixCell $cell): array => $cell->toArray(), $this->cells[$row->name]),
            ], $this->rows),
        ];
    }
}
