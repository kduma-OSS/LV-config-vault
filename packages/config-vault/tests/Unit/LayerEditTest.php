<?php

declare(strict_types=1);

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Layer\AddSection;
use KDuma\ConfigVault\Layer\ConvertCommentedKey;
use KDuma\ConfigVault\Layer\DisableKey;
use KDuma\ConfigVault\Layer\EnableKey;
use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\Position;
use KDuma\ConfigVault\Layer\RemoveDisabled;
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

use KDuma\ConfigVault\Layer\CommentText;
use KDuma\ConfigVault\Layer\InlineComment;
use KDuma\ConfigVault\Layer\SetComment;

it('splits an inline comment off a line', function (string $line, string $head, ?string $text): void {
    [$before, $suffix] = InlineComment::split($line);

    expect($before)->toBe($head)
        ->and($suffix === null ? null : InlineComment::text($suffix))->toBe($text);
})->with([
    ['A=1   # note', 'A=1', 'note'],
    ['A="x"#c', 'A="x"', 'c'],
    ['export A="a # b" # c', 'export A="a # b"', 'c'],
    ['A=abc#def', 'A=abc', 'def'], // dotenv ends an unquoted value at a "#"
    ['A="abc#def"', 'A="abc#def"', null],
    ['A="a # b"', 'A="a # b"', null],
    ['A=1', 'A=1', null],
]);

it('applies SetComment: every branch of the keep-style rule', function (string $before, ?string $comment, string $after): void {
    expect(($this->render)($before, [new SetComment('A', $comment)]))->toBe($after);
})->with([
    'new single line goes inline' => ["A=1\n", 'note', "A=1 # note\n"],
    'new multi line goes above' => ["A=1\n", "one\ntwo", "# one\n# two\nA=1\n"],
    'blank line in a comment' => ["A=1\n", "one\n\ntwo", "# one\n#\n# two\nA=1\n"],
    'above stays above (single line)' => ["# old\nA=1\n", 'new', "# new\nA=1\n"],
    'above stays above (multi line)' => ["# old\nA=1\n", "a\nb", "# a\n# b\nA=1\n"],
    'inline stays inline' => ["A=\"x\" #old\n", 'new', "A=\"x\" # new\n"],
    'inline becomes lines when multi line' => ["A=1 # old\n", "a\nb", "# a\n# b\nA=1\n"],
    'mixed becomes one inline line' => ["# above\nA=1 # inline\n", 'one', "A=1 # one\n"],
    'mixed becomes lines' => ["# above\nA=1 # inline\n", "a\nb", "# a\n# b\nA=1\n"],
    'removing drops the lines above' => ["# old\n# older\nA=1\nB=2\n", null, "A=1\nB=2\n"],
    'removing drops the inline comment' => ["A=\"x\"  # old\nB=2\n", '', "A=\"x\"\nB=2\n"],
    'removing drops both' => ["# above\nA=1 # inline\n", null, "A=1\n"],
    'a comment elsewhere is left alone' => ["# top\n\n# own\nA=1\n", 'x', "# top\n\n# x\nA=1\n"],
    'export prefix and indentation' => ["  export A=1\n", 'note', "  export A=1 # note\n"],
    'tabs and trailing blanks are normalised' => ["A=1\n", "a\tb  \n", "A=1 # a b\n"],
    'last line without a line ending' => ['A=1', 'note', 'A=1 # note'],
    'multi line on a last line without ending' => ['A=1', "a\nb", "# a\n# b\nA=1"],
]);

it('treats the same comment text as a byte for byte no-op', function (string $content, ?string $comment): void {
    expect(($this->render)($content, [new SetComment('A', $comment)]))->toBe($content);
})->with([
    'glued inline text' => ["A=\"DJPromo.pl\" #Nazwa aplikacji\n", 'Nazwa aplikacji'],
    'lines above' => ["#one\n#   two\nA=1\n", "one\n  two"],
    'mixed' => ["# one\nA=1 #two\n", "one\ntwo"],
    'no comment' => ["A=1\n", null],
    'no comment, empty text' => ["A=1\n", '  '],
    'duplicates are not touched' => ["A=1\n# c\nA=2\n", 'c'],
]);

it('sets a comment on the last of duplicated lines and keeps the effective value', function (): void {
    $out = ($this->render)("A=1\n# c\nA=2\nB=3\n", [new SetComment('A', 'new')]);

    expect($out)->toBe("A=1\n# new\nA=2\nB=3\n");

    $out = ($this->render)("A=1\nA=2 # c\n", [new SetComment('A', null)]);

    expect($out)->toBe("A=1\nA=2\n");
});

it('keeps CRLF files CRLF when a comment is set', function (): void {
    expect(($this->render)("A=1\r\nB=2\r\n", [new SetComment('B', "a\nb"), new SetComment('A', 'x')]))->toBe("A=1 # x\r\n# a\r\n# b\r\nB=2\r\n")
        ->and(($this->render)("# old\r\nA=1\r\n", [new SetComment('A', null)]))->toBe("A=1\r\n");
});

