<?php

declare(strict_types=1);

use App\Support\VaultLocation;

it('defaults to ./vault of the working directory', function () {
    $location = VaultLocation::fromArgv(['config-vault', 'show', 'dev'], '/work/app');

    expect($location->vaultDirectory)->toBe('/work/app/vault')->and($location->projectDirectory)->toBe('/work/app');
});

it('reads --vault-dir in both forms and anywhere in the argv', function (array $argv, string $expected) {
    expect(VaultLocation::fromArgv($argv, '/work/app')->vaultDirectory)->toBe($expected);
})->with([
    'equals' => [['cv', 'show', 'dev', '--vault-dir=secrets/vault'], '/work/app/secrets/vault'],
    'separate' => [['cv', '--vault-dir', 'secrets/vault', 'show', 'dev'], '/work/app/secrets/vault'],
    'absolute' => [['cv', 'show', '--vault-dir=/srv/x/vault'], '/srv/x/vault'],
    'dots' => [['cv', 'show', '--vault-dir=../other/./vault/'], '/work/other/vault'],
    'empty' => [['cv', 'show', '--vault-dir='], '/work/app/vault'],
    'after --' => [['cv', 'set', 'dev', 'K', '--', '--vault-dir=x'], '/work/app/vault'],
]);

it('takes the parent as the project', function () {
    expect(VaultLocation::fromArgv(['cv', '--vault-dir=a/b/vault'], '/w')->projectDirectory)->toBe('/w/a/b');
});

it('joins a separate --vault-dir value so the command name is found', function () {
    expect(VaultLocation::normalizeArgv(['cv', '--vault-dir', 'v', 'keys', 'dev', '--', '--vault-dir', 'x']))
        ->toBe(['cv', '--vault-dir=v', 'keys', 'dev', '--', '--vault-dir', 'x']);
});

it('keeps a backslash as a character of the name on POSIX', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX only');
    }

    expect(VaultLocation::fromArgv(['cv', '--vault-dir=my\\vault'], '/work/app')->vaultDirectory)->toBe('/work/app/my\\vault');
});

it('resolves `..` after a symlink like the kernel does', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX only');
    }

    $project = project();
    mkdir($project->path('real/deep'), 0700, true);
    symlink($project->path('real/deep'), $project->path('link'));

    $location = VaultLocation::fromArgv(['cv', '--vault-dir=link/../vault'], $project->path());

    // link -> real/deep, so link/.. is real/, not the project
    expect($location->vaultDirectory)->toBe($project->path('real/vault'))->and($location->projectDirectory)->toBe($project->path('real'));
});
