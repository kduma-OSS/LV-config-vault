<?php

declare(strict_types=1);

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Layer\AddSection;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\Position;
use KDuma\ConfigVault\Layer\RemoveKey;
use KDuma\ConfigVault\Layer\RemoveSection;
use KDuma\ConfigVault\Layer\SetValue;
use KDuma\ConfigVault\Layer\ValueMode;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;
use KDuma\ConfigVault\VaultLoader;
use KDuma\ConfigVault\VaultWriter;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-edit-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->file = $this->dir.'/production.env';
    $this->editor = new VaultFileEditor;
    $this->render = function (string $content, array $edits) {
        file_put_contents($this->file, $content);

        return $this->editor->renderEdits($this->file, $edits);
    };
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    @rmdir($this->dir);
});

const SECTIONED = "TOP=1\n\n# == Mail ==\n# host\nMAIL_HOST=a\nMAIL_PORT=25\n\n# == Empty ==\n\n# == App ==\nAPP=x\n";

it('replaces an existing key in place, drops duplicates and ignores the position', function (): void {
    $out = ($this->render)("# c\nexport A=1\nB=2\nA=3\n", [new SetValue('A', 'new value', position: Position::start())]);

    expect($out)->toBe("# c\nexport A=\"new value\"\nB=2\n");
});

it('keeps CRLF files CRLF, also for inserted lines', function (): void {
    $out = ($this->render)("A=1\r\nB=2\r\n", [
        new SetValue('C', '3'),
        new SetValue('D', '4', position: Position::start()),
        new AddSection('Sec'),
    ]);

    expect($out)->toBe("D=4\r\nA=1\r\nB=2\r\nC=3\r\n\r\n# == Sec ==\r\n")
        ->and(preg_match_all('/(?<!\r)\n/', $out))->toBe(0);
});

it('adds the missing final line ending before appending', function (): void {
    expect(($this->render)('A=1', [new SetValue('B', '2')]))->toBe("A=1\nB=2\n");
});

it('inserts into an empty file', function (): void {
    expect(($this->render)('', [new SetValue('A', '1', position: Position::start())]))->toBe("A=1\n");
    expect($this->editor->renderEdits($this->dir.'/missing.env', [new SetValue('A', '1')]))->toBe("A=1\n")
        ->and(is_file($this->dir.'/missing.env'))->toBeFalse();
});

it('inserts at the start before the first entry with its comments or the first section', function (): void {
    expect(($this->render)("# about a\nA=1\n", [new SetValue('N', '0', position: Position::start())]))->toBe("N=0\n# about a\nA=1\n")
        ->and(($this->render)("# file header\n\n# about a\nA=1\n", [new SetValue('N', '0', position: Position::start())]))->toBe("# file header\n\nN=0\n# about a\nA=1\n")
        ->and(($this->render)("# == S ==\nA=1\n", [new SetValue('N', '0', position: Position::start())]))->toBe("N=0\n\n# == S ==\nA=1\n");
});

it('inserts at the end, in the last section', function (): void {
    $out = ($this->render)(SECTIONED, [new SetValue('LAST', '1')]);
    $entries = LayerDocument::parse('x', $out)->entries();

    expect($out)->toBe(SECTIONED."LAST=1\n")
        ->and($entries[array_key_last($entries)]->section)->toBe('App');
});

it('inserts into a section after its last entry and right after the header of an empty one', function (): void {
    $out = ($this->render)(SECTIONED, [
        new SetValue('MAIL_USER', 'u', position: Position::inSection('Mail')),
        new SetValue('E', '1', position: Position::inSection('Empty')),
    ]);
    $sections = array_column(array_map(static fn ($e): array => ['n' => $e->name, 's' => $e->section], LayerDocument::parse('x', $out)->entries()), 's', 'n');

    expect($out)->toBe("TOP=1\n\n# == Mail ==\n# host\nMAIL_HOST=a\nMAIL_PORT=25\nMAIL_USER=u\n\n# == Empty ==\nE=1\n\n# == App ==\nAPP=x\n")
        ->and($sections['MAIL_USER'])->toBe('Mail')
        ->and($sections['E'])->toBe('Empty');
});

