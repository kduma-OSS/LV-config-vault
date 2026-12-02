<?php

declare(strict_types=1);

use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LayerLine;
use KDuma\ConfigVault\Layer\LineKind;
use KDuma\ConfigVault\Layout\Layout;
use KDuma\ConfigVault\Structure\VaultStructure;
use KDuma\ConfigVault\VaultException;

const FULL = '##########################################################';

function section_banner(string $title): string
{
    return implode("\n", [FULL, FULL, '######## '.$title.' ########', FULL, FULL])."\n";
}

function subsection_banner(string $title): string
{
    return implode("\n", [FULL, '######## '.$title.' ########', FULL])."\n";
}

/** @return list<string> "section|subsection" of the headers in order */
function header_names(LayerDocument $doc): array
{
    return array_map(static fn ($g): string => (string) $g->section.'|'.(string) $g->subsection, array_values(array_filter($doc->groups(), static fn ($g): bool => $g->headerStart !== null)));
}

it('reads a banner of five lines as a section and a banner of three lines as a subsection', function (): void {
    $doc = LayerDocument::parse('a.env', section_banner('Storage')."A=1\n\n".subsection_banner('Images')."B=2\n");

    expect(header_names($doc))->toBe(['Storage|', 'Storage|Images'])
        ->and($doc->sections())->toBe(['Storage'])
        ->and($doc->entry('A')->section)->toBe('Storage')
        ->and($doc->entry('A')->subsection)->toBeNull()
        ->and($doc->entry('B')->section)->toBe('Storage')
        ->and($doc->entry('B')->subsection)->toBe('Images')
        ->and($doc->lines()[2]->kind)->toBe(LineKind::Section)
        ->and($doc->lines()[0]->kind)->toBe(LineKind::Section)
        ->and($doc->lines()[0]->header)->toBe(0)
        ->and($doc->lines()[2]->name)->toBe('Storage')
        ->and($doc->lines()[8]->kind)->toBe(LineKind::Subsection)
        ->and($doc->structureReason())->toBeNull();
});

it('keeps a title next to a full line, and a banner without a title, as ordinary comments', function (): void {
    $doc = LayerDocument::parse('a.env', "A=1\n\n".FULL."\n######## Below ########\nC=3\n\n######## Above ########\n".FULL."\nD=4\n");

    expect($doc->groups())->toHaveCount(1)
        ->and(header_names($doc))->toBe([])
        ->and($doc->lines()[3]->kind)->toBe(LineKind::Comment)
        ->and($doc->lines()[2]->kind)->toBe(LineKind::Comment)
        ->and($doc->lines()[6]->kind)->toBe(LineKind::Comment)
        ->and($doc->lines()[7]->kind)->toBe(LineKind::Comment)
        ->and($doc->entry('C')->section)->toBeNull();
});

it('does not read a run of two titles as a banner', function (): void {
    $doc = LayerDocument::parse('a.env', FULL."\n######## One ########\n######## Two ########\n".FULL."\nA=1\n");

    expect(header_names($doc))->toBe([]);
});

it('reads compact markers and refuses dash and equals look-alikes', function (): void {
    $doc = LayerDocument::parse('a.env', "# == Mail ==\n# -- Smtp --\nA=1\n# -----\n# =====\n# -- --\n# == -x ==\nB=2\n#== Tight ==\nC=3\n");

    expect(header_names($doc))->toBe(['Mail|', 'Mail|Smtp', 'Tight|'])
        ->and($doc->lines()[0]->kind)->toBe(LineKind::Section)
        ->and($doc->lines()[1]->kind)->toBe(LineKind::Subsection)
        ->and($doc->lines()[3]->kind)->toBe(LineKind::Comment)
        ->and($doc->lines()[6]->kind)->toBe(LineKind::Comment)
        ->and($doc->entry('B')->subsection)->toBe('Smtp');
});

it('reads a note under a header and a description above an entry', function (): void {
    $doc = LayerDocument::parse('a.env', "# == Mail ==\n# Note line one\n#\n# - item\n\n# the host\n# second line\nHOST=smtp # layer note\nPORT=25\n");
    $group = $doc->groups()[1];

    expect($doc->note($group))->toBe("Note line one\n\n- item")
        ->and($doc->entry('HOST')->description())->toBe("the host\nsecond line")
        ->and($doc->entry('HOST')->note())->toBe('layer note')
        ->and($doc->entry('PORT')->description())->toBeNull()
        ->and($doc->entry('PORT')->note())->toBeNull()
        ->and(array_map(static fn (LayerLine $l): ?string => $l->role, $doc->lines()))->toBe([null, 'note', 'note', 'note', null, 'description', 'description', null, null]);
});

it('reads a comment run that leads straight into an entry as its description, not as a note', function (): void {
    $doc = LayerDocument::parse('a.env', "# == Mail ==\n# the host\nHOST=smtp\n");

    expect($doc->note($doc->groups()[1]))->toBeNull()
        ->and($doc->entry('HOST')->description())->toBe('the host');
});

