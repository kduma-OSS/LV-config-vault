<?php

declare(strict_types=1);

use KDuma\ConfigVault\Layer\AddPlaceholder;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LineKind;
use KDuma\ConfigVault\Layer\MakePlaceholder;
use KDuma\ConfigVault\Layer\Position;
use KDuma\ConfigVault\Layer\RemovePlaceholder;
use KDuma\ConfigVault\Layer\SetValue;
use KDuma\ConfigVault\Structure\StructureWriter;
use KDuma\ConfigVault\Structure\VaultStructure;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;

function ph_banner(string $title, bool $section): string
{
    return implode("\n", (new StructureWriter)->banner($title, $section))."\n";
}

function ph_heading(string $title): string
{
    return (new StructureWriter)->heading($title)."\n";
}

/**
 * @param  array<string, string>  $files
 * @return array<string, string>
 */
function ph_render(array $files): array
{
    $documents = [];

    foreach ($files as $file => $content) {
        $documents[$file] = LayerDocument::parse($file, $content);
    }
    $structure = VaultStructure::fromDocuments($documents);
    $writer = new StructureWriter;
    $out = [];

    foreach ($documents as $file => $document) {
        $out[$file] = $writer->render($document, $structure->document(), $structure->descriptions(), $structure->unassigned());
    }

    return $out;
}

/**
 * @param  array<string, string>  $files
 * @return array<string, LayerDocument>
 */
function ph_documents(array $files): array
{
    $documents = [];

    foreach ($files as $file => $content) {
        $documents[$file] = LayerDocument::parse($file, $content);
    }

    return $documents;
}

/** @param array<string, string> $files */
function ph_drift(array $files): array
{
    return VaultStructure::fromDocuments(ph_documents($files))->drift();
}

it('reads "# KEY=" in default.env as a placeholder, that is no definition, no parked definition and no candidate', function (): void {
    $doc = LayerDocument::parse('default.env', "# == A ==\n# the key\n# KEY=\nOTHER=1\n# CAND=5\n");

    expect($doc->lines()[2]->kind)->toBe(LineKind::Placeholder)
        ->and($doc->lines()[2]->name)->toBe('KEY')
        ->and($doc->lines()[2]->section)->toBe('A')
        ->and($doc->entries())->toHaveCount(1)
        ->and($doc->disabledEntries())->toBe([])
        ->and(array_column($doc->commentedCandidates(), 'name'))->toBe(['CAND'])
        ->and(array_column($doc->placeholders(), 'name'))->toBe(['KEY'])
        ->and($doc->description($doc->groups()[1]->blocks[0]))->toBe('the key')
        ->and($doc->groups()[1]->blocks[0]->placeholder)->toBeTrue()
        ->and($doc->groups()[1]->blocks[0]->active)->toBeFalse()
        ->and($doc->structureReason())->toBeNull();
});

it('keeps "# KEY=" an ordinary comment (and a candidate) in other layers, and a commented value a candidate in default.env', function (): void {
    $other = LayerDocument::parse('production.env', "# KEY=\nA=1\n");
    $default = LayerDocument::parse('default.env', "# KEY=5\n# BARE\nA=1\n");

    expect($other->lines()[0]->kind)->toBe(LineKind::Comment)
        ->and($other->placeholders())->toBe([])
        ->and(array_column($other->commentedCandidates(), 'name'))->toBe(['KEY'])
        ->and($default->lines()[0]->kind)->toBe(LineKind::Comment)
        ->and(array_column($default->commentedCandidates(), 'name'))->toBe(['KEY'])
        ->and($default->placeholders())->toBe([]);
});

it('does not read a placeholder of a key the file defines, or a second one', function (): void {
    $doc = LayerDocument::parse('default.env', "# A=\nA=1\n# B=\n# B=\n#~ C=3\n# C=\n# lower=\n");

    expect($doc->lines()[0]->kind)->toBe(LineKind::Comment)
        ->and($doc->lines()[2]->kind)->toBe(LineKind::Placeholder)
        ->and($doc->lines()[3]->kind)->toBe(LineKind::Comment)
        ->and($doc->lines()[5]->kind)->toBe(LineKind::Comment)
        ->and($doc->lines()[6]->kind)->toBe(LineKind::Placeholder) // an entry may be named like this, so may a placeholder
        ->and(array_column($doc->placeholders(), 'name'))->toBe(['B', 'lower'])
        ->and($doc->structureReason())->toBeNull();
});

it('takes the canonical order from default.env, placeholders included, and reports keys it lacks', function (): void {
    $files = [
        'default.env' => ph_banner('A', true)."# KEY_B=\nKEY_A=1\n# KEY_C=\n",
        'production.env' => ph_banner('A', true)."KEY_C=3\nKEY_B=2\nKEY_D=4\n",
    ];
    $structure = VaultStructure::fromDocuments(ph_documents($files));
    $keys = array_column($structure->document()['sections'][0]['items'], 'key');

    expect($keys)->toBe(['KEY_B', 'KEY_D', 'KEY_A', 'KEY_C'])
        ->and($structure->drift())->toBe(['production.env: key order differs', 'KEY_D is missing from default.env']);
});

it('has no drift for a key that default.env lists as a placeholder, and none without a default.env', function (): void {
    expect(ph_drift(['default.env' => "# A=\n", 'production.env' => "A=1\n"]))->toBe([])
        ->and(ph_drift(['production.env' => "A=1\n"]))->toBe([]);
});