it('inserts after a key', function (): void {
    $out = ($this->render)(SECTIONED, [new SetValue('NEXT', '1', position: Position::after('MAIL_HOST'))]);

    expect($out)->toContain("MAIL_HOST=a\nNEXT=1\nMAIL_PORT=25\n")
        ->and(LayerDocument::parse('x', $out)->entries()[2]->section)->toBe('Mail');
});

it('refuses unknown sections and keys in positions', function (): void {
    expect(fn () => ($this->render)(SECTIONED, [new SetValue('N', '1', position: Position::inSection('Nope'))]))->toThrow(VaultException::class, 'Nope')
        ->and(fn () => ($this->render)(SECTIONED, [new SetValue('N', '1', position: Position::after('NOPE'))]))->toThrow(VaultException::class, 'NOPE')
        ->and(fn () => ($this->render)("A=1\n", [new SetValue('bad key', '1')]))->toThrow(VaultException::class)
        ->and(fn () => ($this->render)("A=1\n", [new SetValue('N', '1', position: Position::after('bad key'))]))->toThrow(VaultException::class);
});

it('removes keys and keeps their comments', function (): void {
    $out = ($this->render)("# about a\nA=1\nB=2\nexport A=3\n", [new RemoveKey('A')]);

    expect($out)->toBe("# about a\nB=2\n")
        ->and(fn () => ($this->render)("A=1\n", [new RemoveKey('B')]))->toThrow(VaultException::class, 'B');
});

it('adds sections at the end and before another section', function (): void {
    expect(($this->render)("A=1\n", [new AddSection(' New ')]))->toBe("A=1\n\n# == New ==\n")
        ->and(($this->render)("A=1\n\n", [new AddSection('New')]))->toBe("A=1\n\n# == New ==\n")
        ->and(($this->render)('', [new AddSection('New')]))->toBe("# == New ==\n")
        ->and(($this->render)(SECTIONED, [new AddSection('First', before: 'Mail')]))->toStartWith("TOP=1\n\n# == First ==\n\n# == Mail ==\n");

    $doc = LayerDocument::parse('x', ($this->render)(SECTIONED, [new AddSection('Between', before: 'App')]));

    expect($doc->sections())->toBe(['Mail', 'Empty', 'Between', 'App'])
        ->and($doc->entries()[array_key_last($doc->entries())]->section)->toBe('App');
});

it('refuses bad, duplicate and unknown sections', function (): void {
    expect(fn () => ($this->render)(SECTIONED, [new AddSection('Mail')]))->toThrow(VaultException::class, 'already exists')
        ->and(fn () => ($this->render)(SECTIONED, [new AddSection('x', before: 'Nope')]))->toThrow(VaultException::class, 'Nope')
        ->and(fn () => ($this->render)(SECTIONED, [new AddSection('')]))->toThrow(VaultException::class)
        ->and(fn () => ($this->render)(SECTIONED, [new AddSection("a\nb")]))->toThrow(VaultException::class)
        ->and(fn () => ($this->render)(SECTIONED, [new AddSection('a == b')]))->toThrow(VaultException::class);
});

it('removes empty sections with the blank line above, and refuses non-empty or unknown ones', function (): void {
    expect(($this->render)(SECTIONED, [new RemoveSection('Empty')]))->toBe("TOP=1\n\n# == Mail ==\n# host\nMAIL_HOST=a\nMAIL_PORT=25\n\n# == App ==\nAPP=x\n")
        ->and(($this->render)("# == E ==\n\n# == F ==\nA=1\n", [new RemoveSection('E')]))->toBe("\n# == F ==\nA=1\n")
        ->and(($this->render)("A=1\n\n# == E ==\n", [new RemoveSection('E')]))->toBe("A=1\n")
        ->and(fn () => ($this->render)(SECTIONED, [new RemoveSection('Mail')]))->toThrow(VaultException::class, 'entries')
        ->and(fn () => ($this->render)(SECTIONED, [new RemoveSection('Nope')]))->toThrow(VaultException::class, 'Nope');
});

