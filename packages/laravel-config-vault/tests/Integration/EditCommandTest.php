<?php

declare(strict_types=1);

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Vault;
use KDuma\LaravelConfigVault\Commands\EditCommand;
use KDuma\LaravelConfigVault\Tests\Integration\EditorSession;

require_once __DIR__.'/VaultCommandTestCase.php';
require_once __DIR__.'/EditorSession.php';

beforeEach(fn () => vaultTestSetup());
afterEach(fn () => vaultTestTeardown());

it('registers vault:edit', function (): void {
    expect(array_keys(Artisan::all()))->toContain('vault:edit');
});

it('refuses to start without a vault', function (): void {
    $this->artisan('vault:edit')
        ->expectsOutputToContain('No vault in')
        ->assertFailed();
});

it('validates its options', function (array $option, string $message): void {
    vaultTestKeys('dev');

    $this->artisan('vault:edit', [$option[0] => $option[1]])
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'idle zero' => [['--idle', '0'], '--idle'],
    'idle text' => [['--idle', 'soon'], '--idle'],
    'idle huge' => [['--idle', '9223372036854775807'], '--idle must be a whole number of minutes between 1 and 1440'],
    'idle over a day' => [['--idle', '1441'], '--idle'],
    'port too high' => [['--port', '70000'], '--port'],
    'port negative' => [['--port', '-1'], '--port'],
    'port text' => [['--port', 'http'], '--port'],
    'key ttl zero' => [['--key-ttl', '0'], '--key-ttl'],
    'key ttl huge' => [['--key-ttl', '9223372036854775807'], '--key-ttl'],
    'key ttl over a day' => [['--key-ttl', '1441'], '--key-ttl'],
    'key ttl text' => [['--key-ttl', 'long'], '--key-ttl'],
]);

it('reports a port that is already in use readably', function (): void {
    vaultTestKeys('dev');
    $blocker = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($blocker, false), ':'), 1);

    $this->artisan('vault:edit', ['--port' => $port])
        ->expectsOutputToContain(sprintf('Vault: cannot listen on 127.0.0.1:%d', $port))
        ->doesntExpectOutputToContain('unexpected error')
        ->assertFailed();

    fclose($blocker);
});

it('serves the editor of a Testbench application over a real socket', function (): void {
    $base = sys_get_temp_dir().'/vault-edit-'.bin2hex(random_bytes(4));
    mkdir($base.'/bootstrap/cache', 0777, true);
    mkdir($base.'/vault');
    file_put_contents($base.'/vault/dev.public.key', KeyPair::generate()->publicKey()."\n");
    file_put_contents($base.'/vault/dev.env', "EXISTING=old\n");
    $secret = 'artisan-secret-value-5c1d';

    try {
        $editor = new EditorSession($base);
        $editor->login();

        expect($editor->request('GET', '/api/matrix')['status'])->toBe(401);

        $data = json_decode($editor->get('/api/matrix')['body'], true);
        $etags = [];

        foreach ($data['matrix']['columns'] as $column) {
            $etags[$column['file']] = $column['etag'];
        }

        $changes = [
            ['op' => 'set', 'column' => 'dev', 'name' => 'PLAIN_ONE', 'value' => 'hello', 'mode' => 'literal'],
            ['op' => 'set', 'column' => 'dev', 'name' => 'SECRET_ONE', 'value' => $secret, 'mode' => 'secret'],
        ];

        $save = $editor->post('/api/save', $data['csrf'], ['etags' => $etags, 'changes' => $changes]);
        $file = (string) file_get_contents($base.'/vault/dev.env');

        expect($save['status'])->toBe(200)
            ->and($file)->toContain('PLAIN_ONE=hello')->toContain('SECRET_ONE=vault:')->not->toContain($secret)
            ->and($editor->transcript)->not->toContain($secret)
            ->and($editor->post('/api/quit', $data['csrf'], [])['status'])->toBe(200);

        $editor->process->wait();

        expect($editor->process->getExitCode())->toBe(0)
            ->and($editor->process->getOutput())->toContain('stopped (quit)')->not->toContain($secret);
    } finally {
        foreach (glob($base.'/{vault/{,.}*,bootstrap/cache/*}', GLOB_BRACE) ?: [] as $path) {
            is_file($path) && unlink($path);
        }

        @rmdir($base.'/vault');
        @rmdir($base.'/bootstrap/cache');
        @rmdir($base.'/bootstrap');
        @rmdir($base);
    }
});

