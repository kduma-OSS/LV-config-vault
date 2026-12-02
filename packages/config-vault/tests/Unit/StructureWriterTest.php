<?php

declare(strict_types=1);

use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Structure\StructureConflict;
use KDuma\ConfigVault\Structure\StructureWriter;
use KDuma\ConfigVault\Structure\VaultStructure;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-writer-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    @rmdir($this->dir);
});

/** @param array<string, string> $files */
function writer_documents(array $files): array
{
    $documents = [];

    foreach ($files as $file => $content) {
        $documents[$file] = LayerDocument::parse($file, $content);
    }

    return $documents;
}

/**
 * Renders every layer for the merged structure of the layers.
 *
 * @param  array<string, string>  $files
 * @return array<string, string>
 */
function writer_render(array $files): array
{
    $documents = writer_documents($files);
    $structure = VaultStructure::fromDocuments($documents);
    $writer = new StructureWriter;
    $out = [];

    foreach ($documents as $file => $document) {
        $out[$file] = $writer->render($document, $structure->document(), $structure->descriptions());
    }

    return $out;
}

function writer_banner(string $title, bool $section): string
{
    return (new StructureWriter)->banner($title, $section) === [] ? '' : implode("\n", (new StructureWriter)->banner($title, $section))."\n";
}

const CANONICAL = "# Preamble of the file\n\nFREE=1\n\n\n"
    ."############################################################\n"
    ."############################################################\n"
    ."######################### Storage ##########################\n"
    ."############################################################\n"
    ."############################################################\n"
    ."# Note in **Markdown**\n#\n# - item\n\n"
    ."# Where files go\n# (second line)\n"
    ."DRIVER=s3 # layer note\n"
    ."KEY=\"a # b\"\n"
    ."\n"
    ."############################################################\n"
    ."########################## Images ##########################\n"
    ."############################################################\n"
    ."# Service host\n"
    ."HOST=media.example.test\n"
    ."#~ PORT=8080\n";

it('renders banners 60 characters wide with the title centred, two blank lines before a section and one before a subsection', function (): void {
    $writer = new StructureWriter;

    expect($writer->banner('Storage', true))->toBe([
        str_repeat('#', 60), str_repeat('#', 60), '######################### Storage ##########################', str_repeat('#', 60), str_repeat('#', 60),
    ])
        ->and($writer->banner('Images', false)[1])->toBe('########################## Images ##########################')
        ->and(array_map(mb_strlen(...), $writer->banner('Dziennik Zdarzeń', false)))->toBe([60, 60, 60])
        ->and($writer->banner(str_repeat('n', 70), false)[1])->toBe('### '.str_repeat('n', 70).' ###');
});

it('leaves a canonical file byte for byte as it is', function (): void {
    $out = writer_render(['default.env' => CANONICAL, 'production.env' => CANONICAL]);

    expect($out['default.env'])->toBe(CANONICAL)
        ->and($out['production.env'])->toBe(CANONICAL);
});

it('is idempotent and keeps entry lines verbatim, an encrypted value and quoted values with a hash included', function (): void {
    $secret = 'vault:v1:abcdef01:12345678:'.base64_encode(random_bytes(24));
    $lines = ["TOKEN=$secret #vault note", 'QUOTED="a # b # c"', "SINGLE='x #y' # z", 'export  EXPORTED = spaced   ', 'PLAIN=1'];
    $files = ['default.env' => "# == S ==\n# d\n".implode("\n# d\n", $lines)."\n", 'production.env' => "PLAIN=2\nTOKEN=$secret\n"];
    $first = writer_render($files);
    $second = writer_render($first);

    expect($second)->toBe($first);

    foreach ($lines as $line) {
        expect($first['default.env'])->toContain($line."\n");
    }
    expect($first['production.env'])->toContain("TOKEN=$secret\n");
});

