<?php

declare(strict_types=1);

use KDuma\LaravelConfigVault\Commands\OutputSafe;

it('truncates by display width without mb_strimwidth', function (): void {
    expect(OutputSafe::truncate('hello', 10))->toBe('hello')
        ->and(OutputSafe::truncate('hello world', 6))->toBe("hello\u{2026}")
        ->and(OutputSafe::truncate('日本語テキスト', 7))->toBe("日本語\u{2026}")
        ->and(OutputSafe::truncate('日本語テキスト', 6))->toBe("日本\u{2026}")
        ->and(OutputSafe::truncate("ab\u{1F512}cd", 4))->toBe("ab\u{2026}")
        ->and(OutputSafe::truncate('abc', 0))->toBe('');
});

it('does not call mb_strimwidth, which symfony/polyfill-mbstring lacks', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));

    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            expect(file_get_contents($file->getPathname()))->not->toContain('mb_strimwidth');
        }
    }
});
