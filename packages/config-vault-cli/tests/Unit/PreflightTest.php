<?php

declare(strict_types=1);

use App\Support\Preflight;
use Symfony\Component\Process\Process;

it('passes when sodium is loaded', function () {
    expect(Preflight::problem(static fn (string $extension): bool => $extension === 'sodium'))->toBeNull();
});

it('names the missing extension', function () {
    expect(Preflight::problem(static fn (): bool => false))->toBe('config-vault: the PHP extension sodium is required');
});

it('is satisfied by the running PHP', function () {
    expect(Preflight::problem())->toBeNull();
});

it('exits 1 and writes to stderr when sodium is missing (entry script)', function () {
    // -n: no php.ini, so no extensions
    $process = new Process([PHP_BINARY, '-n', dirname(__DIR__, 2).'/config-vault', 'list']);
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('config-vault: the PHP extension sodium is required')
        ->and($process->getOutput())->toBe('');
})->skip(fn () => (new Process([PHP_BINARY, '-n', '-r', 'exit(extension_loaded("sodium") ? 1 : 0);']))->run() !== 0, 'sodium is compiled into this PHP');