it('migrates the legacy inline descriptions of a banner file, normalises the banners and renders idempotently', function (): void {
    $wide = str_repeat('#', 80);
    $title = static fn (string $name): string => str_pad(' '.$name.' ', 80, '#', STR_PAD_BOTH);
    $legacy = "\n\n\n$wide\n$wide\n".$title('Ustawienia Diagnostyczne')."\n$wide\n$wide\n\n\n\n"
        ."$wide\n".$title('Dziennik Zdarzen')."\n$wide\n"
        ."LOG_CHANNEL=\"stack\" #Glowny kanal logowania\nLOG_LEVEL=debug #Poziom szczegolowosci\n\n\n\n"
        ."$wide\n".$title('Poczta')."\n$wide\n"
        ."MAIL_HOST=smtp.example.test #Serwer poczty\nMAIL_USER=bot # tylko tu\n";
    $production = "LOG_CHANNEL=daily #Glowny kanal logowania\nMAIL_USER=robot #inny opis\n";
    $structure = VaultStructure::fromDocuments(writer_documents(['default.env' => $legacy, 'production.env' => $production]));

    expect(array_keys(flat_sections($structure)))->toBe(['Ustawienia Diagnostyczne'])
        ->and($structure->descriptions())->toBe(['LOG_CHANNEL' => 'Glowny kanal logowania', 'LOG_LEVEL' => 'Poziom szczegolowosci', 'MAIL_HOST' => 'Serwer poczty'])
        ->and($structure->drift())->toContain('LOG_CHANNEL: description is stored inline', 'MAIL_HOST: description is stored inline');

    $out = writer_render(['default.env' => $legacy, 'production.env' => $production]);

    expect($out['default.env'])->toBe(
        writer_banner('Ustawienia Diagnostyczne', true)."\n"
        .writer_banner('Dziennik Zdarzen', false)
        ."# Glowny kanal logowania\nLOG_CHANNEL=\"stack\"\n# Poziom szczegolowosci\nLOG_LEVEL=debug\n\n"
        .writer_banner('Poczta', false)
        ."# Serwer poczty\nMAIL_HOST=smtp.example.test\nMAIL_USER=bot # tylko tu\n"
    )
        ->and($out['production.env'])->toBe(
            writer_banner('Ustawienia Diagnostyczne', true)."\n"
            .writer_banner('Dziennik Zdarzen', false)
            ."# Glowny kanal logowania\nLOG_CHANNEL=daily\n\n"
            .writer_banner('Poczta', false)
            ."MAIL_USER=robot #inny opis\n"
        )
        ->and(writer_render($out))->toBe($out)
        ->and(VaultStructure::fromDocuments(writer_documents($out))->drift())->toBe([]);
});

function flat_sections(VaultStructure $structure): array
{
    return array_column($structure->document()['sections'], 'items', 'name');
}

it('writes every group, empty ones included, to default.env only', function (): void {
    $document = ['version' => 1, 'sections' => [
        ['name' => 'A', 'note' => 'note a', 'items' => [['key' => 'K', 'description' => 'desc'], ['group' => 'Empty', 'items' => []]]],
        ['name' => 'B', 'items' => []],
    ]];
    $writer = new StructureWriter;
    $default = $writer->render(LayerDocument::parse('default.env', "K=1\n"), $document);
    $other = $writer->render(LayerDocument::parse('production.env', "K=2\n"), $document);

    expect($default)->toBe(
        writer_banner('A', true)."# note a\n\n# desc\nK=1\n\n".writer_banner('Empty', false)."\n\n".writer_banner('B', true)
    )
        ->and($other)->toBe(writer_banner('A', true)."# note a\n\n# desc\nK=2\n");
});

it('keeps a free comment with the entry it was above, or at the end of its group, and the preamble on top', function (): void {
    $file = "# Preamble\n\n# == A ==\n\n# remark about B\n\nB=1\n# OLD=9\nA=1\n# trailing remark\n\n# == C ==\nC=1\n";
    $document = ['version' => 1, 'sections' => [
        ['name' => 'A', 'items' => [['key' => 'A'], ['key' => 'B']]],
        ['name' => 'C', 'items' => [['key' => 'C']]],
    ]];
    $out = (new StructureWriter)->render(LayerDocument::parse('production.env', $file), $document);

    expect($out)->toBe("# Preamble\n\n\n".writer_banner('A', true)."\n# OLD=9\nA=1\n# remark about B\n\nB=1\n# trailing remark\n\n\n".writer_banner('C', true)."C=1\n");
});

it('refuses to drop a group that still has comments of its own', function (): void {
    $document = ['version' => 1, 'sections' => [['name' => 'A', 'items' => [['key' => 'K']]]]];

    expect(fn () => (new StructureWriter)->render(LayerDocument::parse('production.env', "# == Gone ==\n\n# keep me\n\n# == A ==\nK=1\n"), $document))
        ->toThrow(VaultException::class, 'cannot be removed')
        ->and((new StructureWriter)->render(LayerDocument::parse('production.env', "# == Gone ==\n# a note\n\n# == A ==\nK=1\n"), $document))
        ->toBe(writer_banner('A', true)."K=1\n");
});

it('keeps the layer note of a key when the description changes', function (): void {
    $document = ['version' => 1, 'sections' => [['name' => 'A', 'items' => [['key' => 'K', 'description' => 'new']]]]];
    $out = (new StructureWriter)->render(LayerDocument::parse('production.env', "# == A ==\n# old\nK=1 # mine\n"), $document, ['K' => 'old']);

    expect($out)->toBe(writer_banner('A', true)."# new\nK=1 # mine\n");
});

