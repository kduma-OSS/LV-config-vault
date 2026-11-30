<?php

declare(strict_types=1);

use KDuma\ConfigVault\Age;

function envReader(array $env): Closure
{
    return static fn (string $name): string|false => $env[$name] ?? false;
}

it('overrides LANG on macOS without a usable locale', function (array $env): void {
    expect(Age::childEnvironment(envReader($env), 'Darwin'))->toBe(['LANG' => 'en_US.UTF-8']);
})->with([
    'unset' => [[]],
    'empty' => [['LANG' => '']],
    'C' => [['LANG' => 'C']],
    'C.UTF-8' => [['LANG' => 'C.UTF-8']],
    'POSIX' => [['LANG' => 'POSIX']],
    'all C-like' => [['LC_ALL' => 'C', 'LC_MESSAGES' => 'POSIX', 'LANG' => 'C.UTF-8']],
]);

it('leaves the environment alone when a real locale is set', function (array $env): void {
    expect(Age::childEnvironment(envReader($env), 'Darwin'))->toBe([]);
})->with([
    'en_US.UTF-8' => [['LANG' => 'en_US.UTF-8']],
    'pl_PL.UTF-8' => [['LANG' => 'pl_PL.UTF-8']],
    'LC_ALL' => [['LC_ALL' => 'pl_PL.UTF-8']],
    'LC_MESSAGES' => [['LC_MESSAGES' => 'en_US']],
]);

it('does nothing outside macOS', function (): void {
    expect(Age::childEnvironment(envReader([]), 'Linux'))->toBe([]);
});
