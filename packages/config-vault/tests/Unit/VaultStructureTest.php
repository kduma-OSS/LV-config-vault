<?php

declare(strict_types=1);

use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Structure\VaultStructure;
use KDuma\ConfigVault\Vault;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-structure-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    @rmdir($this->dir);
});

/** @param array<string, string> $files */
function structure_of(array $files): VaultStructure
{
    $documents = [];

    foreach ($files as $file => $content) {
        $documents[$file] = LayerDocument::parse($file, $content);
    }

    return VaultStructure::fromDocuments($documents);
}

/** @return array<string, array{note: ?string, own: list<string>, groups: array<string, list<string>>}> */
function flat_document(VaultStructure $structure): array
{
    $flat = [];

    foreach ($structure->document()['sections'] as $section) {
        $own = [];
        $groups = [];

        foreach ($section['items'] as $item) {
            if (isset($item['key'])) {
                $own[] = $item['key'];
            } else {
                $groups[$item['group']] = array_column($item['items'], 'key');
            }
        }
        $flat[$section['name']] = ['note' => $section['note'] ?? null, 'own' => $own, 'groups' => $groups];
    }

    return $flat;
}

it('merges three layers: the first layer sets the order, later layers insert what is new after their preceding item', function (): void {
    $structure = structure_of([
        'default.env' => "# == Mail ==\nHOST=1\nPORT=2\n# == App ==\nNAME=x\n",
        'production.env' => "# == Mail ==\nHOST=1\nUSER=u\nPORT=2\n# == Cache ==\nDRIVER=r\n# == App ==\nNAME=x\n",
        'staging.env' => "# == Queue ==\nCONN=s\n# == Mail ==\nPASS=p\nHOST=1\n",
    ]);
    $flat = flat_document($structure);

    expect(array_keys($flat))->toBe(['Queue', 'Mail', 'Cache', 'App'])
        ->and($flat['Mail']['own'])->toBe(['PASS', 'HOST', 'USER', 'PORT'])
        ->and($structure->files())->toBe(['default.env', 'production.env', 'staging.env']);
});

it('merges the groups of a section and takes the group of a key from the first layer that has it', function (): void {
    $structure = structure_of([
        'default.env' => "# == A ==\nK1=1\n# -- S1 --\nK2=1\n",
        'production.env' => "# == A ==\n# -- S0 --\nK3=1\n# -- S1 --\nK1=2\nK4=1\n",
    ]);
    $flat = flat_document($structure);

    expect($flat['A']['own'])->toBe(['K1'])
        ->and($flat['A']['groups'])->toBe(['S0' => ['K3'], 'S1' => ['K4', 'K2']]);
});

it('does not list unassigned keys in the document, and puts section keys before subsections', function (): void {
    $structure = structure_of([
        'default.env' => "FREE=1\n# == A ==\n# -- S --\nK=1\nLATE=1\n",
    ]);
    $document = $structure->document();

    expect($structure->unassigned())->toBe(['FREE'])
        ->and(array_column($document['sections'], 'name'))->toBe(['A'])
        ->and($document['sections'][0]['items'][0])->toHaveKey('group');
});

it('takes the first non-empty description and note and counts keys that exist only disabled', function (): void {
    $structure = structure_of([
        'default.env' => "# == A ==\nK=1\n",
        'production.env' => "# == A ==\n# the note\n\n# first\nK=2\n#~ ONLY=1\n",
        'staging.env' => "# == A ==\n# other note\n\n# second\nK=3\n# for only\n#~ ONLY=2\n",
    ]);
    $document = $structure->document();

    expect($document['sections'][0]['note'])->toBe('the note')
        ->and($document['sections'][0]['items'])->toBe([['key' => 'K', 'description' => 'first'], ['key' => 'ONLY', 'description' => 'for only']]);
});

it('never reads an inline comment as a description, and offers the ones that agree as candidates', function (): void {
    $structure = structure_of([
        'default.env' => "A=1 #Host\nB=1 #one\nC=1\nD=1 #Own\n",
        'production.env' => "A=2 #Host\nB=2 #two\n# Above\nD=2\nE=1 #Single\n",
    ]);

    expect($structure->descriptions())->toBe(['D' => 'Above'])
        ->and($structure->inlineDescriptionCandidates())->toBe(['A' => 'Host', 'E' => 'Single'])
        ->and($structure->drift())->not->toContain('A: description is stored inline');
});

it('reports the exact drift strings', function (): void {
    $structure = structure_of([
        'default.env' => "# == Storage ==\n# Note\n\n# Disk\nDRIVER=a\nREGION=b\n# == Other ==\nX=1\n",
        'production.env' => "# == Other ==\nX=1\nDRIVER=a\n# == Storage ==\nREGION=b\n",
        'staging.env' => "# == Storage ==\nREGION=b\n# Another disk\nDRIVER=a\n# == Other ==\nX=1\n",
    ]);

    expect($structure->drift())->toBe([
        'production.env: group order differs',
        'note of "Storage" differs in production.env',
        'note of "Storage" differs in staging.env',
        'staging.env: key order differs',
        'DRIVER is in "Storage" in default.env but in "Other" in production.env',
        'DRIVER has a different description in production.env',
        'DRIVER has a different description in staging.env',
    ]);
});

it('has no drift when every layer carries the same structure', function (): void {
    $same = "# == A ==\n# note\n\n# desc\nK=1\n";
    $structure = structure_of(['default.env' => $same, 'production.env' => $same]);

    expect($structure->drift())->toBe([])
        ->and($structure->writable())->toBeTrue()
        ->and($structure->reason())->toBeNull();
});

it('reports a read-only layer with its reason and is not writable', function (): void {
    $structure = structure_of(['default.env' => "A=1\n", 'production.env' => "A=1\nA=2\n"]);

    expect($structure->writable())->toBeFalse()
        ->and($structure->reason())->toBe('production.env: A is defined more than once')
        ->and($structure->drift())->toBe(['production.env: structure is read-only (A is defined more than once)']);
});

it('reads the layer files of a vault in order: default, environments sorted, variants after their environment', function (): void {
    foreach (['staging.env', 'production.web.env', 'production.env', 'default.env', 'production.api.env'] as $file) {
        file_put_contents($this->dir.'/'.$file, "# == A ==\nK=1\n");
    }
    $vault = new Vault($this->dir);
    $structure = $vault->structure();

    expect($structure->files())->toBe(['default.env', 'production.env', 'production.api.env', 'production.web.env', 'staging.env'])
        ->and(array_keys($structure->etags()))->toBe($structure->files())
        ->and($structure->etags()['default.env'])->toBe(hash('sha256', "# == A ==\nK=1\n"));
});

it('does not make drift a problem of check()', function (): void {
    file_put_contents($this->dir.'/default.env', "# == A ==\nK=1\n");
    file_put_contents($this->dir.'/production.env', "# == B ==\nK=1\n");

    $vault = new Vault($this->dir);

    expect($vault->structure()->drift())->not->toBe([])
        ->and(implode("\n", $vault->check()))->not->toContain('differs');
});
