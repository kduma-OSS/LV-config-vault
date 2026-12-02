<?php

declare(strict_types=1);

use KDuma\ConfigVault\Layer\AddHeading;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LineKind;
use KDuma\ConfigVault\Layer\Position;
use KDuma\ConfigVault\Layer\SetValue;
use KDuma\ConfigVault\Layout\Layout;
use KDuma\ConfigVault\Layout\LayoutDraft;
use KDuma\ConfigVault\Structure\StructureWriter;
use KDuma\ConfigVault\Structure\VaultStructure;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;

const RULE = '############################################################';

function hd(string $title): string
{
    return (new StructureWriter)->heading($title)."\n";
}

/** The emSzmal part of a vault in the banner style of the writer (fictional values). */
function emszmal_default(): string
{
    $banner = static fn (string $title, bool $section): string => implode("\n", (new StructureWriter)->banner($title, $section))."\n";

    return $banner('Integrations', true)."\n".$banner('emSzmal API', false)
        ."EMSZMAL_API_ID=1001\nEMSZMAL_API_KEY=key-1\n"
        ."\n".hd('Dane logowania do banku')
        ."EMSZMAL_BANK_PROVIDER_ID=7\nEMSZMAL_BANK_LOGIN=login1\nEMSZMAL_BANK_PASSWORD=pass1\nEMSZMAL_BANK_LOGIN2=login2\nEMSZMAL_BANK_PASSWORD2=pass2\n"
        ."\n".hd('Numery Kont Bankowych')
        ."EMSZMAL_MAIN_ACCOUNT=11112222\nEMSZMAL_ADDITIONAL_ACCOUNT=33334444\n";
}

/** @return list<string> */
function item_names(array $items): array
{
    return array_map(static fn (array $item): string => isset($item['key']) ? $item['key'] : (isset($item['heading']) ? '#'.$item['heading'] : (isset($item['group']) ? 'group:'.$item['group'] : '---')), $items);
}

it('reads a title line with no banner line next to it as a heading and a lone full line as a separator', function (): void {
    $doc = LayerDocument::parse('a.env', "# == Mail ==\nA=1\n\n".hd('Login')."B=2\n\n".RULE."\nC=3\n");
    $group = $doc->groups()[1];

    expect($doc->structureReason())->toBeNull()
        ->and($doc->lines()[3]->kind)->toBe(LineKind::Heading)
        ->and($doc->lines()[3]->name)->toBe('Login')
        ->and($doc->lines()[3]->section)->toBe('Mail')
        ->and($doc->lines()[6]->kind)->toBe(LineKind::Separator)
        ->and(array_map(static fn ($m): ?string => $m->name, $group->marks))->toBe(['Login', null])
        ->and(array_map(static fn ($m): int => $m->before, $group->marks))->toBe([1, 2])
        ->and($doc->entry('C')->section)->toBe('Mail');
});

it('reads the comment run under a heading, ended by a blank line, as its note, and a run that leads to an entry as a description', function (): void {
    $doc = LayerDocument::parse('a.env', "# == Mail ==\n".hd('Login')."# **Bank** login\n# second line\n\nB=2\n\n".hd('Other')."# describes C\nC=3\n");
    [$login, $other] = $doc->groups()[1]->marks;

    expect($doc->headingNote($login))->toBe("**Bank** login\nsecond line")
        ->and($doc->headingNote($other))->toBeNull()
        ->and($doc->description($doc->groups()[1]->blocks[1]))->toBe('describes C')
        ->and($doc->lines()[2]->role)->toBe('note')
        ->and($doc->commentedCandidates())->toBe([]);
});

it('keeps a title next to a full line part of the banner, not a heading', function (): void {
    $banner = RULE."\n######## Images ########\n".RULE."\n";
    $doc = LayerDocument::parse('a.env', "# == Mail ==\nA=1\n\n".$banner."B=2\n\n".RULE."\n".hd('Below')."C=3\n");

    expect($doc->groups())->toHaveCount(3)
        ->and($doc->groups()[2]->subsection)->toBe('Images')
        ->and($doc->groups()[1]->marks)->toBe([])
        ->and($doc->groups()[2]->marks)->toBe([]); // a full line directly above a title is no separator and the title is no heading
});

