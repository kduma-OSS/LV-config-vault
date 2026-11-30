<?php

declare(strict_types=1);

function editorAsset(string $name): string
{
    $contents = file_get_contents(dirname(__DIR__, 3).'/resources/editor/'.$name);
    expect($contents)->toBeString()->not->toBe('');

    return $contents;
}

it('has an index.html without inline script, style or handlers', function (): void {
    $html = editorAsset('index.html');

    expect(preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $html, $scripts, PREG_SET_ORDER))->toBeGreaterThan(0);

    foreach ($scripts as $script) {
        expect($script[1])->toContain('src=');
        expect(trim($script[2]))->toBe('');
    }

    expect($html)->not->toMatch('#<style\b#i')
        ->and($html)->not->toMatch('#\son[a-z]+\s*=#i')
        ->and($html)->not->toMatch('#\sstyle\s*=#i')
        ->and($html)->not->toMatch('#https?://#i')
        ->and($html)->toContain('/app.css')
        ->and($html)->toContain('/app.js');
});

it('has an app.js that stays within the CSP and never touches storage', function (): void {
    $js = editorAsset('app.js');

    foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'eval(', 'new Function', 'localStorage', 'sessionStorage', 'indexedDB', 'document.cookie', 'http://', 'https://', "setAttribute('style'", 'setAttribute("style"', 'document.write'] as $forbidden) {
        expect($js)->not->toContain($forbidden);
    }

    expect($js)->not->toMatch('#set(Timeout|Interval)\s*\(\s*[\'"`]#');
});

it('has an app.css without imports or external urls', function (): void {
    $css = editorAsset('app.css');

    expect($css)->not->toContain('@import')
        ->and($css)->not->toMatch('#https?://#i')
        ->and($css)->not->toMatch('#url\(\s*[\'"]?\s*(//|[a-z]+:)#i');
});

it('keeps password managers away from secret inputs', function (): void {
    $js = editorAsset('app.js');
    $css = editorAsset('app.css');

    $start = strpos($js, 'function secretEditor(');
    $end = strpos($js, 'function describe(');
    expect($start)->toBeInt()
        ->and($end)->toBeInt()
        ->and($end)->toBeGreaterThan($start);
    $editor = substr($js, $start, $end - $start);

    // a one-line textarea when text-security works; type=password only as the fallback, once, in secretEditor
    expect($editor)->toContain("textSecurity ? el('textarea'")
        ->and(substr_count($js, "type: 'password'"))->toBe(1)
        ->and($editor)->toContain("type: 'password'")
        ->and($js)->toContain("CSS.supports('-webkit-text-security', 'disc')")
        ->and($js)->toContain("autocomplete: 'off'")
        ->and($js)->toContain("'data-1p-ignore'")
        ->and($js)->toContain("'data-lpignore'")
        ->and($js)->toContain("'data-bwignore'")
        ->and($js)->toContain("'data-form-type': 'other'")
        ->and($js)->toContain("name: 'vault-secret-'")
        ->and($css)->toContain('-webkit-text-security: disc')
        ->and($css)->toMatch('/textarea\.secret-input[^{]*\{[^}]*resize:\s*none/');

    // one-line textarea details: no line breaks, no IME misfires, no writing assistants
    expect($editor)->toContain("rows: '1'")
        ->and($editor)->toContain("wrap: 'off'")
        ->and($editor)->toContain("'aria-multiline': 'false'")
        ->and($editor)->toContain("enterkeyhint: 'done'")
        ->and($editor)->toContain("'data-gramm': 'false'")
        ->and($editor)->toContain("writingsuggestions: 'false'")
        ->and($editor)->toContain('/[\r\n]+/g')
        ->and($editor)->toContain('e.isComposing || e.keyCode === 229')
        ->and($editor)->toContain('if (e.isComposing) return;')
        ->and($editor)->toContain('compositionend')
        ->and($editor)->toContain('insertFromPaste')
        ->and($editor)->toContain("'data-gramm_editor': 'false'")
        ->and($editor)->toContain("'data-enable-grammarly': 'false'")
        ->and($editor)->toContain('Line breaks were removed from the secret value.');

    // the secret editor is not a form, and its labels never mention "password"
    expect($editor)->not->toContain("el('form'")
        ->and($editor)->not->toMatch('#(placeholder|aria-label|name)[^\n]*[Pp]ass(word|wd)?\b#');
});

it('shows a waiting note while a reveal is in flight', function (): void {
    expect(editorAsset('app.js'))->toContain('Waiting for the private key')
        ->and(editorAsset('index.html'))->toContain('id="reveal-wait"');
});

it('edits variable comments through the comment op without inventing html', function (): void {
    $js = editorAsset('app.js');
    $css = editorAsset('app.css');

    expect($js)->toContain("op: 'comment'")
        ->and($js)->toContain('out.comment = c.comment')
        ->and($js)->toContain("kind === 'comment'")
        ->and($js)->toContain("maxlength: '2000'")
        ->and($js)->toContain("'Edit comment'")
        ->and($js)->toContain("'Comment from '")
        ->and($js)->toContain('cell-comment')
        ->and($js)->toContain('function normaliseComment(')
        ->and($js)->toContain('text === normaliseComment(baseComment(col, row))')
        ->and($js)->toContain('e.ctrlKey || e.metaKey')
        // value ops collapse among themselves, comments do not
        ->and($js)->toContain("const isVarOp = (c) => c.op === 'set' || c.op === 'remove';")
        // the old name tooltip built from row.comments is gone
        ->and($js)->not->toContain('row.comments')
        ->and($js)->not->toContain('r.comments')
        ->and($css)->toContain('.cell-comment')
        ->and($css)->toContain('white-space: pre-wrap');
});
