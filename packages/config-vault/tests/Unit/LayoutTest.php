<?php

declare(strict_types=1);

use KDuma\ConfigVault\Layout\Layout;
use KDuma\ConfigVault\Layout\LayoutDraft;
use KDuma\ConfigVault\VaultException;

it('validates an ordered layout document with UTF-8 metadata', function (): void {
    $document = [
        'version' => 1,
        'sections' => [
            ['name' => 'Storage', 'items' => [
                ['key' => 'BUCKET'],
                ['group' => 'FTP', 'items' => [['key' => 'ftp.host', 'description' => 'Połączenie']]],
                ['key' => 'REGION'],
            ]],
        ],
    ];

    expect(Layout::parse($document)->document)->toBe($document)
        ->and(Layout::parse($document)->reason)->toBeNull()
        ->and(array_keys(Layout::parse($document)->positions()))->toBe(['BUCKET', 'ftp.host', 'REGION']);
});

it('accepts future versions read-only and rejects invalid structure', function (): void {
    expect(Layout::parse(['version' => 2])->reason)->not->toBeNull()
        ->and(Layout::parse(['version' => 1, 'sections' => [], 'future' => null])->reason)->not->toBeNull()
        ->and(fn () => Layout::parse(json_decode('{"version":1,"sections":{}}')))->toThrow(VaultException::class)
        ->and(fn () => Layout::parse([
            'version' => 1,
            'sections' => [['name' => 'Storage', 'items' => [
                ['key' => 'A'],
                ['group' => 'FTP', 'items' => [['key' => 'A']]],
            ]]],
        ]))->toThrow(VaultException::class);
});

it('rejects numeric-keyed objects where layout requires lists', function (string $json): void {
    expect(fn () => Layout::parse(json_decode($json, flags: JSON_THROW_ON_ERROR)))
        ->toThrow(VaultException::class, 'must be lists');
})->with([
    'sections' => ['{"version":1,"sections":{"0":{"name":"Storage","items":[]}}}'],
    'section items' => ['{"version":1,"sections":[{"name":"Storage","items":{"0":{"key":"A"}}}]}'],
    'subsection items' => ['{"version":1,"sections":[{"name":"Storage","items":[{"group":"FTP","items":{"0":{"key":"A"}}}]}]}'],
]);

it('rejects entries with more than one discriminator', function (string $json): void {
    expect(fn () => Layout::parse(json_decode($json, flags: JSON_THROW_ON_ERROR)))
        ->toThrow(VaultException::class, 'must have only one');
})->with([
    'section and group' => ['{"version":1,"sections":[{"name":"Storage","group":"FTP","items":[]}]}'],
    'key and group' => ['{"version":1,"sections":[{"name":"Storage","items":[{"key":"A","group":"FTP","items":[]}]}]}'],
    'key and section' => ['{"version":1,"sections":[{"name":"Storage","items":[{"key":"A","name":"FTP"}]}]}'],
]);

it('applies pure edits and retains local group identity through a rename', function (): void {
    $base = new LayoutDraft([
        'version' => 1,
        'sections' => [
            ['name' => 'Storage', 'items' => [['key' => 'A']]],
            ['name' => 'Processing', 'items' => []],
        ],
    ]);
    $section = 'section:Storage';
    $renamed = $base->withEdit(['op' => 'layout-rename', 'id' => $section, 'text' => 'Archives']);
    $withGroup = $renamed->withEdit(['op' => 'layout-add', 'id' => 'files', 'parent' => $section, 'text' => 'Files']);
    $moved = $withGroup->withEdit(['op' => 'layout-move', 'name' => 'A', 'id' => 'files', 'parent' => $section]);
    $described = $moved->withEdit(['op' => 'layout-description', 'name' => 'A', 'text' => 'File name']);
    $ordered = $described->withEdit(['op' => 'layout-reorder', 'id' => $section, 'text' => '1']);

    expect(array_values($base->groups()))->toBe(['Storage', 'Processing'])
        ->and(array_values($renamed->groups()))->toBe(['Archives', 'Processing'])
        ->and(Layout::parse($withGroup->document())->positions()['A']['subsection'])->toBeNull()
        ->and(Layout::parse($moved->document())->positions()['A']['description'])->toBeNull()
        ->and(Layout::parse($ordered->document())->positions()['A'])->toBe([
            'section' => 'Archives',
            'subsection' => 'Files',
            'description' => 'File name',
        ])
        ->and(array_values($ordered->groups(true)))->toBe(['Processing', 'Archives'])
        ->and(fn () => $ordered->withEdit(['op' => 'layout-remove', 'id' => 'files', 'parent' => $section]))
        ->toThrow(VaultException::class, 'Only empty groups');
});

it('distinguishes group IDs when names include the identity delimiter', function (): void {
    $draft = new LayoutDraft([
        'version' => 1,
        'sections' => [
            ['name' => 'A/group:B', 'items' => [['group' => 'C', 'items' => []]]],
            ['name' => 'A', 'items' => [['group' => 'B/group:C', 'items' => []]]],
        ],
    ]);
    $subgroups = array_diff_key($draft->groups(), $draft->groups(true));
    [$first, $second] = array_keys($subgroups);

    expect($first)->not->toBe($second)
        ->and($draft->parent($first))->toBe('section:A/group:B')
        ->and($draft->parent($second))->toBe('section:A');
});

it('rejects invisible formatting characters in a description', function (): void {
    expect(fn () => Layout::parse([
        'version' => 1,
        'sections' => [['name' => 'Shared', 'items' => [['key' => 'A', 'description' => "Hidden\u{200D}joiner"]]]],
    ]))->toThrow(VaultException::class, 'invisible formatting characters');
});

it('keeps section and group notes and descriptions through draft edits', function (): void {
    $document = ['version' => 1, 'sections' => [
        ['name' => 'Storage', 'note' => "Where\nfiles go", 'items' => [['key' => 'A', 'description' => "One\nTwo"], ['group' => 'FTP', 'note' => 'Import', 'items' => [['key' => 'B']]]]],
        ['name' => 'Mail', 'items' => []],
    ]];
    $draft = (new LayoutDraft($document))->withEdit(['op' => 'layout-reorder', 'id' => 'section:Mail', 'text' => '-1']);

    expect($draft->document()['sections'][1])->toBe($document['sections'][0])
        ->and((new LayoutDraft($document))->document())->toBe($document);
});

it('reserves the section name Unassigned', function (): void {
    expect(fn () => Layout::parse(['version' => 1, 'sections' => [['name' => 'Unassigned', 'items' => []]]]))->toThrow(VaultException::class, 'reserved')
        ->and(Layout::parse(['version' => 1, 'sections' => [['name' => 'A', 'items' => [['group' => 'Unassigned', 'items' => []]]]]])->reason)->toBeNull();
});