it('reads banners and headings that follow each other', function (): void {
    $banner = RULE."\n######## Images ########\n".RULE."\n";
    $doc = LayerDocument::parse('a.env', "# == Mail ==\nA=1\n\n".$banner."\n".hd('First')."B=2\n\n".RULE."\nC=3\n");
    $images = $doc->groups()[2];

    expect($doc->structureReason())->toBeNull()
        ->and($images->subsection)->toBe('Images')
        ->and(array_map(static fn ($m): ?string => $m->name, $images->marks))->toBe(['First', null])
        ->and($doc->entry('C')->subsection)->toBe('Images');
});

it('makes the structure read-only for a repeated or invalid heading', function (string $content, string $reason): void {
    $doc = LayerDocument::parse('a.env', $content);

    expect($doc->editable())->toBeTrue()
        ->and($doc->structureReason())->toBe($reason);
})->with([
    'repeated heading' => ["# == Mail ==\n".hd('X')."A=1\n".hd('X')."B=2\n", 'heading "X" appears more than once in "Mail"'],
    'heading with ==' => ["# == Mail ==\n######## a == b ########\nA=1\n", 'the heading "a == b" has an invalid name'],
]);

it('allows the same heading in different groups', function (): void {
    $doc = LayerDocument::parse('a.env', "# == Mail ==\n".hd('X')."A=1\n# -- Smtp --\n".hd('X')."B=2\n");

    expect($doc->structureReason())->toBeNull();
});

it('reads the emSzmal example: headings in order, keys under them', function (): void {
    $structure = VaultStructure::fromDocuments(['default.env' => LayerDocument::parse('default.env', emszmal_default())]);
    $document = $structure->document();
    $subsection = $document['sections'][0]['items'][0];

    expect($document['sections'][0]['name'])->toBe('Integrations')
        ->and($subsection['group'])->toBe('emSzmal API')
        ->and(item_names($subsection['items']))->toBe([
            'EMSZMAL_API_ID', 'EMSZMAL_API_KEY', '#Dane logowania do banku',
            'EMSZMAL_BANK_PROVIDER_ID', 'EMSZMAL_BANK_LOGIN', 'EMSZMAL_BANK_PASSWORD', 'EMSZMAL_BANK_LOGIN2', 'EMSZMAL_BANK_PASSWORD2',
            '#Numery Kont Bankowych', 'EMSZMAL_MAIN_ACCOUNT', 'EMSZMAL_ADDITIONAL_ACCOUNT',
        ])
        ->and(Layout::parse($document)->reason)->toBeNull()
        ->and($structure->drift())->toBe([]);
});

it('renders the emSzmal example to the same bytes, twice', function (): void {
    $content = emszmal_default();
    $layer = LayerDocument::parse('default.env', $content);
    $structure = VaultStructure::fromDocuments(['default.env' => $layer]);
    $writer = new StructureWriter;
    $once = $writer->render($layer, $structure->document(), $structure->descriptions());
    $twice = $writer->render(LayerDocument::parse('default.env', $once), $structure->document(), $structure->descriptions());

    expect($once)->toBe($content)
        ->and($twice)->toBe($once);
});