it('keeps the preamble on top and does not read it as a description', function (): void {
    $doc = LayerDocument::parse('a.env', "# Production settings\n# owner: ops\n\nTOP=1\n");

    expect($doc->preamble())->toBe([0, 1])
        ->and($doc->entry('TOP')->description())->toBeNull()
        ->and($doc->lines()[0]->role)->toBe('preamble');
});

it('starts the description after the last commented candidate and keeps the candidate out of notes and descriptions', function (): void {
    $doc = LayerDocument::parse('a.env', "# == A ==\n# OLD=1\n\n# OTHER=2\n# the description\nKEY=1\n");

    expect($doc->entry('KEY')->description())->toBe('the description')
        ->and(array_map(static fn ($e): string => $e->name, $doc->commentedCandidates()))->toBe(['OTHER'])
        ->and($doc->groups()[1]->blocks[0]->free)->toBe([[3]])
        ->and($doc->note($doc->groups()[1]))->toBe('OLD=1');
});

it('gives a disabled definition its slot and description and counts it in the structure', function (): void {
    $doc = LayerDocument::parse('a.env', "# == A ==\n# the port\n#~ PORT=8080 # why\nHOST=x\n");
    $block = $doc->groups()[1]->blocks[0];

    expect($block->key)->toBe('PORT')
        ->and($block->active)->toBeFalse()
        ->and($doc->description($block))->toBe('the port')
        ->and($doc->inlineNote($block))->toBe('why')
        ->and($doc->disabledEntries()[0]->description())->toBe('the port')
        ->and($doc->structureReason())->toBeNull();
});

it('reads CRLF files and files without a trailing newline', function (): void {
    $crlf = LayerDocument::parse('a.env', "# == A ==\r\n# note\r\n\r\n# desc\r\nKEY=1 # n\r\n");
    $bare = LayerDocument::parse('a.env', "# == A ==\n# desc\nKEY=1");

    expect($crlf->note($crlf->groups()[1]))->toBe('note')
        ->and($crlf->entry('KEY')->description())->toBe('desc')
        ->and($crlf->entry('KEY')->note())->toBe('n')
        ->and($crlf->lineEnding())->toBe("\r\n")
        ->and($bare->entry('KEY')->description())->toBe('desc')
        ->and($bare->content())->toBe("# == A ==\n# desc\nKEY=1");
});

it('makes the structure read-only for duplicates, subsections without a section and the reserved name', function (): void {
    $duplicate = LayerDocument::parse('a.env', "A=1\nA=2\n");
    $orphan = LayerDocument::parse('a.env', "# -- Sub --\nA=1\n");
    $reserved = LayerDocument::parse('a.env', "# == Unassigned ==\nA=1\n");
    $twice = LayerDocument::parse('a.env', "# == A ==\n# -- S --\nX=1\n# -- S --\nY=1\n");
    $both = LayerDocument::parse('a.env', "A=1\n#~ A=2\n");

    expect($duplicate->structureReason())->toContain('A is defined more than once')
        ->and($duplicate->editable())->toBeTrue() // values stay editable as before
        ->and($duplicate->entries())->toHaveCount(2)
        ->and($orphan->structureReason())->toContain('before the first section')
        ->and($reserved->structureReason())->toContain('reserved')
        ->and($twice->structureReason())->toContain('subsection "S" appears more than once')
        ->and($both->structureReason())->toContain('both defined and disabled');
});

it('makes the structure read-only for a multi-line value and keeps the display', function (): void {
    $doc = LayerDocument::parse('a.env', "# == A ==\nKEY=\"one\ntwo\"\n");

    expect($doc->structureReason())->toBe('a value spans several lines')
        ->and($doc->reason())->toBe('a value spans several lines')
        ->and($doc->groups()[1]->blocks)->toHaveCount(1);
});

it('keeps the values of multi-line entries out of the line model of the structure', function (): void {
    $doc = LayerDocument::parse('a.env', "# == A ==\nKEY=\"one\n# not a comment\ntwo\"\nOTHER=1\n");

    expect(array_map(static fn ($b): string => $b->key, $doc->groups()[1]->blocks))->toBe(['KEY', 'OTHER'])
        ->and($doc->lines()[2]->kind)->toBe(LineKind::Other)
        ->and($doc->entry('OTHER')->section)->toBe('A');
});

it('keeps a quoted value with a hash inside and reads the layer note after it', function (): void {
    $doc = LayerDocument::parse('a.env', "KEY=\"a # b\" # note\n");

    expect($doc->entry('KEY')->value)->toBe('a # b')
        ->and($doc->entry('KEY')->note())->toBe('note');
});

it('keeps the legacy comment() and sections() behaviour for the CLI', function (): void {
    $doc = LayerDocument::parse('a.env', "# == A ==\n# above\nKEY=1 # inline\n");

    expect($doc->entry('KEY')->comment())->toBe("above\ninline")
        ->and($doc->entry('KEY')->commentStyle())->toBe('mixed')
        ->and($doc->sections())->toBe(['A']);
});