it('applies edits in order', function (): void {
    $out = ($this->render)("A=1\n", [
        new AddSection('S'),
        new SetValue('B', '2', position: Position::inSection('S')),
        new RemoveKey('A'),
        new SetValue('C', '3', position: Position::after('B')),
    ]);

    expect($out)->toBe("\n# == S ==\nB=2\nC=3\n");
});

it('writes the edits atomically with apply and does not touch the file on failure', function (): void {
    file_put_contents($this->file, "A=1\n");
    $this->editor->apply($this->file, [new SetValue('B', '2')]);

    expect(file_get_contents($this->file))->toBe("A=1\nB=2\n")
        ->and(fn () => $this->editor->apply($this->file, [new SetValue('C', '3'), new RemoveKey('NOPE')]))->toThrow(VaultException::class)
        ->and(file_get_contents($this->file))->toBe("A=1\nB=2\n");
});

it('refuses edits of a multi-line file while set() keeps working', function (): void {
    $content = "A=\"one\ntwo\"\nB=1\n";
    file_put_contents($this->file, $content);

    expect(fn () => $this->editor->renderEdits($this->file, [new SetValue('C', '1')]))->toThrow(VaultException::class, 'several lines')
        ->and(fn () => $this->editor->apply($this->file, [new RemoveKey('B')]))->toThrow(VaultException::class, 'production.env')
        ->and(file_get_contents($this->file))->toBe($content);

    $this->editor->set($this->file, 'B', '2');

    expect(file_get_contents($this->file))->toBe("A=\"one\ntwo\"\nB=2\n");
});

