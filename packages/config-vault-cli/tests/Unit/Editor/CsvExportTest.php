<?php

declare(strict_types=1);

use App\Editor\CsvExport;
use App\Matrix\CellState;
use App\Matrix\Matrix;
use App\Matrix\MatrixCell;
use App\Matrix\MatrixColumn;
use App\Matrix\MatrixRow;

function csvMatrix(array $rows, array $descriptions = []): Matrix
{
    $columns = [
        new MatrixColumn('default', null, null, 'default.env', true, 'e', true, null),
        new MatrixColumn('production', 'production', null, 'production.env', true, 'e', true, null),
    ];
    $matrixRows = [];
    $cells = [];

    foreach ($rows as $name => [$section, $default, $production]) {
        $matrixRows[] = new MatrixRow($name, $section, null, $descriptions[$name] ?? null);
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
        "section,name,default,default note,production,production note,subsection,heading,description,default disabled,production disabled\r\n"
        ."Core,APP,base,,\"say \"\"hi\"\", ok\",,,,,,\r\n"
        .",KEY,,,encrypted kid=a1b2c3d4 fp=0f0f0f0f,,,,,,\r\n"
        ."Core,DEBUG,false,,inherited from default,,,,,,\r\n"
        ."Core,MULTI,\"a\nb\",,,,,,,,\r\n"
    )->and(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeFalse();
});

it('protects fields that a spreadsheet would read as formulas', function (string $value, string $expected): void {
    $csv = CsvExport::render(csvMatrix(['X' => [null, new MatrixCell(CellState::Plain, $value), new MatrixCell(CellState::Missing)]]));

    expect($csv)->toBe("section,name,default,default note,production,production note,subsection,heading,description,default disabled,production disabled\r\n,X,".$expected.",,,,,,,,\r\n");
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

it('adds a layer note column per layer, empty for inherited and missing cells, quoted and protected like any field', function (): void {
    $csv = CsvExport::render(csvMatrix([
        'APP' => [null, new MatrixCell(CellState::Plain, 'base', comment: 'line one, two'), new MatrixCell(CellState::Inherited, 'base', false, null, null, 'default', comment: 'from default')],
        'KEY' => [null, new MatrixCell(CellState::Missing, comment: 'ignored'), new MatrixCell(CellState::Encrypted, null, false, 'a1b2c3d4', '0f0f0f0f', comment: '=cmd')],
    ]));

    expect($csv)->toBe(
        "section,name,default,default note,production,production note,subsection,heading,description,default disabled,production disabled\r\n"
        .",APP,base,\"line one, two\",inherited from default,,,,,,\r\n"
        .",KEY,,,encrypted kid=a1b2c3d4 fp=0f0f0f0f,'=cmd,,,,,\r\n"
    );
});

it('writes the shared description, which may span lines, once per row', function (): void {
    $csv = CsvExport::render(csvMatrix(['APP' => [null, new MatrixCell(CellState::Plain, 'a', comment: 'mine'), new MatrixCell(CellState::Missing)]], ['APP' => "First line\nSecond, line"]));

    expect($csv)->toBe(
        "section,name,default,default note,production,production note,subsection,heading,description,default disabled,production disabled\r\n"
        .",APP,a,mine,,,,,\"First line\nSecond, line\",,\r\n"
    );
});

it('writes the heading of the group the key is under after the subsection', function (): void {
    $columns = [new MatrixColumn('default', null, null, 'default.env', true, 'e', true, null)];
    $matrix = new Matrix($columns, [new MatrixRow('A', 'Mail', 'Smtp', null, false, 'Login, bank'), new MatrixRow('B', 'Mail', 'Smtp')], [
        'A' => ['default' => new MatrixCell(CellState::Plain, '1')],
        'B' => ['default' => new MatrixCell(CellState::Plain, '2')],
    ]);

    expect(CsvExport::render($matrix))->toBe(
        "section,name,default,default note,subsection,heading,description,default disabled\r\n"
        ."Mail,A,1,,Smtp,\"Login, bank\",,\r\n"
        ."Mail,B,2,,Smtp,,,\r\n"
    );
});
