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