it('writes a heading to a layer only when a key of its run is there: a layer with only the main account gets only its heading', function (): void {
    $documents = [
        'default.env' => LayerDocument::parse('default.env', emszmal_default()),
        'production.env' => LayerDocument::parse('production.env', "EMSZMAL_MAIN_ACCOUNT=99990000\n"),
    ];
    $structure = VaultStructure::fromDocuments($documents);
    $writer = new StructureWriter;
    $banner = static fn (string $title, bool $section): string => implode("\n", (new StructureWriter)->banner($title, $section))."\n";

    $production = $writer->render($documents['production.env'], $structure->document(), $structure->descriptions(), $structure->unassigned());

    expect($production)->toBe($banner('Integrations', true)."\n".$banner('emSzmal API', false)."\n".hd('Numery Kont Bankowych')."EMSZMAL_MAIN_ACCOUNT=99990000\n")
        ->and($writer->render(LayerDocument::parse('production.env', $production), $structure->document(), $structure->descriptions()))->toBe($production);
});

it('counts a parked key and a key of the next run correctly: a separator needs a key of its own run', function (): void {
    $document = ['version' => 1, 'sections' => [['name' => 'Mail', 'items' => [
        ['key' => 'A'], ['separator' => true], ['key' => 'B'], ['heading' => 'H', 'note' => 'about H'], ['key' => 'C'], ['key' => 'D'],
    ]]]];
    $writer = new StructureWriter;
    $only = static fn (string $content): string => $writer->render(LayerDocument::parse('x.env', $content), $document);

    expect($only("C=1\n"))->toBe(implode("\n", $writer->banner('Mail', true))."\n\n".hd('H')."# about H\n\nC=1\n")
        ->and($only("A=1\nD=1\n"))->toContain("A=1\n")->toContain("# about H\n\nD=1\n")->and(substr_count($only("A=1\nD=1\n"), RULE))->toBe(4)
        ->and($only("A=1\n#~ B=2\n"))->toContain("A=1\n\n".RULE."\n#~ B=2\n")
        ->and($only("A=1\n"))->not->toContain(hd('H'));
});

it('writes every heading and separator to default.env, also those without a key', function (): void {
    $document = ['version' => 1, 'sections' => [['name' => 'Mail', 'items' => [
        ['key' => 'A'], ['heading' => 'Empty'], ['separator' => true], ['heading' => 'Last'], ['key' => 'B'],
    ]]]];
    $out = (new StructureWriter)->render(LayerDocument::parse('default.env', "A=1\nB=2\n"), $document);
    $other = (new StructureWriter)->render(LayerDocument::parse('other.env', "A=1\nB=2\n"), $document);

    expect($out)->toContain("A=1\n\n".hd('Empty')."\n".RULE."\n\n".hd('Last')."B=2\n")
        ->and(substr_count($out, RULE))->toBe(5)
        ->and($other)->not->toContain('Empty')->toContain("A=1\n\n".hd('Last')."B=2\n")
        ->and(substr_count($other, RULE))->toBe(4);
});

it('never loses a free comment next to a heading', function (): void {
    $content = "# == Mail ==\nA=1\n\n# a free comment\n\n".hd('H')."\n# KEY_X=1\nB=2\n";
    $document = ['version' => 1, 'sections' => [['name' => 'Mail', 'items' => [['key' => 'A'], ['heading' => 'H'], ['key' => 'B']]]]];
    $out = (new StructureWriter)->render(LayerDocument::parse('default.env', $content), $document);

    expect($out)->toContain('# a free comment')->toContain('# KEY_X=1')
        ->and((new StructureWriter)->render(LayerDocument::parse('default.env', $out), $document))->toBe($out);
});

it('merges headings of three layers: identity by group and name, first non-empty note wins', function (): void {
    $structure = VaultStructure::fromDocuments([
        'default.env' => LayerDocument::parse('default.env', "# == Mail ==\nA=1\n\n".hd('One')."B=2\n"),
        'production.env' => LayerDocument::parse('production.env', "# == Mail ==\nA=1\n\n".hd('One')."# prod note\n\nB=2\n\n".hd('Two')."C=3\n"),
        'staging.env' => LayerDocument::parse('staging.env', "# == Mail ==\n".hd('Two')."# stage note\n\nC=3\nD=4\n\n".hd('One')."# other\n\nB=2\n"),
    ]);

    expect(item_names($structure->document()['sections'][0]['items']))->toBe(['A', '#One', 'B', '#Two', 'C', 'D'])
        ->and($structure->document()['sections'][0]['items'][1])->toBe(['heading' => 'One', 'note' => 'prod note'])
        ->and($structure->document()['sections'][0]['items'][3])->toBe(['heading' => 'Two', 'note' => 'stage note']);
});

