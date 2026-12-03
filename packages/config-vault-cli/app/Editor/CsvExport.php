<?php

declare(strict_types=1);

namespace App\Editor;

use App\Matrix\CellState;
use App\Matrix\Matrix;
use App\Matrix\MatrixCell;

/**
 * The matrix as CSV (RFC 4180, CRLF, UTF-8 without BOM): section, name and per layer a value column and a "<id> note" column (the layer note, inherited cells: empty),
 * then subsection, heading (the heading of its group the key is under), the shared description (may span lines) and a "<id> disabled" column per layer. Encrypted cells show the key id and fingerprint only. Fields that a spreadsheet would read as a formula get a leading apostrophe.
 */
final class CsvExport
{
    public static function render(Matrix $matrix): string
    {
        $ids = array_map(static fn ($column): string => $column->id, $matrix->columns());
        $lines = [self::line(['section', 'name', ...array_merge(...array_map(static fn (string $id): array => [$id, $id.' note'], $ids)), 'subsection', 'heading', 'description', ...array_map(static fn (string $id): string => $id.' disabled', $ids)])];

        foreach ($matrix->rows() as $row) {
            $fields = [$row->section ?? '', $row->name];

            foreach ($ids as $id) {
                $cell = $matrix->cell($row->name, $id);
                $fields[] = self::cell($cell);
                $fields[] = $cell->state === CellState::Plain || $cell->state === CellState::Encrypted ? $cell->comment ?? '' : ''; // an inherited cell shows the note of its own layer
            }

            $fields[] = $row->subsection ?? '';
            $fields[] = $row->heading ?? '';
            $fields[] = $row->description ?? '';
            foreach ($ids as $id) {
                $fields[] = $matrix->cell($row->name, $id)->disabled !== null ? 'disabled' : '';
            }
            $lines[] = self::line($fields);
        }

        return implode('', $lines);
    }

    private static function cell(MatrixCell $cell): string
    {
        return match ($cell->state) {
            CellState::Plain => $cell->binary ? sprintf('not UTF-8 fp=%s', $cell->fingerprint ?? '') : ($cell->value ?? ''),
            CellState::Encrypted => sprintf('encrypted kid=%s fp=%s', $cell->kid ?? '', $cell->fingerprint ?? ''),
            CellState::Inherited => 'inherited from '.($cell->inheritedFrom ?? ''),
            CellState::Missing => '',
        };
    }

    /** @param  list<string>  $fields */
    private static function line(array $fields): string
    {
        return implode(',', array_map(self::field(...), $fields))."\r\n";
    }

    private static function field(string $value): string
    {
        if ($value !== '' && str_contains("=+-@\t\r", $value[0])) {
            $value = "'".$value;
        }

        return preg_match('/[",\r\n]/', $value) === 1 ? '"'.str_replace('"', '""', $value).'"' : $value;
    }
}