it('moves a differing single-line comment to the layer note and refuses other differing comments naming key and file', function (): void {
    $document = ['version' => 1, 'sections' => [['name' => 'A', 'items' => [['key' => 'K', 'description' => 'shared']]]]];
    $writer = new StructureWriter;

    expect($writer->render(LayerDocument::parse('production.env', "# == A ==\n# only here\nK=1\n"), $document, ['K' => 'shared']))
        ->toBe(writer_banner('A', true)."# shared\nK=1 # only here\n");

    foreach (["# == A ==\n# line one\n# line two\nK=1\n", "# == A ==\n# only here\nK=1 # taken\n"] as $content) {
        try {
            $writer->render(LayerDocument::parse('production.env', $content), $document, ['K' => 'shared']);
            $this->fail('expected a conflict');
        } catch (StructureConflict $e) {
            expect($e->key)->toBe('K')->and($e->layerFile)->toBe('production.env')->and($e->getMessage())->toContain('K')->toContain('production.env');
        }
    }
});

it('refuses a layer whose structure is read-only and a key that the document does not know', function (): void {
    $document = ['version' => 1, 'sections' => [['name' => 'A', 'items' => [['key' => 'K']]]]];
    $writer = new StructureWriter;

    expect(fn () => $writer->render(LayerDocument::parse('production.env', "K=1\nK=2\n"), $document))->toThrow(VaultException::class, 'read-only')
        ->and(fn () => $writer->render(LayerDocument::parse('production.env', "K=\"a\nb\"\n"), $document))->toThrow(VaultException::class, 'read-only')
        ->and(fn () => $writer->render(LayerDocument::parse('production.env', "K=1\nOTHER=2\n"), $document))->toThrow(VaultException::class, 'OTHER is not part of the structure')
        ->and(fn () => $writer->render(LayerDocument::parse('production.env', "K=1\n"), ['version' => 1, 'sections' => [['name' => 'A', 'color' => 1, 'items' => []]]]))->toThrow(VaultException::class, 'invalid');
});

it('moves keys between groups and reorders them without touching the entry lines', function (): void {
    $document = ['version' => 1, 'sections' => [
        ['name' => 'B', 'items' => [['key' => 'Y', 'description' => 'why'], ['key' => 'X']]],
        ['name' => 'A', 'items' => [['key' => 'Z'], ['group' => 'S', 'note' => "n1\n\nn2", 'items' => [['key' => 'W']]]]],
    ]];
    $out = (new StructureWriter)->render(LayerDocument::parse('production.env', "# == A ==\nX=1 # keep\nY='two words'\nZ=3\nW=4\n"), $document);

    expect($out)->toBe(
        writer_banner('B', true)."# why\nY='two words'\nX=1 # keep\n\n\n".writer_banner('A', true)."Z=3\n\n".writer_banner('S', false)."# n1\n#\n# n2\n\nW=4\n"
    );
});

it('keeps the line endings of every line and uses the ending of the file for new lines', function (): void {
    $document = ['version' => 1, 'sections' => [['name' => 'A', 'note' => 'n', 'items' => [['key' => 'K', 'description' => 'd'], ['key' => 'L']]]]];
    $out = (new StructureWriter)->render(LayerDocument::parse('production.env', "L=1\r\nK=2 # x\r\n"), $document);
    $bare = (new StructureWriter)->render(LayerDocument::parse('production.env', "K=2\nL=1"), $document);

    expect($out)->toContain("# n\r\n\r\n# d\r\nK=2 # x\r\n")
        ->and($out)->toContain("L=1\r\n")
        ->and(str_replace("\r\n", '', $out))->not->toContain("\n")
        ->and($bare)->toEndWith("# d\nK=2\nL=1");
});