it('identifies a separator by the key that follows it, so a layer with a subset of the keys does not drift', function (): void {
    $default = "# == Mail ==\nA=1\n\n".RULE."\nB=2\n\n".RULE."\nC=3\n\n".RULE."\nD=4\n";
    $structure = VaultStructure::fromDocuments([
        'default.env' => LayerDocument::parse('default.env', $default),
        'production.env' => LayerDocument::parse('production.env', "# == Mail ==\nC=3\n\n".RULE."\nD=4\n"),
    ]);

    expect(item_names($structure->document()['sections'][0]['items']))->toBe(['A', '---', 'B', '---', 'C', '---', 'D'])
        ->and($structure->drift())->toBe([]);

    $document = $structure->document();
    $writer = new StructureWriter;
    $production = $writer->render(LayerDocument::parse('production.env', "# == Mail ==\nC=3\nD=4\n"), $document);

    expect($production)->toBe(implode("\n", $writer->banner('Mail', true))."\n\n".RULE."\nC=3\n\n".RULE."\nD=4\n");

    $again = VaultStructure::fromDocuments(['default.env' => LayerDocument::parse('default.env', $default), 'production.env' => LayerDocument::parse('production.env', $production)]);

    expect($again->drift())->toBe([]);
});

it('reports heading notes and item order that differ between layers', function (): void {
    $structure = VaultStructure::fromDocuments([
        'default.env' => LayerDocument::parse('default.env', "# == Mail ==\n# -- Smtp --\nA=1\n\n".hd('One')."# note\n\nB=2\n\n".hd('Two')."C=3\n"),
        'production.env' => LayerDocument::parse('production.env', "# == Mail ==\n# -- Smtp --\n".hd('Two')."C=3\n\n".hd('One')."# changed\n\nB=2\nA=1\n"),
    ]);

    expect($structure->drift())->toBe([
        'note of heading "One" in "Mail / Smtp" differs in production.env',
        'production.env: key order differs',
    ]);
});

it('validates headings and separators in a layout document', function (): void {
    $items = static fn (array $items): array => ['version' => 1, 'sections' => [['name' => 'Mail', 'items' => $items]]];
    $document = $items([['key' => 'A'], ['heading' => 'H', 'note' => "line\n\nline"], ['separator' => true], ['group' => 'G', 'items' => [['heading' => 'H'], ['key' => 'B'], ['separator' => true]]]]);

    expect(Layout::parse($document)->document)->toBe($document)
        ->and(Layout::parse($document)->reason)->toBeNull()
        ->and(array_keys(Layout::parse($document)->positions()))->toBe(['A', 'B'])
        ->and(Layout::parse($items([['heading' => ' H ']]))->document['sections'][0]['items'])->toBe([['heading' => 'H']]);
});

it('refuses duplicate or invalid headings, an invalid separator and unknown fields', function (array $items): void {
    expect(fn () => Layout::parse(['version' => 1, 'sections' => [['name' => 'Mail', 'items' => $items]]]))->toThrow(VaultException::class);
})->with([
    'duplicate heading' => [[['heading' => 'H'], ['key' => 'A'], ['heading' => 'H']]],
    'duplicate after trim' => [[['heading' => 'H'], ['heading' => 'H ']]],
    'empty' => [[['heading' => '  ']]],
    'too long' => [[['heading' => str_repeat('x', 201)]]],
    'control character' => [[['heading' => "a\nb"]]],
    'equals signs' => [[['heading' => 'a == b']]],
    'not a string' => [[['heading' => 5]]],
    'separator false' => [[['separator' => false]]],
    'two discriminators' => [[['heading' => 'H', 'key' => 'A']]],
    'banner like note' => [[['heading' => 'H', 'note' => '### x ###']]],
]);

