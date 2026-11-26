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
