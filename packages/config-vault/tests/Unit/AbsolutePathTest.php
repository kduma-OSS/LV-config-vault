<?php

declare(strict_types=1);

use KDuma\ConfigVault\AbsolutePath;
use KDuma\ConfigVault\Exporter;
use KDuma\ConfigVault\VaultException;

it('recognises absolute paths on Windows', function (string $path, bool $absolute): void {
    expect(AbsolutePath::is($path, 'Windows'))->toBe($absolute);
})->with([
    ['C:\out\x.env', true],
    ['c:/x', true],
    ['\\\\server\share\x', true],
    ['\x', true],
    ['/x', true],
    ['out\x.env', false],
    ['x.env', false],
    ['C:x', false],
    ['', false],
]);

it('recognises only a leading slash on POSIX', function (string $path, bool $absolute): void {
    expect(AbsolutePath::is($path, 'Linux'))->toBe($absolute);
})->with([
    ['/x', true],
    ['C:\out\x.env', false],
    ['C:/x', false],
    ['\\\\server\share\x', false],
    ['x.env', false],
]);

it('does not put an absolute Windows output path under the working directory', function (): void {
    $dir = sys_get_temp_dir().'/vault-abs-'.bin2hex(random_bytes(4));
    mkdir($dir);

    try {
        // relative on POSIX: joined with the working directory, whose "C:" directory does not exist
        expect(fn () => Exporter::resolveOutputPath('C:/x.env', [], $dir, 'Linux'))->toThrow(VaultException::class, 'does not exist')
            ->and(Exporter::resolveOutputPath('out.env', [], $dir, 'Windows'))->toBe(realpath($dir).'/out.env');
        // absolute on Windows: used as is, so the (missing) directory C:/ is what is reported, not a path below the working directory
        expect(fn () => Exporter::resolveOutputPath('Z:/nope/x.env', [], $dir, 'Windows'))->toThrow(VaultException::class, 'Z:/nope');
    } finally {
        rmdir($dir);
    }
});