it('flags unknown fields of headings and separators as a reason', function (): void {
    $document = ['version' => 1, 'sections' => [['name' => 'Mail', 'items' => [['heading' => 'H', 'extra' => 1], ['separator' => true]]]]];

    expect(Layout::parse($document)->reason)->not->toBeNull()
        ->and(Layout::parse(['version' => 1, 'sections' => [['name' => 'Mail', 'items' => [['separator' => true, 'extra' => 1]]]]])->reason)->not->toBeNull();
});

it('keeps headings and separators in place when the draft moves a key', function (): void {
    $document = ['version' => 1, 'sections' => [
        ['name' => 'Mail', 'items' => [
            ['key' => 'A'], ['heading' => 'H', 'note' => 'n'], ['key' => 'B'], ['separator' => true],
            ['group' => 'G', 'items' => [['key' => 'C'], ['heading' => 'GH'], ['key' => 'D'], ['separator' => true], ['key' => 'E']]],
        ]],
        ['name' => 'App', 'items' => [['heading' => 'AH'], ['key' => 'F']]],
    ]];
    $draft = new LayoutDraft($document);

    expect($draft->document())->toBe($document);

    $moved = $draft->withEdit(['op' => 'layout-move', 'name' => 'D', 'id' => 'section:App', 'parent' => '', 'before' => null]);
    $app = $moved->document()['sections'][1]['items'];
    $group = $moved->document()['sections'][0]['items'][4]['items'];

    expect(item_names($app))->toBe(['#AH', 'F', 'D'])
        ->and(item_names($group))->toBe(['C', '#GH', '---', 'E'])
        ->and(item_names($moved->document()['sections'][0]['items']))->toBe(['A', '#H', 'B', '---', 'group:G'])
        ->and($draft->keysIn('section:App'))->toBe(['F']);

    $within = $draft->withEdit(['op' => 'layout-move', 'name' => 'E', 'id' => 'group:'.strlen('section:Mail').':section:MailG', 'parent' => 'section:Mail', 'before' => 'D']);

    expect(item_names($within->document()['sections'][0]['items'][4]['items']))->toBe(['C', '#GH', 'E', 'D', '---'])
        ->and(Layout::parse($within->document())->reason)->toBeNull();

    $toEnd = $draft->withEdit(['op' => 'layout-move', 'name' => 'C', 'id' => 'group:'.strlen('section:Mail').':section:MailG', 'parent' => 'section:Mail', 'before' => null]);

    expect(item_names($toEnd->document()['sections'][0]['items'][4]['items']))->toBe(['#GH', 'D', '---', 'E', 'C']);
});

it('inserts a heading with its note and puts a new key under it', function (): void {
    $dir = sys_get_temp_dir().'/vault-heading-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $path = $dir.'/production.env';
    $banner = implode("\n", (new StructureWriter)->banner('Mail', true))."\n";
    file_put_contents($path, $banner."\n# desc of A\nA=1\n\nZ=9\n");
    $editor = new VaultFileEditor;

    $out = $editor->renderEdits($path, [
        new AddHeading('Mail', null, 'Login', "a **note**\nsecond", Position::after('A')),
        new SetValue('B', '2', position: Position::afterHeading('Mail', null, 'Login')),
    ]);

    expect($out)->toBe($banner."\n# desc of A\nA=1\n\n".hd('Login')."# a **note**\n# second\n\nB=2\n\nZ=9\n");

    $start = $editor->renderEdits($path, [new AddHeading('Mail', null, 'Top'), new SetValue('B', '2', position: Position::afterHeading('Mail', null, 'Top'))]);

    expect($start)->toBe($banner."\n".hd('Top')."B=2\n\n# desc of A\nA=1\n\nZ=9\n")
        ->and(fn () => $editor->renderEdits($path, [new AddHeading('Mail', null, 'Login'), new AddHeading('Mail', null, 'Login')]))->toThrow(VaultException::class);

    unlink($path);
    rmdir($dir);
});

