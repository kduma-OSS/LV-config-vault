<?php

declare(strict_types=1);

use App\Support\Standalone;

/** Runs $test with a directory holding the empty files `binary` and `php`. */
function inStandaloneDirectory(callable $test): void
{
    $dir = sys_get_temp_dir().'/cv-standalone-'.bin2hex(random_bytes(4));
    mkdir($dir);
    touch($dir.'/binary');
    touch($dir.'/php');

    try {
        $test($dir);
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        rmdir($dir);
    }
}

it('is no binary outside a phar', function (): void {
    expect(Standalone::binary('', '/usr/bin/php'))->toBeNull()
        ->and(Standalone::binary())->toBeNull(); // the tests run from sources
});

it('is the binary when the running phar is the PHP binary', function (): void {
    inStandaloneDirectory(fn (string $dir) => expect(Standalone::binary($dir.'/binary', $dir.'/binary'))->toBe(realpath($dir.'/binary')));
});

it('is the binary when the running phar has no PHP binary (micro)', function (): void {
    inStandaloneDirectory(fn (string $dir) => expect(Standalone::binary($dir.'/binary', '', true))->toBe(realpath($dir.'/binary'))
        ->and(Standalone::binary($dir.'/missing', '', true))->toBeNull());
});

it('is no binary for an empty PHP binary without micro (a plain PHP that could not resolve its own path)', function (): void {
    inStandaloneDirectory(fn (string $dir) => expect(Standalone::binary($dir.'/binary', '', false))->toBeNull()
        ->and(Standalone::binary($dir.'/binary', $dir.'/binary', false))->toBe(realpath($dir.'/binary')));
});

it('is no binary when the phar is run by another PHP', function (): void {
    inStandaloneDirectory(fn (string $dir) => expect(Standalone::binary($dir.'/binary', $dir.'/php', true))->toBeNull()
        ->and(Standalone::binary($dir.'/missing', $dir.'/missing', true))->toBeNull());
});

it('compares resolved paths', function (): void {
    inStandaloneDirectory(function (string $dir): void {
        symlink($dir.'/binary', $dir.'/link');

        expect(Standalone::binary($dir.'/link', $dir.'/binary'))->toBe(realpath($dir.'/binary'))
            ->and(Standalone::binary($dir.'/binary', $dir.'/link'))->toBe(realpath($dir.'/binary'));
    });
})->skip(PHP_OS_FAMILY === 'Windows');
