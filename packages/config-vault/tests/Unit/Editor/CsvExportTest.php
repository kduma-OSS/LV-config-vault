<?php

declare(strict_types=1);

use KDuma\ConfigVault\Editor\CsvExport;
use KDuma\ConfigVault\Matrix\CellState;
use KDuma\ConfigVault\Matrix\Matrix;
use KDuma\ConfigVault\Matrix\MatrixCell;
use KDuma\ConfigVault\Matrix\MatrixColumn;
use KDuma\ConfigVault\Matrix\MatrixRow;

function csvMatrix(array $rows): Matrix
{
    $columns = [
        new MatrixColumn('default', null, null, 'default.env', true, 'e', true, null),
        new MatrixColumn('production', 'production', null, 'production.env', true, 'e', true, null),
    ];
    $matrixRows = [];
    $cells = [];

    foreach ($rows as $name => [$section, $default, $production]) {
        $matrixRows[] = new MatrixRow($name, $section, []);
        $cells[$name] = ['default' => $default, 'production' => $production];
    }

    return new Matrix($columns, $matrixRows, $cells);
}

it('renders header, states and RFC 4180 quoting with CRLF', function (): void {
    $csv = CsvExport::render(csvMatrix([
        'APP' => ['Core', new MatrixCell(CellState::Plain, 'base'), new MatrixCell(CellState::Plain, 'say "hi", ok')],
        'KEY' => [null, new MatrixCell(CellState::Missing), new MatrixCell(CellState::Encrypted, null, false, 'a1b2c3d4', '0f0f0f0f')],
        'DEBUG' => ['Core', new MatrixCell(CellState::Plain, 'false'), new MatrixCell(CellState::Inherited, 'false', false, null, null, 'default')],
        'MULTI' => ['Core', new MatrixCell(CellState::Plain, "a\nb"), new MatrixCell(CellState::Missing)],
    ]));

    expect($csv)->toBe(
        "section,name,default,production\r\n"
        ."Core,APP,base,\"say \"\"hi\"\", ok\"\r\n"
        .",KEY,,encrypted kid=a1b2c3d4 fp=0f0f0f0f\r\n"
        ."Core,DEBUG,false,inherited from default\r\n"
        ."Core,MULTI,\"a\nb\",\r\n"
    )->and(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeFalse();
});

it('protects fields that a spreadsheet would read as formulas', function (string $value, string $expected): void {
    $csv = CsvExport::render(csvMatrix(['X' => [null, new MatrixCell(CellState::Plain, $value), new MatrixCell(CellState::Missing)]]));

    expect($csv)->toBe("section,name,default,production\r\n,X,".$expected.",\r\n");
})->with([
    'equals' => ['=1+1', "'=1+1"],
    'plus' => ['+x', "'+x"],
    'minus' => ['-x', "'-x"],
    'at' => ['@x', "'@x"],
    'tab' => ["\tx", "'\tx"],
    'cr' => ["\rx", "\"'\rx\""],
    'inside' => ['a=b', 'a=b'],
    'empty' => ['', ''],
]);
