<?php

declare(strict_types=1);

use KDuma\ConfigVault\Layer\AddGroup;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\Position;
use KDuma\ConfigVault\Layer\SetDescription;
use KDuma\ConfigVault\Layer\SetValue;
use KDuma\ConfigVault\Structure\StructureWriter;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-addgroup-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->file = $this->dir.'/production.env';
    $this->render = function (string $content, array $edits): string {
        file_put_contents($this->file, $content);

        return (new VaultFileEditor)->renderEdits($this->file, $edits);
    };
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/*') ?: [], is_file(...)));
    @rmdir($this->dir);
});

it('adds a section banner with its note after a group, before the first header or at the end', function (): void {
    $render = $this->render;
    $edits = [new AddGroup('Mail', null, 'About **mail**', 'Storage'), new SetValue('M', '1', position: Position::startOfGroup('Mail'))];
    $content = $render("# == Storage ==\nS=1\n\n\n# == Cache ==\nC=1\n", $edits);
    $document = LayerDocument::parse('production.env', $content);

    expect(array_map(static fn ($group): ?string => $group->section, $document->groups()))->toBe([null, 'Storage', 'Mail', 'Cache'])
        ->and($content)->toContain("S=1\n\n\n#")
        ->and($content)->toContain("# About **mail**\n\nM=1\n\n\n# == Cache ==");

    $first = $render("U=1\n\n# == Storage ==\nS=1\n", [new AddGroup('Mail')]);
    expect(array_map(static fn ($group): ?string => $group->section, LayerDocument::parse('production.env', $first)->groups()))->toBe([null, 'Mail', 'Storage'])
        ->and($first)->toStartWith("U=1\n\n\n".str_repeat('#', 60)."\n");

    $empty = $render('', [new AddGroup('Mail', null, null)]);
    expect(LayerDocument::parse('production.env', $empty)->groups()[1]->section)->toBe('Mail');
});

it('adds a subsection to an existing section and refuses duplicates and missing sections', function (): void {
    $render = $this->render;
    $content = $render("# == Storage ==\nS=1\n", [new AddGroup('Storage', 'FTP', 'Import', 'Storage'), new SetValue('H', 'x', position: Position::startOfGroup('Storage', 'FTP'))]);
    $group = LayerDocument::parse('production.env', $content)->groups()[2];

    expect([$group->section, $group->subsection])->toBe(['Storage', 'FTP'])
        ->and($content)->toContain("# Import\n\nH=x\n")
        ->and(fn () => $render("# == Storage ==\n", [new AddGroup('Storage')]))->toThrow(VaultException::class)
        ->and(fn () => $render("# == Storage ==\n", [new AddGroup('Other', 'FTP')]))->toThrow(VaultException::class)
        ->and(fn () => $render("# == Storage ==\n", [new AddGroup('Unassigned')]))->toThrow(VaultException::class);
});

it('places a key at the start of its group, before the description of the first key', function (): void {
    $render = $this->render;
    $content = $render("# == Storage ==\n# Driver\nDRIVER=s3\nOTHER=1\n", [
        new SetValue('FIRST', '1', position: Position::startOfGroup('Storage')),
        new SetDescription('FIRST', 'Shared'),
    ]);

    expect($content)->toBe("# == Storage ==\n# Shared\nFIRST=1\n# Driver\nDRIVER=s3\nOTHER=1\n");

    $noted = "# == Storage ==\n# Note\n\n# Driver\nDRIVER=s3\n";
    expect($render($noted, [new SetValue('FIRST', '1', position: Position::startOfGroup('Storage'))]))->toBe("# == Storage ==\n# Note\n\nFIRST=1\n# Driver\nDRIVER=s3\n");
});

it('keeps a following header apart from a group added in front of it', function (): void {
    $render = $this->render;
    $content = $render("# == App ==\nA=1\n", [new AddGroup('Mail'), new SetValue('M', '1', position: Position::startOfGroup('Mail'))]);

    expect($content)->toBe(implode("\n", [...(new StructureWriter)->banner('Mail', true), 'M=1', '', '', '# == App ==', 'A=1', '']));
});

it('allows a subsection named Unassigned but not a section', function (): void {
    $content = ($this->render)("# == Mail ==\nA=1\n", [new AddGroup('Mail', 'Unassigned', null, 'Mail')]);

    expect(LayerDocument::parse('production.env', $content)->groups()[2]->subsection)->toBe('Unassigned')
        ->and(LayerDocument::parse('production.env', $content)->structureReason())->toBeNull();
});