it('leaves the value, also a ciphertext, byte for byte when its comment changes', function (): void {
    $cipher = KeyPair::seal('production', 'A', 'secret', KeyPair::generate()->publicKey());
    $out = ($this->render)("A={$cipher} # old\nB=2\n", [new SetComment('A', 'new')]);

    expect($out)->toBe("A={$cipher} # new\nB=2\n");

    $out = ($this->render)("A={$cipher}\n", [new SetComment('A', "a\nb")]);

    expect($out)->toBe("# a\n# b\nA={$cipher}\n");
});

it('adds a key and its comment in one go, in either order of the file edits', function (): void {
    $out = ($this->render)("# == Sec ==\nA=1\n", [new SetValue('B', 'two words'), new SetComment('B', 'note')]);

    expect($out)->toBe("# == Sec ==\nA=1\nB=\"two words\" # note\n");
});

it('keeps the inline comment when only the value is set', function (): void {
    expect(($this->render)("A=\"x\" #Nazwa aplikacji\n", [new SetValue('A', 'y')]))->toBe("A=y #Nazwa aplikacji\n");
});

it('refuses a comment on an undefined key and on an invalid key name', function (): void {
    expect(fn () => ($this->render)("A=1\n", [new SetComment('B', 'x')]))->toThrow(VaultException::class, 'B is not defined')
        ->and(fn () => ($this->render)("A=1\n", [new SetComment('b b', 'x')]))->toThrow(VaultException::class);
});

