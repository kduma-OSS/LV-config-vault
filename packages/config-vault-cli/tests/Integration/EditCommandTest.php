<?php

declare(strict_types=1);

use App\Commands\EditCommand;
use Illuminate\Support\Facades\Artisan;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Vault;
use Tests\EditorSession;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(fn () => vaultTestSetup());
afterEach(fn () => vaultTestTeardown());

it('registers edit', function (): void {
    expect(array_keys(Artisan::all()))->toContain('edit');
});

it('refuses to start without a vault', function (): void {
    $this->artisan('edit')
        ->expectsOutputToContain('No vault in')
        ->assertFailed();
});

it('validates its options', function (array $option, string $message): void {
    vaultTestKeys('dev');

    $this->artisan('edit', [$option[0] => $option[1]])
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

    $this->artisan('edit', ['--port' => $port])
        ->expectsOutputToContain(sprintf('Vault: cannot listen on 127.0.0.1:%d', $port))
        ->doesntExpectOutputToContain('unexpected error')
        ->assertFailed();

    fclose($blocker);
});

it('opens the browser through a private launcher file, never with the token in an argument', function (): void {
    $base = sys_get_temp_dir().'/vault-edit-'.bin2hex(random_bytes(4));
    mkdir($base.'/vault', 0777, true);
    file_put_contents($base.'/vault/dev.public.key', KeyPair::generate()->publicKey()."\n");
    $log = $base.'/opener.json';

    try {
        $editor = new EditorSession($base.'/vault', __DIR__.'/../Fixtures/edit-server.php', '/', ['--open'], ['VAULT_TEST_OPEN_LOG' => $log]);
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
        foreach (glob($base.'/{vault/{,.}*,.env,opener.json}', GLOB_BRACE) ?: [] as $path) {
            is_file($path) && unlink($path);
        }

        @rmdir($base.'/vault');
        @rmdir($base);
    }
});

it('escapes the URL in the launcher page', function (): void {
    expect(EditCommand::launcherHtml('http://127.0.0.1:1/?a=1&b="x"<'))
        ->toContain('url=http://127.0.0.1:1/?a=1&amp;b=&quot;x&quot;&lt;"');
});

it('reveals one secret of the CLI application only with --reveal and warns about it', function (): void {
    $base = sys_get_temp_dir().'/vault-edit-'.bin2hex(random_bytes(4));
    mkdir($base.'/vault', 0777, true);
    $pair = KeyPair::generate();
    file_put_contents($base.'/vault/dev.public.key', $pair->publicKey()."\n");
    $secret = 'reveal-secret-value-77ab';
    file_put_contents($base.'/vault/dev.env', 'TOKEN='.(new Vault($base.'/vault'))->encrypt('dev', 'TOKEN', $secret)."\n");
    $env = ['VAULT_DECRYPTION_KEY_DEV' => $pair->secretKey()];

    try {
        $plain = new EditorSession($base.'/vault', __DIR__.'/../Fixtures/edit-server.php', '/', ['--no-sign'], $env);
        $plain->login();
        $data = json_decode($plain->get('/api/matrix')['body'], true);
        $plain->post('/api/quit', $data['csrf'], []);
        $plain->process->wait();

        expect($data['reveal'])->toBeFalse()->and($data)->not->toHaveKey('revealKey')
            ->and($data)->not->toHaveKey('signatures')
            ->and($plain->process->getOutput())->not->toContain('Reveal is enabled');

        // signing is on by default: the capability token and the signing block exist, reveal itself stays off
        $signing = new EditorSession($base.'/vault', __DIR__.'/../Fixtures/edit-server.php', '/', [], $env);
        $signing->login();
        $data = json_decode($signing->get('/api/matrix')['body'], true);
        $signing->post('/api/quit', $data['csrf'], []);
        $signing->process->wait();

        expect($data['reveal'])->toBeFalse()->and($data['revealKey'])->toBeString()->and($data['signatures']['enabled'])->toBeTrue();

        $editor = new EditorSession($base.'/vault', __DIR__.'/../Fixtures/edit-server.php', '/', ['--reveal', '--key-ttl=1'], $env);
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
        foreach (glob($base.'/{vault/{,.}*,.env}', GLOB_BRACE) ?: [] as $path) {
            is_file($path) && unlink($path);
        }

        @rmdir($base.'/vault');
        @rmdir($base);
    }
});
