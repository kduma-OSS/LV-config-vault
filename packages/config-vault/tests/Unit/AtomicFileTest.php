<?php

declare(strict_types=1);

use Support\Vault\AtomicFile;
use Support\Vault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-atomic-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    @rmdir($this->dir);
});

it('writes the content with the requested mode', function (): void {
    AtomicFile::write($this->dir.'/secret', 'x', 0600);

    expect(file_get_contents($this->dir.'/secret'))->toBe('x')
        ->and(fileperms($this->dir.'/secret') & 0777)->toBe(0600)
        ->and(glob($this->dir.'/.vault-*'))->toBe([]);
});

it('applies the mode to the temporary file before the content is written', function (): void {
    $tmp = AtomicFile::stage($this->dir.'/secret', 'x', 0600);

    expect(fileperms($tmp) & 0777)->toBe(0600)
        ->and(is_file($this->dir.'/secret'))->toBeFalse();

    AtomicFile::discard($tmp);
    expect(is_file($tmp))->toBeFalse();
});

it('keeps the mode of an existing file when none is given', function (): void {
    file_put_contents($this->dir.'/f', 'old');
    chmod($this->dir.'/f', 0640);

    AtomicFile::write($this->dir.'/f', 'new');

    expect(file_get_contents($this->dir.'/f'))->toBe('new')
        ->and(fileperms($this->dir.'/f') & 0777)->toBe(0640);
});

it('creates the missing directory', function (): void {
    AtomicFile::write($this->dir.'/sub/f', 'x');

    expect(file_get_contents($this->dir.'/sub/f'))->toBe('x');
    unlink($this->dir.'/sub/f');
    rmdir($this->dir.'/sub');
});

it('reports I/O errors as VaultException and leaves nothing behind', function (): void {
    mkdir($this->dir.'/target');

    expect(fn () => AtomicFile::write($this->dir.'/target', 'x'))->toThrow(VaultException::class, 'cannot write file')
        ->and(glob($this->dir.'/.vault-*'))->toBe([]);

    rmdir($this->dir.'/target');
});
