<?php

declare(strict_types=1);

it('does not call mb_strimwidth, which symfony/polyfill-mbstring lacks', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'));

    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            expect(file_get_contents($file->getPathname()))->not->toContain('mb_strimwidth');
        }
    }
});