it('refuses an invalid comment without repeating it', function (string $comment): void {
    try {
        ($this->render)("A=1\n", [new SetComment('A', $comment)]);
        $this->fail('expected an exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain('TOPSECRET');
    }
})->with([
    'section header' => ["TOPSECRET\n== x =="],
    'section header alone' => ['== TOPSECRET =='],
    'control character' => ["TOPSECRET\x07"],
    'lone carriage return' => ["TOPSECRET\rx"],
    'zero-width space' => ["TOPSECRET\u{200B}x"],
    'bidi override' => ["TOPSECRET\u{202E}x"],
    'BOM' => ["\u{FEFF}TOPSECRET"],
    'line separator' => ["TOPSECRET\u{2028}x"],
    'paragraph separator' => ["TOPSECRET\u{2029}x"],
    'invalid UTF-8' => ["TOPSECRET\xC3\x28"],
    'too many lines' => [str_repeat("TOPSECRET\n", 21)],
    'line too long' => [str_repeat('TOPSECRET', 60)],
    'too long overall' => [implode("\n", array_fill(0, 10, str_repeat('T', 300)))],
]);

it('accepts comments at the limits', function (): void {
    expect(CommentText::prepare(str_repeat('x', 500)))->toBe(str_repeat('x', 500))
        ->and(CommentText::prepare(implode("\n", array_fill(0, 20, 'x'))))->not->toBeNull()
        ->and(CommentText::prepare("  \n\t "))->toBeNull()
        ->and(CommentText::prepare(null))->toBeNull()
        ->and(CommentText::prepare("żółć\r\nnext"))->toBe("żółć\nnext");
});

it('treats a comment that only differs in whitespace as a no-op', function (string $content): void {
    expect(($this->render)($content, [new SetComment('A', 'x')]))->toBe($content);
})->with([
    'extra space after the hash' => ["#   x\nA=1\n"],
    'trailing spaces' => ["# x   \nA=1\n"],
    'inline with extra spaces' => ["A=1 #   x\n"],
]);

it('does not write anything when a comment edit is refused after others', function (): void {
    file_put_contents($this->file, "A=1\n");

    expect(fn () => $this->editor->apply($this->file, [new SetValue('A', '2'), new SetComment('A', '== x ==')]))->toThrow(VaultException::class)
        ->and(file_get_contents($this->file))->toBe("A=1\n");
});

it('removes the comment lines above a key only when asked to', function (): void {
    $content = "# keep me\nX=1\n\n# above A\n# more\nA=1\nB=2 # inline\n";

    expect(($this->render)($content, [new RemoveKey('A')]))->toBe("# keep me\nX=1\n\n# above A\n# more\nB=2 # inline\n")
        ->and(($this->render)($content, [new RemoveKey('A', withComments: true)]))->toBe("# keep me\nX=1\n\nB=2 # inline\n")
        ->and(($this->render)($content, [new RemoveKey('B', withComments: true)]))->toBe("# keep me\nX=1\n\n# above A\n# more\nA=1\n")
        ->and(($this->render)("# a\nA=1\n# b\nA=2\n", [new RemoveKey('A', true)]))->toBe('');
});

it('parks a raw assignment without attaching it to the next key and restores every byte', function (string $content): void {
    $disabled = ($this->render)($content, [new DisableKey('A')]);
    $doc = LayerDocument::parse('production.env', $disabled);

    expect($doc->entry('A'))->toBeNull()
        ->and($doc->disabledEntries()[0]->comment())->toBe("above\ninline")
        ->and(($this->render)($disabled, [new EnableKey('A')]))->toBe($content);

    if ($doc->entry('B') !== null) {
        expect($doc->entry('B')->comment())->toBe('next')
            ->and(($this->render)($disabled, [new RemoveKey('B', true)]))->toContain('#~ ');
    }
})->with([
    "  # above\r\n \texport A = 'a b' # inline\r\n\r\n# next\r\nB=2",
    "# above\nexport A = 'a b' # inline",
]);

it('requires an explicit conversion and allows a new active value beside the parked value', function (): void {
    $original = "# == Section ==\n# explain\n# A='a b'\n";
    $doc = LayerDocument::parse('production.env', $original);

    expect($doc->disabledEntries())->toBe([])
        ->and($doc->commentedCandidates()[0]->name)->toBe('A');

    $parked = ($this->render)($original, [new ConvertCommentedKey('A'), new SetValue('A', 'new')]);

    expect($parked)->toContain("#~ A='a b'")->toContain('A=new')
        ->and(fn () => ($this->render)($parked, [new EnableKey('A')]))->toThrow(VaultException::class, 'active definition')
        ->and(fn () => ($this->render)($parked, [new DisableKey('A')]))->toThrow(VaultException::class, 'disabled definition')
        ->and(($this->render)($parked, [new RemoveDisabled('A')]))->not->toContain('#~');
});

it('ignores disabled-looking lines inside multiline values', function (): void {
    $doc = LayerDocument::parse('production.env', "A=\"first\n#~ B=2\nlast\"\n#~ C=3\n");

    expect($doc->editable())->toBeFalse()
        ->and(array_column($doc->disabledEntries(), 'name'))->toBe(['C']);
});

it('restores earlier layers after an everywhere rename fails', function (): void {
    $vault = new Vault($this->dir);
    $base = $vault->layerPath('production', null);
    $variant = $vault->layerPath('production', 'web');
    file_put_contents($base, "KEY=base\r\n");
    file_put_contents($variant, 'KEY=web');
    $attempts = [];
    $writer = new VaultWriter($vault, beforeRename: function (string $path) use (&$attempts, $base, $variant): void {
        $attempts[] = basename($path);
        if ($path === $variant) {
            expect(file_get_contents($base))->toBe("#~ KEY=base\r\n");
            throw VaultException::invalidFile(basename($path), 'cannot write file');
        }
    });

    expect(fn () => $writer->disable('production', 'KEY', everywhere: true))->toThrow(VaultException::class, 'cannot write file')
        ->and($attempts)->toBe(['production.env', 'production.web.env'])
        ->and(file_get_contents($base))->toBe("KEY=base\r\n")
        ->and(file_get_contents($variant))->toBe('KEY=web')
        ->and(glob($this->dir.'/.vault-*'))->toBe([]);
});

it('refuses enabling everywhere when any layer has a malformed parked assignment', function (): void {
    $vault = new Vault($this->dir);
    $base = $vault->layerPath('production', null);
    $variant = $vault->layerPath('production', 'web');
    $baseBytes = "#~ KEY=base\r\n";
    $variantBytes = "#~ KEY=web\n#~ BROKEN=\"unclosed\n";
    file_put_contents($base, $baseBytes);
    file_put_contents($variant, $variantBytes);

    $writer = new VaultWriter($vault);
    expect(fn () => $writer->enable('production', 'KEY', everywhere: true))->toThrow(VaultException::class, 'invalid disabled assignment on line 2')
        ->and(fn () => $writer->enable('production', 'BROKEN', 'web'))->toThrow(VaultException::class, 'invalid disabled assignment on line 2')
        ->and(file_get_contents($base))->toBe($baseBytes)
        ->and(file_get_contents($variant))->toBe($variantBytes);
});

it('removes only the definition and own description of a disabled key, not a neighbouring commented candidate', function (): void {
    $original = "# OTHER=example\n# opis A\n#~ A=old\n";
    $out = ($this->render)($original, [new RemoveDisabled('A')]);

    expect($out)->toBe("# OTHER=example\n");
});

it('removes a section together with its empty subsections and their notes, and refuses when a subsection has entries', function (): void {
    $empty = "A=1\n\n# == Mail ==\n# mail note\n\n# -- Smtp --\n# smtp note\n\n# -- Imap --\n\n# == App ==\nB=2\n";

    expect(($this->render)($empty, [new RemoveSection('Mail')]))->toBe("A=1\n\n# == App ==\nB=2\n")
        ->and(fn () => ($this->render)("# == Mail ==\n# -- Smtp --\nHOST=1\n", [new RemoveSection('Mail')]))->toThrow(VaultException::class, 'entries');

    expect(($this->render)("# == Mail ==\n# -- Smtp --\n# == App ==\n# -- Smtp --\nB=2\n", [new RemoveSection('Mail')]))->toBe("# == App ==\n# -- Smtp --\nB=2\n");
});