it('rejects compact subsection look-alikes and commented variables in comment texts', function (): void {
    expect(fn () => CommentText::prepare("ok\n-- Sub --"))->toThrow(VaultException::class, 'subsection header')
        ->and(fn () => CommentText::description('KEY=value'))->toThrow(VaultException::class, 'commented-out variable')
        ->and(CommentText::description('Set KEY=value to enable'))->toBe('Set KEY=value to enable')
        ->and(CommentText::note("a\n\nb"))->toBe("a\n\nb")
        ->and(fn () => CommentText::note(str_repeat("x\n", 21)))->toThrow(VaultException::class, 'at most 20 lines')
        ->and(fn () => CommentText::note(str_repeat('x', 501)))->toThrow(VaultException::class, 'at most 500')
        ->and(CommentText::note('  '))->toBeNull();
});

it('accepts a note on sections and groups and multi-line descriptions in a layout', function (): void {
    $layout = Layout::parse(['version' => 1, 'sections' => [
        ['name' => 'A', 'note' => "Line one\n\n**two**", 'items' => [
            ['key' => 'K', 'description' => "a\nb"],
            ['group' => 'G', 'note' => 'group note', 'items' => []],
        ]],
    ]]);

    expect($layout->reason)->toBeNull()
        ->and($layout->document['sections'][0]['note'])->toBe("Line one\n\n**two**")
        ->and($layout->document['sections'][0]['items'][1]['note'])->toBe('group note')
        ->and($layout->document['sections'][0]['items'][0]['description'])->toBe("a\nb")
        ->and(Layout::parse(['version' => 1, 'sections' => [['name' => 'A', 'items' => [], 'color' => 'red']]])->reason)->toBe('Layout contains unknown fields.')
        ->and(fn () => Layout::parse(['version' => 1, 'sections' => [['name' => 'A', 'note' => str_repeat('x', 501), 'items' => []]]]))->toThrow(VaultException::class)
        ->and(fn () => Layout::parse(['version' => 1, 'sections' => [['name' => 'A', 'items' => [['key' => 'K', 'description' => str_repeat("x\n", 25)]]]]]))->toThrow(VaultException::class);
});

it('splits adjacent banners: 5+3, 3+3, 5+5 and with blank lines in between', function (string $content, array $headers): void {
    $doc = LayerDocument::parse('a.env', $content."KEY=1\n");

    expect(header_names($doc))->toBe($headers)
        ->and($doc->entry('KEY')->description())->toBeNull()
        ->and($doc->structureReason() === null)->toBe(! str_starts_with($headers[0], '|')); // a leading subsection is read-only
})->with([
    '5+3' => [section_banner('One').subsection_banner('Two'), ['One|', 'One|Two']],
    '3+3' => [subsection_banner('One').subsection_banner('Two'), ['|One', '|Two']],
    '5+5' => [section_banner('One').section_banner('Two'), ['One|', 'Two|']],
    '5+blank+3' => [section_banner('One')."\n".subsection_banner('Two'), ['One|', 'One|Two']],
    'user style, three blank lines' => [section_banner('One')."\n\n\n".subsection_banner('Two'), ['One|', 'One|Two']],
    '3+5' => [subsection_banner('One').section_banner('Two'), ['|One', 'Two|']],
]);

it('never reads banner-like lines as a description or a note', function (): void {
    $doc = LayerDocument::parse('a.env', "# == A ==\n".FULL."\n# real\nKEY=1\n\n# == B ==\n".FULL."\n# ####\n\nK2=1\n");

    expect($doc->entry('KEY')->description())->toBe('real')
        ->and($doc->note($doc->groups()[2]))->toBeNull()
        ->and($doc->entry('K2')->description())->toBeNull()
        ->and(fn () => CommentText::description('####'))->toThrow(VaultException::class, 'banner')
        ->and(fn () => CommentText::note("ok\n### Title ###"))->toThrow(VaultException::class, 'banner')
        ->and(fn () => CommentText::note('#####'))->toThrow(VaultException::class, 'banner');
});

it('reserves the name Unassigned only for a top-level section, as Layout::parse() does', function (): void {
    $sub = LayerDocument::parse('a.env', "# == Mail ==\n# -- Unassigned --\nA=1\n");
    $heading = LayerDocument::parse('a.env', "# == Mail ==\nB=1\n\n".str_repeat('#', 60)."\n# Unassigned\n".str_repeat('#', 60)."\n\nA=1\n");

    expect($sub->structureReason())->toBeNull()
        ->and($sub->groups()[2]->subsection)->toBe('Unassigned')
        ->and($heading->structureReason())->toBeNull()
        ->and(LayerDocument::parse('a.env', "# == Unassigned ==\nA=1\n")->structureReason())->toContain('reserved');

    $structure = VaultStructure::fromDocuments(['default.env' => $sub]);

    expect($structure->writable())->toBeTrue()
        ->and($structure->document()['sections'][0]['items'][0]['group'])->toBe('Unassigned');
});
