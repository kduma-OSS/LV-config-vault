<?php

declare(strict_types=1);

use App\Editor\Assets;
use App\Editor\EditorApi;
use App\Editor\Http\Request;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;

function apiCall(EditorApi $api, string $method, string $path, string $body = ''): array
{
    $response = $api->handle(new Request($method, $path, $path, [], [], $body), 'csrf-token');
    $data = json_decode($response->body, true);

    return [$response->status, is_array($data) ? $data : null, $response];
}

beforeEach(function (): void {
    $root = sys_get_temp_dir().'/vault-api-'.bin2hex(random_bytes(4));
    $this->dir = $root.'/vault';
    mkdir($this->dir, 0775, true);
    $this->pair = KeyPair::generate();
    $this->secret = 'hunter2-'.bin2hex(random_bytes(6));
    $this->write = fn (string $file, string $content) => file_put_contents($this->dir.'/'.$file, $content);
    ($this->write)('.gitignore', implode("\n", Vault::GITIGNORE_PATTERNS)."\n");
    ($this->write)('default.env', "# == Core ==\nAPP=base\nDEBUG=false\n# == Mail ==\nMAIL_HOST=localhost\n");
    ($this->write)('production.env', "APP=prod\n");
    ($this->write)('production.public.key', $this->pair->publicKey());
    $this->api = new EditorApi(new Vault($this->dir));
    $this->etag = fn (string $file): ?string => is_file($this->dir.'/'.$file) ? hash('sha256', (string) file_get_contents($this->dir.'/'.$file)) : null;
    $this->post = fn (string $path, array $body) => apiCall($this->api, 'POST', $path, json_encode($body, JSON_THROW_ON_ERROR));
});

afterEach(function (): void {
    foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
        is_file($file) && unlink($file);
    }
    @rmdir($this->dir);
    @rmdir(dirname($this->dir));
});

it('serves the matrix with csrf, directory and problems', function (): void {
    [$status, $data, $response] = apiCall($this->api, 'GET', '/api/matrix');

    expect($status)->toBe(200)
        ->and($response->header('Content-Type'))->toContain('application/json')
        ->and(array_keys($data))->toBe(['csrf', 'vault', 'matrix', 'problems', 'idleSeconds', 'reveal'])
        ->and($data['idleSeconds'])->toBe(900)
        ->and($data['csrf'])->toBe('csrf-token')
        ->and($data['vault']['directory'])->toBe(basename(dirname($this->dir)).'/vault')
        ->and($data['problems'])->toBe([])
        ->and($data['reveal'])->toBeFalse()
        ->and(array_column($data['matrix']['columns'], 'id'))->toBe(['default', 'production'])
        ->and($data['matrix']['columns'][1]['etag'])->toBe(($this->etag)('production.env'))
        ->and(array_column($data['matrix']['rows'], 'name'))->toBe(['APP', 'DEBUG', 'MAIL_HOST']);
});

it('sets literals, expressions and secrets and removes keys', function (): void {
    [$status, $data] = ($this->post)('/api/save', [
        'etags' => ['production.env' => ($this->etag)('production.env'), 'default.env' => ($this->etag)('default.env')],
        'changes' => [
            ['op' => 'set', 'column' => 'production', 'name' => 'PLAIN', 'value' => 'a b $x'],
            ['op' => 'set', 'column' => 'production', 'name' => 'URL', 'value' => 'https://${APP}.test', 'mode' => 'expression'],
            ['op' => 'set', 'column' => 'production', 'name' => 'API_KEY', 'value' => $this->secret, 'mode' => 'secret'],
            ['op' => 'remove', 'column' => 'default', 'name' => 'DEBUG'],
        ],
    ]);

    expect($status)->toBe(200)
        ->and($data['saved'])->toBe(['production.env', 'default.env']);

    $vault = new Vault($this->dir);
    $entries = $vault->entries('production', null);
    $production = (string) file_get_contents($this->dir.'/production.env');

    expect($production)->toContain('URL="https://${APP}.test"')
        ->and($entries['PLAIN']->rawValue)->toBe('a b $x')
        ->and($entries['API_KEY']->encrypted)->toBeTrue()
        ->and($this->pair->open('production', 'API_KEY', $entries['API_KEY']->rawValue))->toBe($this->secret)
        ->and($production)->not->toContain($this->secret)
        ->and(file_get_contents($this->dir.'/default.env'))->not->toContain('DEBUG');
});

