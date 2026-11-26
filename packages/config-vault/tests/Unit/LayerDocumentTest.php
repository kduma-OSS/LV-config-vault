<?php

declare(strict_types=1);

use KDuma\ConfigVault\Layer\LayerDocument;
use KDuma\ConfigVault\Layer\LineKind;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-layer-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    @rmdir($this->dir);
});

it('models sections, comments and entries and keeps the content byte for byte', function (): void {
    $content = "# header\n\nTOP=1\n\n# == Mail ==\n# the host\n# second line\nexport MAIL_HOST=smtp\nMAIL_PORT=\"25\"\n\n# == App ==\n  # indented comment\nAPP=\${MAIL_HOST}/x\nAPP=again\n";
    $doc = LayerDocument::parse('production.env', $content);

    expect($doc->content())->toBe($content)
        ->and(implode('', array_map(static fn ($l): string => $l->text, $doc->lines())))->toBe($content)
        ->and($doc->editable())->toBeTrue()
        ->and($doc->reason())->toBeNull()
        ->and($doc->sections())->toBe(['Mail', 'App'])
        ->and(array_map(static fn ($e): string => $e->name, $doc->entries()))->toBe(['TOP', 'MAIL_HOST', 'MAIL_PORT', 'APP', 'APP'])
        ->and($doc->lines()[0]->kind)->toBe(LineKind::Comment)
        ->and($doc->lines()[1]->kind)->toBe(LineKind::Blank)
        ->and($doc->lines()[4]->kind)->toBe(LineKind::Section)
        ->and($doc->lines()[4]->name)->toBe('Mail');

    [$top, $host, $port, $app] = $doc->entries();

    expect($top->section)->toBeNull()
        ->and($top->comments)->toBe([])
        ->and($top->line)->toBe(2)
        ->and($host->section)->toBe('Mail')
        ->and($host->comments)->toBe(['# the host', '# second line'])
        ->and($host->line)->toBe(7)
        ->and($port->value)->toBe('25')
        ->and($port->comments)->toBe([])
        ->and($app->section)->toBe('App')
        ->and($app->comments)->toBe(['  # indented comment'])
        ->and($app->expression)->toBeTrue()
        ->and($host->expression)->toBeFalse();
});

it('does not attach comments separated by a blank line', function (): void {
    $doc = LayerDocument::parse('a.env', "# lonely\n\nA=1\n");

    expect($doc->entries()[0]->comments)->toBe([]);
});

it('computes the etag, the line ending and treats a missing file as empty', function (): void {
    $doc = LayerDocument::read($this->dir.'/missing.env');

    expect($doc->content())->toBe('')
        ->and($doc->etag())->toBe(hash('sha256', ''))
        ->and($doc->editable())->toBeTrue()
        ->and($doc->entries())->toBe([])
        ->and($doc->lineEnding())->toBe("\n")
        ->and($doc->file())->toBe('missing.env');

    file_put_contents($this->dir.'/a.env', "A=1\r\nB=2\r\n");
    $crlf = LayerDocument::read($this->dir.'/a.env');

    expect($crlf->lineEnding())->toBe("\r\n")
        ->and($crlf->etag())->toBe(hash('sha256', "A=1\r\nB=2\r\n"))
        ->and($crlf->entries()[1]->value)->toBe('2')
        ->and(LayerDocument::parse('a.env', 'A=1')->lineEnding())->toBe("\n");
});

it('allows duplicate keys', function (): void {
    $doc = LayerDocument::parse('a.env', "A=1\nA=2\n");

    expect($doc->editable())->toBeTrue()
        ->and($doc->entries())->toHaveCount(2);
});

it('is not editable when it cannot be told line by line', function (string $content, string $reason): void {
    $doc = LayerDocument::parse('a.env', $content);

    expect($doc->editable())->toBeFalse()
        ->and($doc->reason())->toContain($reason);
})->with([
    'multi-line value' => ["A=\"one\ntwo\"\nB=1\n", 'several lines'],
    'unparsable' => ["A=b c d\n", 'not valid dotenv'],
    'other line' => ["A=1\nthis is not an entry\n", 'line 2'],
    'duplicate section' => ["# == X ==\nA=1\n# == X ==\n", 'more than once'],
]);

it('never puts values into the reason', function (): void {
    $doc = LayerDocument::parse('a.env', "A=\"s3cr3t\nvalue\"\n");

    expect($doc->reason())->not->toContain('s3cr3t');
    expect(LayerDocument::parse('a.env', "A=s3cr3t b c\n")->reason())->not->toContain('s3cr3t');
});
