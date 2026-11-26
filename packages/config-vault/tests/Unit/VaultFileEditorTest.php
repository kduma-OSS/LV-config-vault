<?php

declare(strict_types=1);

use Dotenv\Parser\Parser;
use KDuma\LaravelConfigVault\VaultException;
use KDuma\LaravelConfigVault\VaultFileEditor;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-editor-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->file = $this->dir.'/test.env';
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    @rmdir($this->dir);
});

it('round trips tricky values', function (string $value): void {
    $editor = new VaultFileEditor;
    $editor->set($this->file, 'KEY', $value);

    expect((new Parser)->parse(file_get_contents($this->file))[0]->getValue()->get()->getChars())->toBe($value);
})->with([
    'empty' => [''],
    'simple' => ['abc-1.2/x:y@z,+='],
    'spaces' => ['a b  c'],
    'hash' => ['a #b'],
    'only hash' => ['#'],
    'double quotes' => ['say "hi"'],
    'single quotes' => ["it's"],
    'dollar' => ['pa$$word'],
    'interpolation' => ['${HOME}/x'],
    'backslash' => ['C:\\dir\\n'],
    'trailing backslash' => ['a\\'],
    'newline' => ["a\nb\r\nc"],
    'tab' => ["a\tb"],
    'unicode' => ['zażółć gęślą jaźń 🚀'],
    'equals' => ['a=b=c'],
    'leading space' => [' x '],
    'encrypted' => ['vault:v1:abc+/def=='],
]);

it('keeps encrypted and simple values unquoted', function (): void {
    $editor = new VaultFileEditor;

    expect($editor->format('vault:v1:abc+/d=='))->toBe('vault:v1:abc+/d==')
        ->and($editor->format('simple'))->toBe('simple')
        ->and($editor->format('a b'))->toBe('"a b"')
        ->and($editor->format('$x'))->toBe('"\\$x"');
});

it('preserves comments, order, blank lines and trailing newline', function (): void {
    $original = "# --- Section ---\nA=1\n\nexport B = 2\n# note\nC=3\n";
    file_put_contents($this->file, $original);
    $editor = new VaultFileEditor;

    $editor->set($this->file, 'B', 'two words');
    expect(file_get_contents($this->file))->toBe("# --- Section ---\nA=1\n\nB=\"two words\"\n# note\nC=3\n");

    $editor->set($this->file, 'D', '4');
    expect(file_get_contents($this->file))->toEndWith("C=3\nD=4\n");

    expect($editor->remove($this->file, 'A'))->toBeTrue()
        ->and($editor->remove($this->file, 'MISSING'))->toBeFalse()
        ->and(file_get_contents($this->file))->toBe("# --- Section ---\n\nB=\"two words\"\n# note\nC=3\nD=4\n");
});

it('appends after a file without trailing newline and keeps CRLF', function (): void {
    file_put_contents($this->file, "A=1\r\nB=2");
    $editor = new VaultFileEditor;
    $editor->set($this->file, 'A', '9');
    $editor->set($this->file, 'C', '3');

    expect(file_get_contents($this->file))->toBe("A=9\r\nB=2\nC=3\n");
});

it('does not match keys by prefix', function (): void {
    file_put_contents($this->file, "KEY_LONG=1\n");

    (new VaultFileEditor)->set($this->file, 'KEY', '2');
    expect(file_get_contents($this->file))->toBe("KEY_LONG=1\nKEY=2\n");
});

it('creates missing files and keeps permissions', function (): void {
    $editor = new VaultFileEditor;
    $editor->set($this->file, 'A', '1');
    expect(file_get_contents($this->file))->toBe("A=1\n");

    chmod($this->file, 0600);
    $editor->set($this->file, 'A', '2');
    clearstatcache();

    expect(fileperms($this->file) & 0777)->toBe(0600)
        ->and(glob($this->dir.'/.vault-*'))->toBe([]);
});

it('rejects invalid key names', function (): void {
    (new VaultFileEditor)->set($this->file, 'BAD KEY', '1');
})->throws(VaultException::class);

it('refuses to remove a key that would break a multi-line quoted value', function (): void {
    $original = "A=\"line1\nB=x\nline3\"\nC=1\n";
    file_put_contents($this->file, $original);
    $editor = new VaultFileEditor;

    expect(fn () => $editor->remove($this->file, 'B'))->toThrow(VaultException::class, 'would change other entries')
        ->and(file_get_contents($this->file))->toBe($original);
});

it('refuses to set a key that sits inside a multi-line quoted value', function (): void {
    $original = "A=\"line1\nB=x\nline3\"\n";
    file_put_contents($this->file, $original);

    expect(fn () => (new VaultFileEditor)->set($this->file, 'B', 'y'))->toThrow(VaultException::class)
        ->and(file_get_contents($this->file))->toBe($original);
});

it('writes through a temporary file and keeps no stray files', function (): void {
    (new VaultFileEditor)->set($this->file, 'A', '1');

    expect(glob($this->dir.'/.vault-*'))->toBe([]);
});

it('quotes a value that ends with a newline instead of treating it as simple', function (): void {
    $editor = new VaultFileEditor;

    expect($editor->format("abc\n"))->toBe('"abc\n"');

    $editor->set($this->file, 'KEY', "abc\n");
    expect((new Parser)->parse(file_get_contents($this->file))[0]->getValue()->get()->getChars())->toBe("abc\n");
});