it('places new keys after a key, in a section or in a new section', function (): void {
    [$status] = ($this->post)('/api/save', [
        'etags' => ['default.env' => ($this->etag)('default.env')],
        'changes' => [
            ['op' => 'set', 'column' => 'default', 'name' => 'AFTER_APP', 'value' => '1', 'after' => 'APP'],
            ['op' => 'set', 'column' => 'default', 'name' => 'MAIL_PORT', 'value' => '25', 'section' => 'Mail'],
            ['op' => 'set', 'column' => 'default', 'name' => 'REDIS_HOST', 'value' => 'r', 'section' => 'Cache'],
            ['op' => 'set', 'column' => 'default', 'name' => 'REDIS_PORT', 'value' => '6', 'section' => 'Cache'],
        ],
    ]);

    expect($status)->toBe(200)
        ->and(file_get_contents($this->dir.'/default.env'))->toBe(
            "# == Core ==\nAPP=base\nAFTER_APP=1\nDEBUG=false\n# == Mail ==\nMAIL_HOST=localhost\nMAIL_PORT=25\n\n# == Cache ==\nREDIS_HOST=r\nREDIS_PORT=6\n"
        );
});

it('places a new key without section outside the sections', function (): void {
    // no section at all: the end of the file
    ($this->write)('plain.env', "A=1\n");
    [$status] = ($this->post)('/api/save', [
        'etags' => ['default.env' => ($this->etag)('default.env'), 'plain.env' => ($this->etag)('plain.env')],
        'changes' => [['op' => 'set', 'column' => 'plain', 'name' => 'B', 'value' => '2']],
    ]);
    expect($status)->toBe(200)->and(file_get_contents($this->dir.'/plain.env'))->toBe("A=1\nB=2\n");

    // entries above the first section: after the last of them
    ($this->write)('plain.env', "A=1\n# == Cache ==\nC=3\n");
    [$status] = ($this->post)('/api/save', [
        'etags' => ['default.env' => ($this->etag)('default.env'), 'plain.env' => ($this->etag)('plain.env')],
        'changes' => [['op' => 'set', 'column' => 'plain', 'name' => 'B', 'value' => '2']],
    ]);
    expect($status)->toBe(200)->and(file_get_contents($this->dir.'/plain.env'))->toBe("A=1\nB=2\n# == Cache ==\nC=3\n");

    // only sections: before the first one
    ($this->write)('plain.env', "# == Cache ==\nC=3\n");
    [$status] = ($this->post)('/api/save', [
        'etags' => ['default.env' => ($this->etag)('default.env'), 'plain.env' => ($this->etag)('plain.env')],
        'changes' => [['op' => 'set', 'column' => 'plain', 'name' => 'B', 'value' => '2']],
    ]);
    $content = (string) file_get_contents($this->dir.'/plain.env');
    expect($status)->toBe(200)->and($content)->toBe("B=2\n\n# == Cache ==\nC=3\n");
    [, $data] = apiCall($this->api, 'GET', '/api/matrix');
    $row = collect_row($data, 'B');
    expect($row['section'] ?? null)->toBeNull();
});

function collect_row(array $data, string $name): array
{
    foreach ($data['matrix']['rows'] as $row) {
        if ($row['name'] === $name) {
            return $row;
        }
    }

    return [];
}

it('answers the keep-alive ping with an empty 204 and only to GET', function (): void {
    [$status, , $response] = apiCall($this->api, 'GET', '/api/ping');
    expect($status)->toBe(204)->and($response->body)->toBe('');
    expect(apiCall($this->api, 'POST', '/api/ping')[0])->toBe(404);
});

it('previews a diff without writing and reports problems', function (): void {
    $before = file_get_contents($this->dir.'/production.env');
    [$status, $data] = ($this->post)('/api/preview', [
        'etags' => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')],
        'changes' => [['op' => 'set', 'column' => 'production', 'name' => 'NEW', 'value' => '1']],
    ]);

    expect($status)->toBe(200)
        ->and($data['files'][0]['file'])->toBe('production.env')
        ->and($data['files'][0]['diff'])->toContain("--- a/production.env\n+++ b/production.env\n")->toContain('+NEW=1')
        ->and($data['problems'])->toBe([])
        ->and(file_get_contents($this->dir.'/production.env'))->toBe($before);
});

it('answers 409 when a file changed on disk or was created meanwhile', function (): void {
    $etag = ($this->etag)('production.env');
    ($this->write)('production.env', "APP=changed\n");
    $change = ['op' => 'set', 'column' => 'production', 'name' => 'X', 'value' => '1'];

    [$status, $data] = ($this->post)('/api/save', ['etags' => ['default.env' => ($this->etag)('default.env'), 'production.env' => $etag], 'changes' => [$change]]);

    expect($status)->toBe(409)
        ->and($data)->toBe(['error' => 'conflict', 'files' => ['production.env']])
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=changed\n");

    ($this->write)('staging.public.key', $this->pair->publicKey());
    $staging = ['op' => 'set', 'column' => 'staging', 'name' => 'X', 'value' => '1'];
    [$ok] = ($this->post)('/api/save', ['etags' => ['default.env' => ($this->etag)('default.env'), 'staging.env' => null], 'changes' => [$staging]]);
    [$conflict, $data] = ($this->post)('/api/save', ['etags' => ['default.env' => ($this->etag)('default.env'), 'staging.env' => null], 'changes' => [$staging]]);

    expect($ok)->toBe(200)
        ->and($conflict)->toBe(409)
        ->and($data['files'])->toBe(['staging.env']);
});