it('round-trips descriptions and layer notes under headings and keeps every line', function (): void {
    $content = implode("\n", (new StructureWriter)->banner('Mail', true))."\n# about mail\n\n# the host\nHOST=a # layer\n\n".hd('Login')."# Login **note**\n\n# the user\nUSER=u\n#~ PASS=old\n\n".RULE."\n\n# free comment\n\n# the port\nPORT=25\n";
    $layer = LayerDocument::parse('default.env', $content);
    $structure = VaultStructure::fromDocuments(['default.env' => $layer]);
    $writer = new StructureWriter;
    $out = $writer->render($layer, $structure->document(), $structure->descriptions());

    expect($out)->toBe($content)
        ->and($structure->document()['sections'][0]['items'][1])->toBe(['heading' => 'Login', 'note' => 'Login **note**'])
        ->and($structure->descriptions())->toBe(['HOST' => 'the host', 'USER' => 'the user', 'PORT' => 'the port']);
});

it('keeps a lone title or full line before the first section as an ordinary comment: writable, kept verbatim, idempotent', function (string $lead): void {
    $content = $lead."\n\nA=1\n\n# == Mail ==\nB=2\n";
    $doc = LayerDocument::parse('default.env', $content);

    expect($doc->structureReason())->toBeNull()
        ->and($doc->lines()[0]->kind)->toBe(LineKind::Comment);

    $structure = VaultStructure::fromDocuments(['default.env' => $doc]);
    $writer = new StructureWriter;
    $out = $writer->render($doc, $structure->document(), $structure->descriptions(), $structure->unassigned());

    expect($out)->toContain($lead."\n")
        ->and($writer->render(LayerDocument::parse('default.env', $out), $structure->document(), $structure->descriptions(), $structure->unassigned()))->toBe($out);
})->with([
    'title' => ['####### Moja aplikacja #######'],
    'full line' => [RULE],
]);

it('keeps one separator identity whichever keys of its run a layer lacks', function (array $layers): void {
    $files = ['default.env' => "# == Mail ==\nX=1\n\n".RULE."\nA=1\nB=2\n"];

    foreach ($layers as $name => $body) {
        $files[$name.'.env'] = "# == Mail ==\n".$body;
    }
    $documents = static fn (array $files): array => array_map(static fn (string $content, string $file): LayerDocument => LayerDocument::parse($file, $content), $files, array_keys($files));
    $structure = VaultStructure::fromDocuments(array_combine(array_keys($files), $documents($files)));

    expect(item_names($structure->document()['sections'][0]['items']))->toBe(['X', '---', 'A', 'B'])
        ->and($structure->drift())->toBe([]);

    $writer = new StructureWriter;
    $rewritten = $files;

    foreach ($files as $file => $content) {
        $rewritten[$file] = $writer->render(LayerDocument::parse($file, $content), $structure->document(), $structure->descriptions(), $structure->unassigned());
    }
    $again = VaultStructure::fromDocuments(array_combine(array_keys($rewritten), $documents($rewritten)));

    expect(item_names($again->document()['sections'][0]['items']))->toBe(['X', '---', 'A', 'B'])
        ->and($again->drift())->toBe([]);
})->with([
    'without the first key of the run' => [['prod' => "X=1\n\n".RULE."\nB=2\n"]],
    'only the last key' => [['prod' => "\n".RULE."\nB=2\n"]],
    'only the first key of the run' => [['prod' => "X=1\n\n".RULE."\nA=1\n"]],
    'nothing of the run' => [['prod' => "X=1\n"]],
    'several subsets' => [['prod' => "X=1\n\n".RULE."\nB=2\n", 'staging' => "\n".RULE."\nA=1\n", 'test' => "A=1\nB=2\n"]],
]);