it('adds placeholders with the description to default.env in the canonical slot and is stable', function (): void {
    $files = [
        'default.env' => ph_banner('Mail', true)."\n".ph_banner('SMTP', false)."HOST=h\n\n".ph_heading('Login')."USER=u\n\n".ph_heading('Limits')."\nLIMIT=1\n",
        'production.env' => ph_banner('Mail', true)."\n".ph_banner('SMTP', false)."HOST=h2\n\n".ph_heading('Login')."USER=u2\n# why\nPASSWORD=p\n\n".ph_heading('Limits')."LIMIT=2\n",
    ];
    $structure = VaultStructure::fromDocuments(ph_documents($files));
    $document = $structure->document();
    // the description is shared: set it in the document
    $document['sections'][0]['items'][0]['items'][3]['description'] = 'The password';

    $writer = new StructureWriter;
    $default = $writer->render(LayerDocument::parse('default.env', $files['default.env']), $document, $structure->descriptions(), $structure->unassigned());
    $production = $writer->render(LayerDocument::parse('production.env', $files['production.env']), $document, $structure->descriptions(), $structure->unassigned());

    expect($default)->toContain("USER=u\n# The password\n# PASSWORD=\n\n".ph_heading('Limits'))
        ->and($production)->toContain("# The password\nPASSWORD=p\n")
        ->and($writer->render(LayerDocument::parse('default.env', $default), $document, null, []))->toBe($default)
        ->and(LayerDocument::parse('default.env', $default)->structureReason())->toBeNull()
        ->and(array_column(LayerDocument::parse('default.env', $default)->placeholders(), 'name'))->toBe(['PASSWORD']);
});

it('never writes a placeholder for a key default.env defines, active or parked', function (): void {
    $files = [
        'default.env' => ph_banner('A', true)."A=1\n#~ B=2\n",
        'production.env' => ph_banner('A', true)."A=3\nB=4\n",
    ];

    expect(ph_render($files)['default.env'])->toBe($files['default.env']);
});

it('puts the placeholders of keys that belong to no group at the top of default.env', function (): void {
    $files = [
        'default.env' => "A=1\n",
        'production.env' => "Z=1\nA=2\nY=2\n",
    ];
    $out = ph_render($files);

    expect($out['default.env'])->toBe("# Z=\nA=1\n# Y=\n")
        ->and(ph_render($out))->toBe($out)
        ->and(ph_drift($out))->toBe([]);
});

it('removes the placeholder of a key that left the document and is not unassigned, refusing when comments of their own would be lost', function (): void {
    $writer = new StructureWriter;
    $document = ['version' => 1, 'sections' => [['name' => 'A', 'items' => [['key' => 'X']]]]];
    $default = ph_banner('A', true)."# X=\n# gone\n# GONE=\n";

    expect($writer->render(LayerDocument::parse('default.env', $default), $document))->toBe(ph_banner('A', true)."# X=\n");

    $free = ph_banner('A', true)."# X=\n# free\n\n# GONE=\n";

    expect(fn () => $writer->render(LayerDocument::parse('default.env', $free), $document))->toThrow(VaultException::class);
});

it('replaces a placeholder with the value in place and keeps the description above it', function (): void {
    $dir = sys_get_temp_dir().'/vault-ph-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/default.env', "# one\nA=1\n# the b\n# B=\nC=3\n");
    $content = (new VaultFileEditor)->renderEdits($dir.'/default.env', [new SetValue('B', 'x', position: Position::after('A'))]);
    unlink($dir.'/default.env');
    rmdir($dir);

    expect($content)->toBe("# one\nA=1\n# the b\nB=x\nC=3\n");
});

it('makes a placeholder of a definition in place, adds one at a position and removes it with its description', function (): void {
    $dir = sys_get_temp_dir().'/vault-ph-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $path = $dir.'/default.env';
    $editor = new VaultFileEditor;
    file_put_contents($path, "# one\nA=1 # note\n# the b\nB=2\n#~ C=3\n\nD=4\n");

    expect($editor->renderEdits($path, [new MakePlaceholder('A'), new MakePlaceholder('B'), new MakePlaceholder('C')]))->toBe("# one\n# A=\n# the b\n# B=\n# C=\n\nD=4\n")
        ->and($editor->renderEdits($path, [new AddPlaceholder('E', Position::after('D')), new AddPlaceholder('A')]))->toBe("# one\nA=1 # note\n# the b\nB=2\n#~ C=3\n\nD=4\n# E=\n");

    file_put_contents($path, "A=1\n# the b\n# B=\nC=3\n");

    expect($editor->renderEdits($path, [new RemovePlaceholder('B')]))->toBe("A=1\nC=3\n")
        ->and(fn () => $editor->renderEdits($dir.'/production.env', [new AddPlaceholder('B')]))->toThrow(VaultException::class);

    unlink($path);
    rmdir($dir);
});

it('writes a re-readable placeholder for a key that is not an upper-case variable name', function (): void {
    $files = ['default.env' => "# == Mail ==\nA=1\n", 'production.env' => "# == Mail ==\nA=1\nfoo.bar=2\nlower=3\n"];
    $out = ph_render($files);

    expect($out['default.env'])->toContain("# foo.bar=\n")->toContain("# lower=\n");

    $again = LayerDocument::parse('default.env', $out['default.env']);

    expect(array_map(static fn ($entry) => $entry->name, $again->placeholders()))->toBe(['foo.bar', 'lower'])
        ->and(ph_drift([...$files, 'default.env' => $out['default.env']]))->toBe([])
        ->and(ph_render([...$files, 'default.env' => $out['default.env']]))->toBe([...$out, 'production.env' => $out['production.env']]);
});