it('saves despite existing problems and lists them in the preview', function (): void {
    ($this->write)('other.env', "A=1\nA=2\n");
    $body = ['etags' => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], 'changes' => [['op' => 'set', 'column' => 'production', 'name' => 'X', 'value' => '1']]];

    [$status, $data] = ($this->post)('/api/preview', $body);

    expect($status)->toBe(200)->and($data['problems'])->not->toBe([])->and($data['newProblems'])->toBe([]);

    [$status] = ($this->post)('/api/save', $body);

    expect($status)->toBe(200)->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=prod\nX=1\n");
});

it('saves several files at once', function (): void {
    [$status, $data] = ($this->post)('/api/save', [
        'etags' => ['production.env' => ($this->etag)('production.env'), 'default.env' => ($this->etag)('default.env')],
        'changes' => [
            ['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => '1'],
            ['op' => 'set', 'column' => 'default', 'name' => 'B', 'value' => '2'],
            ['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3'],
        ],
    ]);

    expect($status)->toBe(200)
        ->and($data['saved'])->toBe(['production.env', 'default.env'])
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=prod\nA=1\nC=3\n")
        ->and(file_get_contents($this->dir.'/default.env'))->toStartWith("B=2\n# A=\n# C=\n\n# == Core ==\n");
});

it('never puts the plaintext of a secret in any response', function (): void {
    $bodies = [];
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $changes = [['op' => 'set', 'column' => 'production', 'name' => 'API_KEY', 'value' => $this->secret, 'mode' => 'secret']];

    foreach (['/api/preview', '/api/save'] as $path) {
        $bodies[] = ($this->post)($path, ['etags' => $etags, 'changes' => $changes])[2]->body;
        $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    }
    $bodies[] = apiCall($this->api, 'GET', '/api/matrix')[2]->body;
    // failures that carry the value in the request
    $bodies[] = ($this->post)('/api/save', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'default', 'name' => 'K', 'value' => $this->secret, 'mode' => 'secret']]])[2]->body;
    $bodies[] = ($this->post)('/api/save', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'production', 'name' => 'VITE_K', 'value' => $this->secret, 'mode' => 'secret']]])[2]->body;
    $bodies[] = ($this->post)('/api/save', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'production', 'name' => 'lower', 'value' => $this->secret, 'mode' => 'secret']]])[2]->body;
    $bodies[] = ($this->post)('/api/save', ['etags' => [], 'changes' => [['op' => 'set', 'column' => 'production', 'name' => 'K', 'value' => $this->secret, 'mode' => 'secret']]])[2]->body;
    $bodies[] = ($this->post)('/api/save', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'production', 'name' => 'K', 'value' => $this->secret, 'mode' => 'secret', 'bogus' => 1]]])[2]->body;
    $bodies[] = apiCall($this->api, 'POST', '/api/save', '{"changes":[{"value":"'.$this->secret.'"}')[2]->body;

    expect($bodies)->toHaveCount(9);

    foreach ($bodies as $body) {
        expect(str_contains($body, $this->secret))->toBeFalse();
    }
});

