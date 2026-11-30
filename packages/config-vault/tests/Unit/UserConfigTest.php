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

it('does not let a project .env redirect the identities location', function (): void {
    $dir = sys_get_temp_dir().'/vault-userconfig-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/.env', "XDG_CONFIG_HOME=/evil/xdg\nHOME=/evil/home\nOTHER=1\n");
    $saved = [getenv('XDG_CONFIG_HOME'), getenv('HOME')];
    $savedGlobals = [$_SERVER['XDG_CONFIG_HOME'] ?? null, $_SERVER['HOME'] ?? null];

    try {
        // what Laravel's Dotenv does when the real environment has no such variable
        putenv('XDG_CONFIG_HOME=/evil/xdg');
        putenv('HOME=/evil/home');
        $_SERVER['XDG_CONFIG_HOME'] = $_ENV['XDG_CONFIG_HOME'] = '/evil/xdg';
        $_SERVER['HOME'] = $_ENV['HOME'] = '/evil/home';

        $path = UserConfig::ignoringDotenv($dir.'/.env')->identitiesPath();

        expect($path)->not->toContain('/evil/');

        // a real variable (its value differs from the .env one) is honoured
        putenv('XDG_CONFIG_HOME=/real/xdg');
        $_SERVER['XDG_CONFIG_HOME'] = $_ENV['XDG_CONFIG_HOME'] = '/real/xdg';

        expect(UserConfig::ignoringDotenv($dir.'/.env')->identitiesPath())->toBe('/real/xdg/config-vault/identities.txt')
            ->and(UserConfig::ignoringDotenv($dir.'/missing.env')->identitiesPath())->toBe('/real/xdg/config-vault/identities.txt');
    } finally {
        $saved[0] === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME='.$saved[0]);
        $saved[1] === false ? putenv('HOME') : putenv('HOME='.$saved[1]);
        unset($_SERVER['XDG_CONFIG_HOME'], $_ENV['XDG_CONFIG_HOME'], $_ENV['HOME']);
        $savedGlobals[0] !== null && ($_SERVER['XDG_CONFIG_HOME'] = $savedGlobals[0]);
        $_SERVER['HOME'] = $savedGlobals[1] ?? ($saved[1] ?: '');
        unlink($dir.'/.env');
        rmdir($dir);
    }
});
