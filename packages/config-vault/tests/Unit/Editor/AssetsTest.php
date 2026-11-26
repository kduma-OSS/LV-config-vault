<?php

declare(strict_types=1);

use KDuma\ConfigVault\Editor\Assets;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-assets-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    file_put_contents($this->dir.'/index.html', '<h1>x</h1>');
    file_put_contents($this->dir.'/app.js', 'let a;');
    file_put_contents($this->dir.'/app.css', 'a{}');
    file_put_contents(dirname($this->dir).'/composer-'.basename($this->dir).'.json', '{}');
    $this->assets = new Assets($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
    @unlink(dirname($this->dir).'/composer-'.basename($this->dir).'.json');
});

it('serves the three files with their content types', function (): void {
    $index = $this->assets->serve('/');
    $js = $this->assets->serve('/app.js');
    $css = $this->assets->serve('/app.css');

    expect($index->status)->toBe(200)->and($index->body)->toBe('<h1>x</h1>')->and($index->header('Content-Type'))->toBe('text/html; charset=utf-8')
        ->and($js->body)->toBe('let a;')->and($js->header('Content-Type'))->toBe('text/javascript; charset=utf-8')
        ->and($css->body)->toBe('a{}')->and($css->header('Content-Type'))->toBe('text/css; charset=utf-8');
});

it('serves nothing outside the whitelist', function (string $path): void {
    expect($this->assets->handles($path))->toBeFalse()
        ->and($this->assets->serve($path)->status)->toBe(404)
        ->and($this->assets->serve($path)->body)->toBe('');
})->with(['/../composer.json', '/app.js?x', '/APP.JS', '/index.html', '//app.js', '/app.js/', '/%2e%2e/app.js', '/app.css%00', '']);

it('answers 500 without details when a file is missing', function (): void {
    unlink($this->dir.'/app.js');
    $response = $this->assets->serve('/app.js');

    expect($response->status)->toBe(500)->and($response->body)->toBe('{"error":"internal"}');
});

it('reads the bundled files from the default directory', function (): void {
    $default = new Assets;
    $reflection = new ReflectionProperty($default, 'directory');

    expect($reflection->getValue($default))->toBe(dirname(__DIR__, 3).'/resources/editor');
});