it('rejects invalid changes with 422', function (array $change): void {
    [$status, $data] = ($this->post)('/api/save', ['etags' => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], 'changes' => [$change]]);

    expect($status)->toBe(422)->and($data['error'])->toBe('invalid')->and($data['messages'])->toHaveCount(1);
})->with([
    'unknown op' => [['op' => 'rename', 'column' => 'production', 'name' => 'A']],
    'unknown column' => [['op' => 'set', 'column' => 'qa', 'name' => 'A', 'value' => '1']],
    'bad name' => [['op' => 'set', 'column' => 'production', 'name' => 'a-b', 'value' => '1']],
    'secret in default' => [['op' => 'set', 'column' => 'default', 'name' => 'A', 'value' => '1', 'mode' => 'secret']],
    'vault prefix' => [['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => 'vault:v1:x']],
    'remove missing key' => [['op' => 'remove', 'column' => 'production', 'name' => 'NOPE']],
    'after missing key' => [['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => '1', 'after' => 'NOPE']],
    'multiline expression' => [['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => "a\nb", 'mode' => 'expression']],
]);

it('answers 400, 404 and 500', function (): void {
    expect(apiCall($this->api, 'POST', '/api/save', 'not json')[0])->toBe(400)
        ->and(apiCall($this->api, 'POST', '/api/save', 'not json')[1])->toBe(['error' => 'bad_json'])
        ->and(apiCall($this->api, 'POST', '/api/preview', '[1,2]')[0])->toBe(400)
        ->and(apiCall($this->api, 'POST', '/api/preview', '"x"')[0])->toBe(400)
        ->and(apiCall($this->api, 'GET', '/api/nope')[0])->toBe(404)
        ->and(apiCall($this->api, 'GET', '/api/nope')[2]->body)->toBe('')
        ->and(apiCall($this->api, 'GET', '/api/save')[0])->toBe(404)
        ->and(apiCall($this->api, 'POST', '/api/matrix')[0])->toBe(404)
        ->and(apiCall($this->api, 'GET', '/secret')[0])->toBe(404);

    // assets directory without files: 500 without details
    $api = new EditorApi(new Vault($this->dir), null, new Assets(sys_get_temp_dir().'/does-not-exist-'.bin2hex(random_bytes(4))));
    [$status, $data] = apiCall($api, 'GET', '/');
    expect($status)->toBe(500)->and($data)->toBe(['error' => 'internal']);

    // an unexpected exception is a bare 500, its message is not shown
    $api = new EditorApi(new Vault($this->dir), static function (): never {
        throw new RuntimeException('boom '.__FILE__);
    });
    [$status, $data, $response] = apiCall($api, 'POST', '/api/quit');

    expect($status)->toBe(500)->and($data)->toBe(['error' => 'internal'])->and($response->body)->not->toContain('boom');
});

it('calls the quit callback and answers {}', function (): void {
    $quit = false;
    $api = new EditorApi(new Vault($this->dir), function () use (&$quit): void {
        $quit = true;
    });
    $response = apiCall($api, 'POST', '/api/quit')[2];

    expect($response->status)->toBe(200)->and($response->body)->toBe('{}')->and($quit)->toBeTrue();
});

it('serves the assets through the api', function (): void {
    $assets = sys_get_temp_dir().'/vault-api-assets-'.bin2hex(random_bytes(4));
    mkdir($assets);
    file_put_contents($assets.'/index.html', '<html>');
    $api = new EditorApi(new Vault($this->dir), null, new Assets($assets));
    $response = apiCall($api, 'GET', '/')[2];
    unlink($assets.'/index.html');
    rmdir($assets);

    expect($response->status)->toBe(200)->and($response->body)->toBe('<html>')->and($response->header('Content-Type'))->toBe('text/html; charset=utf-8');
});

it('does not read or write through symlinked layer files', function (): void {
    $outside = dirname($this->dir).'/outside.env';
    file_put_contents($outside, "LEAKED_NAME=leaked-value\n");
    symlink('../outside.env', $this->dir.'/staging.env');
    ($this->write)('staging.public.key', $this->pair->publicKey());

    [$status, $data, $response] = apiCall($this->api, 'GET', '/api/matrix');
    $staging = array_values(array_filter($data['matrix']['columns'], static fn (array $c): bool => $c['id'] === 'staging'))[0];

    expect($status)->toBe(200)
        ->and($staging['editable'])->toBeFalse()
        ->and($staging['reason'])->toContain('symbolic link')
        ->and($response->body)->not->toContain('leaked-value')->not->toContain('LEAKED_NAME');

    [$status, $data] = ($this->post)('/api/save', ['etags' => ['default.env' => ($this->etag)('default.env'), 'staging.env' => null], 'changes' => [['op' => 'set', 'column' => 'staging', 'name' => 'X', 'value' => '1']]]);

    expect($status)->toBe(422)->and(file_get_contents($outside))->toBe("LEAKED_NAME=leaked-value\n");

    unlink($this->dir.'/staging.env');
    unlink($this->dir.'/staging.public.key');
    unlink($outside);
});

it('does not reveal through symlinked layer files', function (): void {
    ($this->write)('staging.public.key', $this->pair->publicKey());
    $outside = dirname($this->dir).'/outside.env';
    file_put_contents($outside, 'TOKEN='.(new Vault($this->dir))->encrypt('staging', 'TOKEN', $this->secret)."\n");
    symlink('../outside.env', $this->dir.'/staging.env');
    $keys = new KeyResolver($this->dir, static fn (string $name): ?string => $name === 'VAULT_DECRYPTION_KEY' ? $this->pair->secretKey() : null);
    $api = new EditorApi(new Vault($this->dir), keys: $keys);
    [, $matrix] = apiCall($api, 'GET', '/api/matrix');

    $response = $api->handle(new Request('POST', '/api/reveal', '/api/reveal', [], ['x-vault-reveal' => $matrix['revealKey']], json_encode(['column' => 'staging', 'name' => 'TOKEN'])), 'csrf-token');

    expect($response->status)->toBe(422)->and($response->body)->toContain('symbolic link')->not->toContain($this->secret);

    unlink($this->dir.'/staging.env');
    unlink($this->dir.'/staging.public.key');
    unlink($outside);
});

it('does not leak file content in parse errors', function (): void {
    ($this->write)('production.env', "KEY=hunter2 secret\n");
    [$status, $data] = apiCall($this->api, 'GET', '/api/matrix');
    $production = array_values(array_filter($data['matrix']['columns'], static fn (array $c): bool => $c['id'] === 'production'))[0];

    expect($production['editable'])->toBeFalse()
        ->and($production['reason'])->toContain('production.env')->not->toContain('hunter2')
        ->and(json_encode($data['problems']))->not->toContain('hunter2')
        ->and(json_encode($data['problems']))->toContain('production.env');
});

it('serves the matrix with other layers intact when a value is not valid UTF-8', function (): void {
    ($this->write)('production.env', "APP=prod\nLATIN=caf\xE9\n");
    [$status, $data] = apiCall($this->api, 'GET', '/api/matrix');
    $rows = array_column($data['matrix']['rows'], null, 'name');

    expect($status)->toBe(200)
        ->and($rows['LATIN']['cells']['production']['binary'])->toBeTrue()
        ->and($rows['LATIN']['cells']['production']['value'])->toBeNull()
        ->and($rows['APP']['cells']['production']['value'])->toBe('prod')
        ->and($rows['APP']['cells']['default']['value'])->toBe('base');
});

it('refuses to set or remove a key whose value is not valid UTF-8 and keeps the bytes', function (): void {
    $bytes = "APP=prod\nLATIN=caf\xE9\n";
    ($this->write)('production.env', $bytes);
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

    foreach ([
        ['op' => 'set', 'column' => 'production', 'name' => 'LATIN', 'value' => 'x'],
        ['op' => 'remove', 'column' => 'production', 'name' => 'LATIN'],
    ] as $change) {
        [$status, $data] = ($this->post)('/api/save', ['etags' => $etags, 'changes' => [$change]]);

        expect($status)->toBe(422)
            ->and(implode(' ', $data['messages']))->toContain('LATIN')->toContain('UTF-8');
    }

    expect(file_get_contents($this->dir.'/production.env'))->toBe($bytes);
});

it('previews a change in a file that has a value that is not valid UTF-8', function (): void {
    ($this->write)('production.env', "APP=prod\nLATIN=caf\xE9\n");
    [$status, $data] = ($this->post)('/api/preview', ['etags' => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], 'changes' => [['op' => 'set', 'column' => 'production', 'name' => 'APP', 'value' => 'new']]]);

    expect($status)->toBe(200)
        ->and($data['files'][0]['diff'])->toContain('+APP=new')->toContain("LATIN=caf\u{FFFD}");

    [$status] = ($this->post)('/api/save', ['etags' => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], 'changes' => [['op' => 'set', 'column' => 'production', 'name' => 'APP', 'value' => 'new']]]);

    expect($status)->toBe(200)
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=new\nLATIN=caf\xE9\n");
});

it('adds and removes sections through /api/save', function (): void {
    $etags = ['production.env' => ($this->etag)('production.env'), 'default.env' => ($this->etag)('default.env')];

    [$status] = ($this->post)('/api/save', ['etags' => $etags, 'changes' => [
        ['op' => 'add-section', 'column' => 'production', 'name' => 'Billing'],
        ['op' => 'add-section', 'column' => 'default', 'name' => 'Extras', 'before' => 'Mail'],
    ]]);

    expect($status)->toBe(200)
        ->and(file_get_contents($this->dir.'/production.env'))->toContain('# == Billing ==')
        ->and(file_get_contents($this->dir.'/default.env'))->toMatch('/# == Extras ==\n\n# == Mail ==/');

    $etags = ['production.env' => ($this->etag)('production.env'), 'default.env' => ($this->etag)('default.env')];
    [$status] = ($this->post)('/api/save', ['etags' => $etags, 'changes' => [
        ['op' => 'remove-section', 'column' => 'production', 'name' => 'Billing'],
    ]]);

    expect($status)->toBe(200)
        ->and(file_get_contents($this->dir.'/production.env'))->not->toContain('Billing');
});

it('refuses to remove a section with entries, add an existing one or use bad section fields', function (array $change): void {
    $before = file_get_contents($this->dir.'/default.env');
    [$status, $data] = ($this->post)('/api/save', ['etags' => ['default.env' => ($this->etag)('default.env')], 'changes' => [$change + ['column' => 'default']]]);

    expect($status)->toBe(422)->and($data['error'])->toBe('invalid')
        ->and(file_get_contents($this->dir.'/default.env'))->toBe($before);
})->with([
    'non-empty' => [['op' => 'remove-section', 'name' => 'Mail']],
    'unknown' => [['op' => 'remove-section', 'name' => 'Nope']],
    'existing' => [['op' => 'add-section', 'name' => 'Mail']],
    'invalid name' => [['op' => 'add-section', 'name' => "bad\nname"]],
    'missing name' => [['op' => 'add-section']],
    'unknown field' => [['op' => 'add-section', 'name' => 'X', 'value' => 'y']],
]);

it('exports the matrix as csv without secret values', function (): void {
    ($this->write)('production.env', "APP=prod\nTOKEN=".(new Vault($this->dir))->encrypt('production', 'TOKEN', $this->secret)."\n");
    [$status, , $response] = apiCall($this->api, 'GET', '/api/export.csv');

    expect($status)->toBe(200)
        ->and($response->header('Content-Type'))->toBe('text/csv; charset=utf-8')
        ->and($response->header('Content-Disposition'))->toBe('attachment; filename="vault.csv"')
        ->and($response->body)->toStartWith("section,name,default,default note,production,production note,subsection,heading,description,default disabled,production disabled\r\n")
        ->and($response->body)->toContain("Core,APP,base,,prod,,,,,,\r\n")
        ->and($response->body)->toMatch('/TOKEN,,,encrypted kid=[0-9a-f]{8} fp=[0-9a-f]{8},,,,,,\r\n/')
        ->and($response->body)->not->toContain($this->secret);
});

it('marks values that are not valid UTF-8 in the csv and in a reveal', function (): void {
    ($this->write)('staging.public.key', $this->pair->publicKey());
    ($this->write)('staging.env', "LATIN=caf\xE9\nTOKEN=".(new Vault($this->dir))->encrypt('staging', 'TOKEN', "s\xE9cret")."\n");
    [, , $csv] = apiCall($this->api, 'GET', '/api/export.csv');

    expect($csv->body)->toMatch('/LATIN,,,[^,]*,[^,]*,not UTF-8 fp=[0-9a-f]{8}/');

    $keys = new KeyResolver($this->dir, fn (string $name): ?string => $name === 'VAULT_DECRYPTION_KEY' ? $this->pair->secretKey() : null);
    $api = new EditorApi(new Vault($this->dir), keys: $keys);
    [, $matrix] = apiCall($api, 'GET', '/api/matrix');
    $response = $api->handle(new Request('POST', '/api/reveal', '/api/reveal', [], ['x-vault-reveal' => $matrix['revealKey']], json_encode(['column' => 'staging', 'name' => 'TOKEN'])), 'csrf-token');
    $data = json_decode($response->body, true);

    expect($response->status)->toBe(200)->and($data['notUtf8'])->toBeTrue()->and($data['value'])->toBe("s\u{FFFD}cret");
});

it('exposes the layer note of every cell and the shared description of every row in /api/matrix', function (): void {
    ($this->write)('default.env', "# == Core ==\n# above\nAPP=base # inline\nDEBUG=false\n");
    ($this->write)('production.env', "DEBUG=true # prod only\n");
    [, $data] = apiCall($this->api, 'GET', '/api/matrix');
    $rows = array_column($data['matrix']['rows'], null, 'name');

    expect($rows['APP']['description'])->toBe('above')
        ->and($rows['APP']['section'])->toBe('Core')
        ->and($rows['APP']['cells']['default']['comment'])->toBe('inline')
        ->and($rows['APP']['cells']['production']['state'])->toBe('inherited')
        ->and($rows['APP']['cells']['production']['comment'])->toBe('inline')
        ->and($rows['DEBUG']['cells']['default']['comment'])->toBeNull()
        ->and($rows['DEBUG']['cells']['production']['comment'])->toBe('prod only')
        ->and($data['matrix']['layout']['source'])->toBe('layers')
        ->and($data['matrix']['layout']['etags'])->toBe(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')])
        ->and($rows['DEBUG']['description'])->toBeNull() // an inline comment is only ever a layer note
        ->and($data['matrix']['layout']['inlineCandidates'])->toBe(['DEBUG' => 'prod only'])
        ->and($data['matrix']['layout']['document']['sections'][0]['name'])->toBe('Core');
});

it('previews and saves comment changes, also together with a set of a new key', function (): void {
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

    [$status, $data] = ($this->post)('/api/preview', ['etags' => $etags, 'changes' => [
        ['op' => 'comment', 'column' => 'production', 'name' => 'APP', 'comment' => 'Nazwa aplikacji'],
    ]]);
    expect($status)->toBe(200)
        ->and($data['files'][0]['diff'])->toContain('Nazwa aplikacji')
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=prod\n");

    [$status] = ($this->post)('/api/save', ['etags' => $etags, 'changes' => [
        ['op' => 'comment', 'column' => 'production', 'name' => 'APP', 'comment' => 'Nazwa aplikacji'],
    ]]);
    expect($status)->toBe(200)
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=prod # Nazwa aplikacji\n");

    [, $matrix] = apiCall($this->api, 'GET', '/api/matrix');
    $rows = array_column($matrix['matrix']['rows'], null, 'name');
    expect($rows['APP']['cells']['production']['comment'])->toBe('Nazwa aplikacji');

    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    [$status] = ($this->post)('/api/save', ['etags' => $etags, 'changes' => [
        ['op' => 'set', 'column' => 'production', 'name' => 'NEW_KEY', 'value' => 'v'],
        ['op' => 'comment', 'column' => 'production', 'name' => 'NEW_KEY', 'comment' => 'fresh'],
        ['op' => 'comment', 'column' => 'production', 'name' => 'APP', 'comment' => ''],
    ]]);
    expect($status)->toBe(200)
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=prod\nNEW_KEY=v # fresh\n");
});

it('rejects bad comment changes without echoing the comment text', function (array $changes): void {
    $marker = 'COMMENT-MARKER-'.bin2hex(random_bytes(4));
    $changes = array_map(fn (array $c): array => str_replace('%MARK%', $marker, $c), $changes);
    [$status, $data, $response] = ($this->post)('/api/save', ['etags' => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], 'changes' => $changes]);

    expect($status)->toBe(422)
        ->and($response->body)->not->toContain($marker)
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=prod\n");
})->with([
    'key not in the layer' => [[['op' => 'comment', 'column' => 'production', 'name' => 'NOPE', 'comment' => '%MARK%']]],
    'remove and comment' => [[
        ['op' => 'remove', 'column' => 'production', 'name' => 'APP'],
        ['op' => 'comment', 'column' => 'production', 'name' => 'APP', 'comment' => '%MARK%'],
    ]],
    'control character' => [[['op' => 'comment', 'column' => 'production', 'name' => 'APP', 'comment' => "%MARK%\x07"]]],
    'too many lines' => [[['op' => 'comment', 'column' => 'production', 'name' => 'APP', 'comment' => str_repeat("%MARK%\n", 25)]]],
    'section header lookalike' => [[['op' => 'comment', 'column' => 'production', 'name' => 'APP', 'comment' => '== %MARK% ==']]],
]);

function apiLayoutDocument(): array
{
    return ['version' => 1, 'sections' => [
        ['name' => 'Core', 'note' => 'The *core*', 'items' => [['key' => 'APP', 'description' => "Application\nname"], ['key' => 'DEBUG']]],
        ['name' => 'Mail', 'items' => [['key' => 'MAIL_HOST']]],
    ]];
}

it('saves the structure into every layer and returns a conflict when another client changed one of them', function (): void {
    $etags = fn (): array => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $request = ['etags' => $etags(), 'changes' => [['op' => 'layout', 'document' => apiLayoutDocument()]]];

    [$status, $preview] = ($this->post)('/api/preview', $request);
    expect($status)->toBe(200)->and(array_column($preview['files'], 'file'))->toBe(['default.env', 'production.env']);

    [$status, $data] = ($this->post)('/api/save', $request);

    expect($status)->toBe(200)
        ->and($data['saved'])->toBe(['default.env', 'production.env'])
        ->and($data['matrix']['layout']['document'])->toBe(apiLayoutDocument())
        ->and($data['matrix']['layout']['drift'])->toBe([])
        ->and(file_get_contents($this->dir.'/production.env'))->toContain("# Application\n# name\nAPP=prod\n")
        ->and(file_get_contents($this->dir.'/default.env'))->toContain("# The *core*\n\n# Application\n# name\nAPP=base\n")
        ->and(is_file($this->dir.'/layout.json'))->toBeFalse();

    // the same request again: the etags are stale now
    [$conflict, $data] = ($this->post)('/api/save', $request);
    expect($conflict)->toBe(409)->and($data['files'])->toBe(['default.env', 'production.env']);

    // one stale etag is enough
    $request['etags'] = $etags();
    $request['etags']['production.env'] = str_repeat('0', 64);
    [$conflict, $data] = ($this->post)('/api/save', $request);
    expect($conflict)->toBe(409)->and($data['files'])->toBe(['production.env']);
});

it('asks for the etag of every layer with a structure operation and refuses the retired layout.json etag', function (): void {
    $changes = [['op' => 'layout', 'document' => apiLayoutDocument()]];

    [$status, $data] = ($this->post)('/api/save', ['etags' => ['production.env' => ($this->etag)('production.env')], 'changes' => $changes]);
    expect($status)->toBe(422)->and($data['messages'][0])->toContain('the etag of default.env is missing');

    [$status, $data] = ($this->post)('/api/save', ['etags' => ['layout.json' => null, 'default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], 'changes' => $changes]);
    expect($status)->toBe(422)->and($data['messages'][0])->toContain('layout.json is no longer used')
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=prod\n");
});

it('rejects object-shaped layout lists and inconsistent item discriminators', function (string $document): void {
    [$status, $data] = apiCall(
        $this->api,
        'POST',
        '/api/save',
        '{"etags":{"default.env":null,"production.env":null},"changes":[{"op":"layout","document":'.$document.'}]}',
    );
    expect($status)->toBe(422)
        ->and($data['error'])->toBe('invalid')
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=prod\n");
})->with([
    ['{"version":1,"sections":{"0":{"name":"Storage","items":[]}}}'],
    ['{"version":1,"sections":[{"name":"Storage","items":[{"key":"A","group":"FTP","items":[]}]}]}'],
    ['{"version":1,"sections":[{"name":"Storage","note":"x\u0007","items":[]}]}'],
]);

it('answers 422 and names the key and the file when a layer has a comment that cannot be kept', function (): void {
    ($this->write)('production.env', "# first line\n# second line\nAPP=prod\n");
    $document = apiLayoutDocument();
    $document['sections'][0]['items'][0]['description'] = 'Application';
    ($this->write)('default.env', "# == Core ==\n# Application\nAPP=base\nDEBUG=false\n# == Mail ==\nMAIL_HOST=localhost\n");

    [$status, $data] = ($this->post)('/api/save', [
        'etags' => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')],
        'changes' => [['op' => 'layout', 'document' => $document]],
    ]);

    expect($status)->toBe(422)
        ->and($data['messages'][0])->toContain('APP')->toContain('production.env')
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("# first line\n# second line\nAPP=prod\n");
});

it('keeps the matrix readable while refusing the structure of a vault with a layer that cannot be rewritten', function (): void {
    ($this->write)('production.env', "APP=\"one\ntwo\"\n");
    [$status, $matrix] = apiCall($this->api, 'GET', '/api/matrix');

    expect($status)->toBe(200)
        ->and($matrix['matrix']['layout']['writable'])->toBeFalse()
        ->and($matrix['matrix']['layout']['reason'])->toContain('production.env')
        ->and(array_column($matrix['matrix']['rows'], 'name'))->toContain('APP');

    [$status] = ($this->post)('/api/save', [
        'etags' => $matrix['matrix']['layout']['etags'],
        'changes' => [['op' => 'layout', 'document' => apiLayoutDocument()]],
    ]);

    expect($status)->toBe(422)
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("APP=\"one\ntwo\"\n");
});

it('refuses the structure of a vault with a symlinked layer', function (): void {
    $external = dirname($this->dir).'/external-layer.env';
    file_put_contents($external, "LEAKED_NAME=1\n");
    symlink('../external-layer.env', $this->dir.'/staging.env');

    try {
        [, $matrix, $response] = apiCall($this->api, 'GET', '/api/matrix');
        expect($matrix['matrix']['layout']['writable'])->toBeFalse()
            ->and($response->body)->not->toContain('LEAKED_NAME');

        [$status] = ($this->post)('/api/save', ['etags' => $matrix['matrix']['layout']['etags'], 'changes' => [['op' => 'layout', 'document' => apiLayoutDocument()]]]);
        expect($status)->toBe(422)->and(file_get_contents($external))->toBe("LEAKED_NAME=1\n");
    } finally {
        unlink($this->dir.'/staging.env');
        unlink($external);
    }
});

it('reveals only a valid parked ciphertext with an explicit boolean selector', function (): void {
    $vault = new Vault($this->dir);
    $ciphertext = $vault->encrypt('production', 'TOKEN', $this->secret);
    ($this->write)('production.env', "#~ TOKEN=$ciphertext\n\n#~ BROKEN=vault:invalid\n");
    $keys = new KeyResolver($this->dir, fn (string $name): ?string => $name === 'VAULT_DECRYPTION_KEY' ? $this->pair->secretKey() : null);
    $api = new EditorApi($vault, keys: $keys);
    [, $matrix, $matrixResponse] = apiCall($api, 'GET', '/api/matrix');
    $reveal = fn (array $data) => $api->handle(new Request('POST', '/api/reveal', '/api/reveal', [], ['x-vault-reveal' => $matrix['revealKey']], json_encode($data)), 'csrf-token');
    $selector = ['column' => 'production', 'name' => 'TOKEN'];

    expect($matrixResponse->body)->not->toContain($ciphertext)->not->toContain($this->secret)
        ->and($reveal($selector + ['disabled' => null])->status)->toBe(422)
        ->and($reveal($selector)->status)->toBe(422)
        ->and($reveal(['column' => 'production', 'name' => 'BROKEN', 'disabled' => true])->status)->toBe(422)
        ->and($keys->isResolved('production'))->toBeFalse();

    $response = $reveal($selector + ['disabled' => true]);
    expect($response->status)->toBe(200)
        ->and(json_decode($response->body, true)['value'])->toBe($this->secret);
});

it('lists conversion candidates per layer without adding matrix or CSV rows until conversion', function (): void {
    ($this->write)('production.env', "APP=prod\n# CANDIDATE=original\n# DUPE=first\n# DUPE=second\n");
    [, $matrix] = apiCall($this->api, 'GET', '/api/matrix');
    [, , $csv] = apiCall($this->api, 'GET', '/api/export.csv');

    expect($matrix['matrix']['columns'][1]['commentedCandidates'])->toBe(['CANDIDATE'])
        ->and(array_column($matrix['matrix']['rows'], 'name'))->not->toContain('CANDIDATE', 'DUPE')
        ->and($csv->body)->not->toContain('CANDIDATE', 'DUPE', 'original');

    $save = function (array $ops): void {
        [$status] = ($this->post)('/api/save', [
            'etags' => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')],
            'changes' => array_map(static fn (string $op): array => ['op' => $op, 'column' => 'production', 'name' => 'CANDIDATE'], $ops),
        ]);
        expect($status)->toBe(200);
    };
    $path = $this->dir.'/production.env';

    $save(['convert-commented']);
    expect(file_get_contents($path))->toContain('#~ CANDIDATE=original');
    $save(['enable']);
    expect(file_get_contents($path))->toContain("\nCANDIDATE=original\n")->not->toContain('#~ CANDIDATE');
    $save(['disable', 'remove-disabled']);
    expect(file_get_contents($path))->not->toContain('CANDIDATE');
});
