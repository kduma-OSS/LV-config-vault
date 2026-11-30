<?php

declare(strict_types=1);

use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\UserConfig;

$reader = fn (array $env) => fn (string $k): ?string => $env[$k] ?? null;

it('resolves XDG_CONFIG_HOME, then HOME/.config, then APPDATA', function () use ($reader): void {
    $all = ['XDG_CONFIG_HOME' => '/xdg', 'HOME' => '/home/u', 'APPDATA' => 'C:\\Users\\u\\AppData'];

    expect((new UserConfig($reader($all)))->directory())->toBe('/xdg/config-vault')
        ->and((new UserConfig($reader(['HOME' => '/home/u/', 'APPDATA' => 'x'])))->directory())->toBe('/home/u/.config/config-vault')
        ->and((new UserConfig($reader(['APPDATA' => 'C:\\Users\\u\\AppData'])))->identitiesPath())->toBe('C:\\Users\\u\\AppData/config-vault/identities.txt')
        ->and((new UserConfig($reader([])))->directory())->toBeNull()
        ->and((new UserConfig($reader([])))->identitiesPath())->toBeNull();
});

it('treats empty values as unset', function () use ($reader): void {
    expect((new UserConfig($reader(['XDG_CONFIG_HOME' => '', 'HOME' => '  ', 'APPDATA' => '/a'])))->directory())->toBe('/a/config-vault')
        ->and((new UserConfig($reader(['XDG_CONFIG_HOME' => '', 'HOME' => '/h'])))->identitiesPath())->toBe('/h/.config/config-vault/identities.txt');
});

it('reads the process environment by default', function (): void {
    $saved = getenv('XDG_CONFIG_HOME');
    putenv('XDG_CONFIG_HOME=/from-process');

    try {
        expect(KeyResolver::processEnvironment('XDG_CONFIG_HOME'))->toBe($_SERVER['XDG_CONFIG_HOME'] ?? $_ENV['XDG_CONFIG_HOME'] ?? '/from-process');
    } finally {
        $saved === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME='.$saved);
    }
});