it('opens the browser through a private launcher file, never with the token in an argument', function (): void {
    $base = sys_get_temp_dir().'/vault-edit-'.bin2hex(random_bytes(4));
    mkdir($base.'/bootstrap/cache', 0777, true);
    mkdir($base.'/vault');
    file_put_contents($base.'/vault/dev.public.key', KeyPair::generate()->publicKey()."\n");
    $log = $base.'/opener.json';

    try {
        $editor = new EditorSession($base, ['VAULT_TEST_OPEN_LOG' => $log], '--open');
        $deadline = microtime(true) + 10;

        while (! is_file($log) && microtime(true) < $deadline) {
            usleep(50_000);
        }

        $opened = json_decode((string) file_get_contents($log), true);
        $url = 'http://127.0.0.1:'.$editor->port.'/?token='.$editor->token;

        expect($opened['argument'])->toEndWith('/open.html')->not->toContain($editor->token)
            ->and($opened['file_mode'])->toBe(0600)
            ->and($opened['directory_mode'])->toBe(0700)
            ->and($opened['contents'])->toContain('<meta http-equiv="refresh" content="0;url='.htmlspecialchars($url, ENT_QUOTES).'">')
            ->and($opened['contents'])->toContain('<meta name="referrer" content="no-referrer">');

        $editor->login();
        $data = json_decode($editor->get('/api/matrix')['body'], true);
        $editor->post('/api/quit', $data['csrf'], []);
        $editor->process->wait();

        expect($editor->process->getExitCode())->toBe(0)
            ->and(file_exists($opened['argument']))->toBeFalse()
            ->and(is_dir(dirname($opened['argument'])))->toBeFalse();
    } finally {
        foreach (glob($base.'/{vault/{,.}*,bootstrap/cache/*,opener.json}', GLOB_BRACE) ?: [] as $path) {
            is_file($path) && unlink($path);
        }

        @rmdir($base.'/vault');
        @rmdir($base.'/bootstrap/cache');
        @rmdir($base.'/bootstrap');
        @rmdir($base);
    }
});

it('escapes the URL in the launcher page', function (): void {
    expect(EditCommand::launcherHtml('http://127.0.0.1:1/?a=1&b="x"<'))
        ->toContain('url=http://127.0.0.1:1/?a=1&amp;b=&quot;x&quot;&lt;"');
});

it('reveals one secret of a Testbench application only with --reveal and warns about it', function (): void {
    $base = sys_get_temp_dir().'/vault-edit-'.bin2hex(random_bytes(4));
    mkdir($base.'/bootstrap/cache', 0777, true);
    mkdir($base.'/vault');
    $pair = KeyPair::generate();
    file_put_contents($base.'/vault/dev.public.key', $pair->publicKey()."\n");
    $secret = 'reveal-secret-value-77ab';
    file_put_contents($base.'/vault/dev.env', 'TOKEN='.(new Vault($base.'/vault'))->encrypt('dev', 'TOKEN', $secret)."\n");
    $env = ['VAULT_DECRYPTION_KEY_DEV' => $pair->secretKey()];

    try {
        $plain = new EditorSession($base, $env);
        $plain->login();
        $data = json_decode($plain->get('/api/matrix')['body'], true);
        $plain->post('/api/quit', $data['csrf'], []);
        $plain->process->wait();

        expect($data['reveal'])->toBeFalse()->and($data)->not->toHaveKey('revealKey')
            ->and($plain->process->getOutput())->not->toContain('Reveal is enabled');

        $editor = new EditorSession($base, $env, '--reveal', '--key-ttl=1');
        $editor->login();
        $data = json_decode($editor->get('/api/matrix')['body'], true);
        $response = $editor->request('POST', '/api/reveal', [
            'Cookie' => $editor->cookie,
            'X-Vault-Page' => $editor->pageKey,
            'Content-Type' => 'application/json',
            'X-Vault-CSRF' => $data['csrf'],
            'X-Vault-Reveal' => $data['revealKey'],
        ], json_encode(['column' => 'dev', 'name' => 'TOKEN']));

        expect($data['reveal'])->toBeTrue()
            ->and($response['status'])->toBe(200)
            ->and(json_decode($response['body'], true)['value'])->toBe($secret);

        $editor->post('/api/quit', $data['csrf'], []);
        $editor->process->wait();

        expect($editor->process->getOutput())->toContain('Reveal is enabled: secrets can be shown one at a time in the browser.')
            ->not->toContain($secret)->not->toContain($pair->secretKey())
            ->and($editor->process->getErrorOutput())->not->toContain($secret);
    } finally {
        foreach (glob($base.'/{vault/{,.}*,bootstrap/cache/*}', GLOB_BRACE) ?: [] as $path) {
            is_file($path) && unlink($path);
        }

        @rmdir($base.'/vault');
        @rmdir($base.'/bootstrap/cache');
        @rmdir($base.'/bootstrap');
        @rmdir($base);
    }
});