it('validates ciphertext values', function (): void {
    $pair = KeyPair::generate();
    $sealed = KeyPair::seal('production', 'S', 'x', $pair->publicKey());

    expect(($this->render)("A=1\n", [new SetValue('S', $sealed, ValueMode::Ciphertext)]))->toBe("A=1\nS=$sealed\n")
        ->and(($this->render)("S=old\n", [new SetValue('S', $sealed, ValueMode::Ciphertext)]))->toBe("S=$sealed\n");

    try {
        ($this->render)("A=1\n", [new SetValue('S', 'plain-secret-text', ValueMode::Ciphertext)]);
        $this->fail('expected an exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain('plain-secret-text');
    }
});

it('formats expressions without escaping the dollar and refuses what cannot round trip', function (): void {
    $editor = new VaultFileEditor;

    expect($editor->formatExpression('${A}/x/${B}'))->toBe('"${A}/x/${B}"')
        ->and($editor->formatExpression('say "hi"'))->toBe('"say \"hi\""')
        ->and($editor->formatExpression("a\tb\\"))->toBe('"a\tb\\\\"')
        ->and($editor->format('${A}'))->toBe('"\${A}"');

    foreach (["a\nb", "a\rb", 'vault:v1:x'] as $bad) {
        try {
            $editor->formatExpression($bad);
            $this->fail('expected an exception');
        } catch (VaultException $e) {
            expect($e->getMessage())->not->toContain($bad);
        }
    }
});

it('loads expressions interpolated and literals as they are', function (string $value, string $expectedExpression, string $expectedLiteral): void {
    file_put_contents($this->file, "A=hello\nB=world\n");
    $this->editor->apply($this->file, [
        new SetValue('EXPR', $value, ValueMode::Expression),
        new SetValue('LIT', $value),
    ]);

    $entries = LayerDocument::read($this->file)->entries();
    $load = function () {
        $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->immutable()->make();
        (new VaultLoader(new Vault($this->dir), $repository))->load('production', null);

        return $repository;
    };
    $repository = $load();

    expect($repository->get('EXPR'))->toBe($expectedExpression)
        ->and($repository->get('LIT'))->toBe($expectedLiteral)
        ->and($entries[2]->expression)->toBe(str_contains($value, '$'))
        ->and($entries[3]->expression)->toBeFalse()
        ->and($entries[3]->value)->toBe($value);
})->with([
    'one variable' => ['${A}', 'hello', '${A}'],
    'two variables' => ['${A}/x/${B}', 'hello/x/world', '${A}/x/${B}'],
    'literal dollar' => ['pa$$word $A', 'pa$$word $A', 'pa$$word $A'],
    'mixed' => ['$5 for ${A}', '$5 for hello', '$5 for ${A}'],
    'no dollar' => ['plain "quoted"', 'plain "quoted"', 'plain "quoted"'],
]);

it('writes expressions through VaultWriter for plain values only', function (): void {
    file_put_contents($this->file, "A=hello\n");
    $writer = new VaultWriter(new Vault($this->dir));

    $writer->set('production', 'GREETING', '${A} there', true, null, expression: true);

    expect(file_get_contents($this->file))->toBe("A=hello\nGREETING=\"\${A} there\"\n")
        ->and(fn () => $writer->set('production', 'GREETING', '${A}', false, null, expression: true))->toThrow(VaultException::class, 'plain values only')
        ->and(fn () => $writer->prepare('production', 'GREETING', false, null, expression: true))->toThrow(VaultException::class, 'plain values only')
        ->and(fn () => $writer->set('production', 'X', "a\nb", true, null, expression: true))->toThrow(VaultException::class)
        ->and(fn () => $writer->set('production', 'X', 'vault:v1:x', true, null, expression: true))->toThrow(VaultException::class);

    $writer->set('production', 'LIT', '${A}', true, null);

    expect(file_get_contents($this->file))->toContain('LIT="\${A}"');
});

it('keeps indentation, the export prefix and an inline comment when replacing a value', function (): void {
    expect(($this->render)("A=1 # keep me\n", [new SetValue('A', 'x')]))->toBe("A=x # keep me\n")
        ->and(($this->render)("A=\"1\" # keep me\n", [new SetValue('A', 'x')]))->toBe("A=x # keep me\n")
        ->and(($this->render)("A='1'\t# keep me\n", [new SetValue('A', 'two words')]))->toBe("A=\"two words\"\t# keep me\n")
        ->and(($this->render)("  export A=1  # c\nB=2\n", [new SetValue('A', 'x')]))->toBe("  export A=x  # c\nB=2\n")
        ->and(($this->render)("A=\"a # b\"\n", [new SetValue('A', 'x')]))->toBe("A=x\n")
        ->and(($this->render)("A=\"a # b\" # real\n", [new SetValue('A', 'x')]))->toBe("A=x # real\n")
        ->and(($this->render)("A=1 # c\r\nB=2\r\n", [new SetValue('A', 'x')]))->toBe("A=x # c\r\nB=2\r\n")
        ->and(($this->render)('A=1 # c', [new SetValue('A', 'x')]))->toBe('A=x # c');
});

it('refuses a literal value that looks like a ciphertext', function (): void {
    expect(fn () => ($this->render)("A=1\n", [new SetValue('A', 'vault:v1:secretvalue')]))->toThrow(VaultException::class)
        ->and(function (): void {
            try {
                ($this->render)("A=1\n", [new SetValue('A', 'vault:v1:secretvalue')]);
            } catch (VaultException $e) {
                expect($e->getMessage())->not->toContain('secretvalue');
            }
        })->not->toThrow(Throwable::class);
});

it('reports an unrecognised line before a multi-line value', function (): void {
    expect(LayerDocument::parse('x', "A=\nB\n")->reason())->toContain('line 2 is not a comment');
});

it('keeps comments attached to the section header they sit on', function (): void {
    expect(($this->render)("# about\n# == S ==\nA=1\n", [new SetValue('N', 'x', position: Position::start())]))->toBe("N=x\n\n# about\n# == S ==\nA=1\n")
        ->and(($this->render)("TOP=1\n\n# about\n# == S ==\nA=1\n", [new AddSection('N', before: 'S')]))->toBe("TOP=1\n\n# == N ==\n\n# about\n# == S ==\nA=1\n");
});

it('keeps an inline comment glued to the closing quote', function (): void {
    file_put_contents($this->file, "A=\"x\"#c\nB=\"a#b\" # real\nC=x#y\n");

    (new VaultFileEditor)->apply($this->file, [new SetValue('A', 'new v'), new SetValue('B', 'n'), new SetValue('C', 'z')]);

    expect(file_get_contents($this->file))->toBe("A=\"new v\"#c\nB=n # real\nC=z#y\n"); // phpdotenv: an unquoted value ends at "#"
});
