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

it('does not resolve a vault directory that is itself a symlink', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX only');
    }

    $project = project();
    mkdir($project->path('shared/vaults/p3'), 0700, true);
    mkdir($project->path('proj'));
    symlink('../shared/vaults/p3', $project->path('proj/vault'));

    $location = VaultLocation::fromArgv(['cv'], $project->path('proj'));

    expect($location->vaultDirectory)->toBe($project->path('proj/vault'))->and($location->projectDirectory)->toBe($project->path('proj'));

    // a symlinked parent is still resolved, the last component never
    symlink($project->path('proj'), $project->path('alias'));
    $viaAlias = VaultLocation::fromArgv(['cv', '--vault-dir=alias/vault'], $project->path());

    expect($viaAlias->vaultDirectory)->toBe($project->path('proj/vault'))->and($viaAlias->projectDirectory)->toBe($project->path('proj'));
});

it('keeps a backslash in the name of an existing directory on POSIX', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX only');
    }

    $project = project();
    mkdir($project->path('my\\project'), 0700, true);

    $location = VaultLocation::fromArgv(['cv', '--vault-dir=my\\project/vault'], $project->path());

    expect($location->vaultDirectory)->toBe($project->path('my\\project/vault'))->and($location->projectDirectory)->toBe($project->path('my\\project'));
});

it('goes up from the resolved base when `..` outnumbers the missing components', function (string $option, string $expected) {
    $project = project();
    mkdir($project->path('p/a'), 0700, true);

    expect(VaultLocation::fromArgv(['cv', '--vault-dir='.$option], $project->path('p/a'))->vaultDirectory)->toBe($project->path($expected));
})->with([
    'one missing, two up' => ['missing/../../vault', 'p/vault'],
    'two missing, three up' => ['m/n/../../../vault', 'p/vault'],
    'only ups' => ['../../x', 'x'],
]);

it('never goes above the root', function () {
    expect(VaultLocation::fromArgv(['cv', '--vault-dir=/../../x'], '/work')->vaultDirectory)->toBe('/x')
        ->and(VaultLocation::fromArgv(['cv', '--vault-dir=/nonexistent-a/../../../x'], '/work')->vaultDirectory)->toBe('/x');
});

it('keeps a UNC share as the root on Windows', function (string $option, string $expected) {
    expect(VaultLocation::fromArgv(['cv', '--vault-dir='.$option], 'C:/work', true)->vaultDirectory)->toBe($expected);
})->with([
    'backslashes' => ['\\\\server\\share\\proj\\vault', '//server/share/proj/vault'],
    'slashes' => ['//server/share/proj/vault', '//server/share/proj/vault'],
    'up past the share' => ['//server/share/proj/../../../vault', '//server/share/vault'],
    'drive' => ['D:\\proj\\..\\..\\vault', 'D:/vault'],
    'current drive' => ['/proj/vault', '/proj/vault'],
]);