it('does not lose any non-structural line over the fixtures', function (string $content): void {
    $out = writer_render(['default.env' => $content, 'production.env' => $content]);
    $lines = static function (string $text): array {
        $kept = array_filter(preg_split('/\r\n|\n|\r/', $text) ?: [], static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#####') && preg_match('/^# ?(==|--) /', $line) !== 1);
        sort($kept);

        return array_values($kept);
    };

    foreach ($out as $rendered) {
        // every non-blank, non-header line of the input is still there (descriptions and notes stay too: they are rewritten verbatim)
        expect($lines($rendered))->toBe($lines($content));
    }
    expect(writer_render($out))->toBe($out);
})->with([
    'canonical' => [CANONICAL],
    'compact markers' => ["# == A ==\n# note\n\n# d\nA=1\n# -- S --\n# sub note\n\nB=2\n# trailing\n"],
    'candidates' => ["# == A ==\n# OLD=1\n# desc\nA=1\n\n# remark\n\n# NEW=2\nB=2\n"],
    'disabled' => ["# == A ==\n# why\n#~ A=1 # c\nB=2\n"],
    'crlf' => ["# == A ==\r\n# note\r\n\r\n# d\r\nA=1\r\nB=\"x # y\"\r\n"],
    'no trailing newline' => ["# == A ==\n# d\nA=1\nB=2"],
    'unassigned only' => ["# top\n\nA=1\n# rem\nB=2\n"],
    'preamble only' => ["# only a comment\n"],
    'dash look-alikes' => ["# -----\n# =====\nA=1\n"],
]);

it('renders and writes every layer of a vault, creating default.env, and stays stable', function (): void {
    file_put_contents($this->dir.'/production.env', "# == A ==\nK=1 #desc\n");
    file_put_contents($this->dir.'/production.web.env', "K=2\n");
    $vault = new Vault($this->dir);
    $writer = new StructureWriter;
    $document = $vault->structure()->document();

    $changed = $writer->write($vault, $document);

    expect($changed)->toHaveCount(3)
        ->and(file_get_contents($this->dir.'/default.env'))->toBe(writer_banner('A', true))
        ->and(file_get_contents($this->dir.'/production.env'))->toBe(writer_banner('A', true)."# desc\nK=1\n")
        ->and(file_get_contents($this->dir.'/production.web.env'))->toBe(writer_banner('A', true)."# desc\nK=2\n")
        ->and($writer->write($vault, $vault->structure()->document()))->toBe([])
        ->and($vault->structure()->drift())->toBe([]);
});

it('refuses to write a vault with a read-only layer and leaves every file as it was', function (): void {
    file_put_contents($this->dir.'/default.env', "A=1\n");
    file_put_contents($this->dir.'/production.env', "A=1\nA=2\n");
    $vault = new Vault($this->dir);

    expect(fn () => (new StructureWriter)->write($vault, $vault->structure()->document()))->toThrow(VaultException::class, 'read-only')
        ->and(file_get_contents($this->dir.'/default.env'))->toBe("A=1\n");
});

it('imports a legacy vault whose banners touch each other (section banner directly followed by a subsection banner)', function (): void {
    $wide = str_repeat('#', 60);
    $default = "APP_NAME=\"Demo\"\n\n\n\n$wide\n$wide\n############### Ustawienia Diagnostyczne ###################\n$wide\n$wide\n\n\n\n$wide\n################## Dziennik Zdarzeń ########################\n$wide\nLOG_CHANNEL=\"stack\" #Główny kanał logowania\nLOG_LEVEL=debug #Poziom logowania\n";
    $production = "$wide\n$wide\n############### Ustawienia Diagnostyczne ###################\n$wide\n$wide\n$wide\n################## Dziennik Zdarzeń ########################\n$wide\nLOG_LEVEL=error #Poziom logowania\n";
    $structure = VaultStructure::fromDocuments(writer_documents(['default.env' => $default, 'production.env' => $production]));
    $sections = array_column($structure->document()['sections'], 'items', 'name');

    expect(array_keys($sections))->toBe(['Unassigned', 'Ustawienia Diagnostyczne'])
        ->and($sections['Ustawienia Diagnostyczne'][0]['group'])->toBe('Dziennik Zdarzeń')
        ->and(array_column($sections['Ustawienia Diagnostyczne'][0]['items'], 'description', 'key'))->toBe(['LOG_CHANNEL' => 'Główny kanał logowania', 'LOG_LEVEL' => 'Poziom logowania'])
        ->and($structure->drift())->toBe(['LOG_CHANNEL: description is stored inline', 'LOG_LEVEL: description is stored inline']);

    $out = writer_render(['default.env' => $default, 'production.env' => $production]);

    expect($out['production.env'])->toBe(
        writer_banner('Ustawienia Diagnostyczne', true)."\n".writer_banner('Dziennik Zdarzeń', false)."# Poziom logowania\nLOG_LEVEL=error\n"
    )
        ->and($out['default.env'])->toContain("# Główny kanał logowania\nLOG_CHANNEL=\"stack\"\n# Poziom logowania\nLOG_LEVEL=debug\n")
        ->and($out['default.env'])->not->toContain('# ###')
        ->and(writer_render($out))->toBe($out)
        ->and(VaultStructure::fromDocuments(writer_documents($out))->drift())->toBe([]);
});
