<?php

declare(strict_types=1);

use App\Editor\Editor;
use App\Editor\EditorOptions;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Vault;
use Symfony\Component\Process\Process;

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 */
function revealServer(string $dir, array $arguments, array $env): Process
{
    $process = new Process([PHP_BINARY, __DIR__.'/../../Fixtures/editor/serve.php', $dir, '60', 'app=real', ...$arguments], null, $env);
    $process->start();
    $deadline = microtime(true) + 10;

    while (microtime(true) < $deadline && ! preg_match('#http://127\.0\.0\.1:\d+/\?token=[A-Za-z0-9_-]+#', $process->getOutput()) && $process->isRunning()) {
        usleep(20_000);
    }

    return $process;
}

/** @return array{status: int, headers: array<string, string>, body: string} */
function revealRequest(int $port, string $method, string $target, array $headers = [], ?string $body = null): array
{
    $socket = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 5);
    $headers += ['Host' => '127.0.0.1:'.$port];

    if ($body !== null) {
        $headers += ['Content-Length' => (string) strlen($body)];
    }

    $raw = "$method $target HTTP/1.1\r\n";

    foreach ($headers as $name => $value) {
        $raw .= "$name: $value\r\n";
    }

    stream_set_timeout($socket, 15);
    fwrite($socket, $raw."\r\n".($body ?? ''));
    $response = (string) stream_get_contents($socket);
    fclose($socket);
    [$head, $content] = array_pad(explode("\r\n\r\n", $response, 2), 2, '');
    $lines = explode("\r\n", $head);
    $parsed = [];

    foreach (array_slice($lines, 1) as $line) {
        [$name, $value] = array_pad(explode(': ', $line, 2), 2, '');
        $parsed[strtolower($name)] = $value;
    }

    return ['status' => (int) substr($lines[0], 9, 3), 'headers' => $parsed, 'body' => $content];
}

/** @return array{port: int, cookie: string, csrf: string, pageKey: string, matrix: array<string, mixed>} logs in and reads the first matrix */
function revealLogin(Process $process): array
{
    preg_match('#http://127\.0\.0\.1:(\d+)/\?token=([A-Za-z0-9_-]+)#', $process->getOutput(), $m);
    $port = (int) $m[1];
    $login = revealRequest($port, 'GET', '/?token='.$m[2]);
    $cookie = explode(';', $login['headers']['set-cookie'])[0];
    expect(preg_match('/<meta name="vault-page" content="([A-Za-z0-9_-]{43})">/', $login['body'], $page))->toBe(1);
    $cookieOnly = revealRequest($port, 'GET', '/api/matrix', ['Cookie' => $cookie]);
    expect($cookieOnly['status'])->toBe(401)->and($cookieOnly['body'])->toBe('');

    $matrix = revealRequest($port, 'GET', '/api/matrix', ['Cookie' => $cookie, 'X-Vault-Page' => $page[1]]);
    $data = json_decode($matrix['body'], true);

    return ['port' => $port, 'cookie' => $cookie, 'csrf' => $data['csrf'], 'pageKey' => $page[1], 'matrix' => $data];
}

/** @param  array<string, string>  $extra */
function revealPost(array $s, string $path, array $payload, array $extra = []): array
{
    return revealRequest($s['port'], 'POST', $path, ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey'], 'Content-Type' => 'application/json', 'X-Vault-CSRF' => $s['csrf']] + $extra, json_encode($payload));
}

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-reveal-'.bin2hex(random_bytes(4));
    $this->dir = $this->root.'/vault';
    mkdir($this->dir, 0777, true);
    $this->pair = KeyPair::generate();
    $this->secret = 'reveal-me-'.bin2hex(random_bytes(8));
    $vault = new Vault($this->dir);
    file_put_contents($this->dir.'/.gitignore', implode("\n", Vault::GITIGNORE_PATTERNS)."\n");
    file_put_contents($this->dir.'/default.env', "APP=base\n");
    file_put_contents($this->dir.'/production.public.key', $this->pair->publicKey());
    file_put_contents($this->dir.'/production.env', "# == Core ==\nPLAIN=visible\nTOKEN=".$vault->encrypt('production', 'TOKEN', $this->secret)."\n");
    file_put_contents($this->dir.'/production.canary.env', "OTHER=1\n");
    $this->process = null;
    $this->keyEnv = ['VAULT_DECRYPTION_KEY_PRODUCTION' => $this->pair->secretKey()];
    $this->stop = function (array $s): void {
        revealPost($s, '/api/quit', []);
        $this->process->wait();
    };
});

afterEach(function (): void {
    $this->process?->stop(1);

    foreach (glob($this->root.'/{vault/{,.}*,*}', GLOB_BRACE) ?: [] as $file) {
        is_file($file) && unlink($file);
    }
    @rmdir($this->dir);
    @rmdir($this->root);
});

it('needs a key resolver to reveal', function (): void {
    expect(fn () => Editor::run(new Vault($this->dir), new EditorOptions(reveal: true), static fn () => null))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => new EditorOptions(keyTtlSeconds: 0))->toThrow(InvalidArgumentException::class);
});

it('answers /api/reveal like an unknown route when reveal is off', function (): void {
    $this->process = revealServer($this->dir, [], $this->keyEnv);
    $s = revealLogin($this->process);
    $reveal = revealPost($s, '/api/reveal', ['column' => 'production', 'name' => 'TOKEN'], ['X-Vault-Reveal' => 'x']);
    $unknown = revealPost($s, '/api/nothing', ['column' => 'production', 'name' => 'TOKEN']);

    expect($reveal['status'])->toBe(404)->and($reveal['body'])->toBe('')
        ->and($unknown['status'])->toBe(404)->and($unknown['body'])->toBe('')
        ->and($s['matrix']['reveal'])->toBeFalse()
        ->and($s['matrix'])->not->toHaveKey('revealKey');
});

it('reveals one own encrypted cell with the one-shot reveal key and leaks it nowhere else', function (): void {
    $this->process = revealServer($this->dir, ['reveal=1'], $this->keyEnv);
    $s = revealLogin($this->process);
    $key = $s['matrix']['revealKey'] ?? null;
    $payload = ['column' => 'production', 'name' => 'TOKEN'];

    expect($s['matrix']['reveal'])->toBeTrue()
        ->and($key)->toMatch('/\A[A-Za-z0-9_-]{43}\z/');

    $again = json_decode(revealRequest($s['port'], 'GET', '/api/matrix', ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey']])['body'], true);
    expect($again['reveal'])->toBeTrue()->and($again)->not->toHaveKey('revealKey');

    $missing = revealPost($s, '/api/reveal', $payload);
    $wrong = revealPost($s, '/api/reveal', $payload, ['X-Vault-Reveal' => str_repeat('a', 43)]);
    $noCsrf = revealRequest($s['port'], 'POST', '/api/reveal', ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey'], 'Content-Type' => 'application/json', 'X-Vault-Reveal' => $key], json_encode($payload));

    expect($missing['status'])->toBe(403)->and($missing['body'])->toBe('')
        ->and($wrong['status'])->toBe(403)->and($wrong['body'])->toBe('')
        ->and($noCsrf['status'])->toBe(403);

    $ok = revealPost($s, '/api/reveal', $payload, ['X-Vault-Reveal' => $key]);

    expect($ok['status'])->toBe(200)
        ->and($ok['headers']['cache-control'])->toBe('no-store')
        ->and(json_decode($ok['body'], true))->toBe(['column' => 'production', 'name' => 'TOKEN', 'value' => $this->secret]);

    foreach ([
        'plain' => ['production', 'PLAIN'],
        'missing' => ['production', 'NOPE'],
        'inherited' => ['production.canary', 'TOKEN'],
        'default' => ['default', 'TOKEN'],
        'unknown column' => ['staging', 'TOKEN'],
    ] as $label => [$column, $name]) {
        $response = revealPost($s, '/api/reveal', ['column' => $column, 'name' => $name], ['X-Vault-Reveal' => $key]);
        expect($response['status'])->toBe(422, $label)->and($response['body'])->not->toContain($this->secret);
    }

    $columns = json_decode(revealRequest($s['port'], 'GET', '/api/matrix', ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey']])['body'], true)['matrix']['columns'];
    $etags = ['default.env' => $columns[0]['etag'], 'production.env' => $columns[1]['etag']];
    $others = [
        revealRequest($s['port'], 'GET', '/api/matrix', ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey']]),
        revealRequest($s['port'], 'GET', '/api/export.csv', ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey']]),
        revealPost($s, '/api/preview', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'production', 'name' => 'NEW', 'value' => 'x']]]),
    ];

    foreach ($others as $response) {
        expect($response['status'])->toBe(200)->and($response['body'])->not->toContain($this->secret);
    }

    ($this->stop)($s);

    expect($this->process->getOutput())->not->toContain($this->secret)->not->toContain($this->pair->secretKey())
        ->and($this->process->getErrorOutput())->not->toContain($this->secret)->not->toContain($this->pair->secretKey());
});

it('answers 422 without values when there is no key', function (): void {
    $this->process = revealServer($this->dir, ['reveal=1'], ['HOME' => $this->root]);
    $s = revealLogin($this->process);
    $response = revealPost($s, '/api/reveal', ['column' => 'production', 'name' => 'TOKEN'], ['X-Vault-Reveal' => $s['matrix']['revealKey']]);
    $body = json_decode($response['body'], true);

    expect($response['status'])->toBe(422)->and($body['error'])->toBe('invalid')
        ->and($body['messages'][0])->toContain('production')
        ->and($response['body'])->not->toContain($this->secret);
});

/** A key command that prompts on stderr, takes a second, counts its runs and prints the key (taken from the environment, not the command line). */
function keyCommandScript(string $root, string $sleep = '1'): string
{
    $script = $root.'/key.sh';
    file_put_contents($script, "#!/bin/sh\necho run >> \"$root/count\"\necho 'Enter PIN:' >&2\nsleep $sleep\nprintf %s \"\$TEST_PRIVATE_KEY\"\n");
    chmod($script, 0700);

    return $script;
}

/** Polls /api/key/status until the job leaves "running"; returns the last status document. */
function revealAwaitJob(array $s, string $job): array
{
    $deadline = microtime(true) + 15;

    do {
        $response = revealPost($s, '/api/key/status', ['job' => $job], ['X-Vault-Reveal' => $s['matrix']['revealKey']]);
        $data = json_decode($response['body'], true);
        usleep(100_000);
    } while (($data['state'] ?? 'running') === 'running' && microtime(true) < $deadline);

    return $data;
}

/** Reveals the TOKEN of production through the async flow when needed: [final status, response]. */
function revealThroughJob(array $s): array
{
    $headers = ['X-Vault-Reveal' => $s['matrix']['revealKey']];
    $response = revealPost($s, '/api/reveal', ['column' => 'production', 'name' => 'TOKEN'], $headers);
    $status = null;

    if ($response['status'] === 202) {
        $status = revealAwaitJob($s, json_decode($response['body'], true)['job']);

        if ($status['state'] === 'done') {
            $response = revealPost($s, '/api/reveal', ['column' => 'production', 'name' => 'TOKEN'], $headers);
        }
    }

    return [$status, $response];
}

it('runs a key command in the background, shows its prompt on stderr and keeps serving', function (): void {
    $env = ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'sh '.keyCommandScript($this->root), 'TEST_PRIVATE_KEY' => $this->pair->secretKey()];
    $this->process = revealServer($this->dir, ['reveal=1'], $env);
    $s = revealLogin($this->process);
    $first = revealPost($s, '/api/reveal', ['column' => 'production', 'name' => 'TOKEN'], ['X-Vault-Reveal' => $s['matrix']['revealKey']]);
    $pending = json_decode($first['body'], true);

    expect($first['status'])->toBe(202)->and($pending['pending'])->toBeTrue()->and($pending['env'])->toBe('production')
        ->and($first['body'])->not->toContain($this->secret)->not->toContain($this->pair->secretKey())
        ->and(revealRequest($s['port'], 'GET', '/api/ping', ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey']])['status'])->toBe(204);

    $final = revealAwaitJob($s, $pending['job']);

    expect($final['state'])->toBe('done')->and($final['log'])->toContain('Enter PIN:');

    $response = revealPost($s, '/api/reveal', ['column' => 'production', 'name' => 'TOKEN'], ['X-Vault-Reveal' => $s['matrix']['revealKey']]);

    expect($response['status'])->toBe(200)
        ->and(json_decode($response['body'], true)['value'])->toBe($this->secret)
        ->and($this->process->getErrorOutput())->toContain('Enter PIN:')
        ->and(revealRequest($s['port'], 'GET', '/api/matrix', ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey']])['status'])->toBe(200);

    ($this->stop)($s);

    expect($this->process->getOutput().$this->process->getErrorOutput())->not->toContain($this->secret)->not->toContain($this->pair->secretKey());
});

it('reports a timed out key command as a failed job and keeps serving', function (): void {
    $env = ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'sh '.keyCommandScript($this->root, '5'), 'TEST_PRIVATE_KEY' => $this->pair->secretKey()];
    $this->process = revealServer($this->dir, ['reveal=1', 'command-timeout=2'], $env);
    $s = revealLogin($this->process);
    [$status, $response] = revealThroughJob($s);

    expect($response['status'])->toBe(202)
        ->and($status['state'])->toBe('failed')
        ->and($status['error']['message'])->toContain('timed out')
        ->and(json_encode($status))->not->toContain($this->secret)->not->toContain($this->pair->secretKey())
        ->and(revealRequest($s['port'], 'GET', '/api/matrix', ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey']])['status'])->toBe(200);
});

it('forgets the key after the TTL, so the key command runs again', function (): void {
    $env = ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'sh '.keyCommandScript($this->root, '0'), 'TEST_PRIVATE_KEY' => $this->pair->secretKey()];
    $this->process = revealServer($this->dir, ['reveal=1', 'key-ttl=2'], $env);
    $s = revealLogin($this->process);
    $reveal = fn (): array => revealThroughJob($s)[1];

    expect($reveal()['status'])->toBe(200)
        ->and($reveal()['status'])->toBe(200)
        ->and(file($this->root.'/count'))->toHaveCount(1);

    sleep(4);

    expect($reveal()['status'])->toBe(200)
        ->and(file($this->root.'/count'))->toHaveCount(2);
});

it('keeps answering while a key command runs (the server is not blocked)', function (): void {
    $env = ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'sleep 3; printf %s '.escapeshellarg($this->pair->secretKey())];
    $this->process = revealServer($this->dir, ['reveal=1'], $env);
    $s = revealLogin($this->process);
    $pending = revealPost($s, '/api/reveal', ['column' => 'production', 'name' => 'TOKEN'], ['X-Vault-Reveal' => $s['matrix']['revealKey']]);
    $started = microtime(true);
    $ping = revealRequest($s['port'], 'GET', '/api/ping', ['Cookie' => $s['cookie'], 'X-Vault-Page' => $s['pageKey']]);

    expect($pending['status'])->toBe(202)
        ->and($ping['status'])->toBe(204)
        ->and(microtime(true) - $started)->toBeLessThan(1.5);

    $job = json_decode($pending['body'], true)['job'];
    $running = json_decode(revealPost($s, '/api/key/status', ['job' => $job], ['X-Vault-Reveal' => $s['matrix']['revealKey']])['body'], true);

    expect($running['state'])->toBe('running')
        ->and(revealAwaitJob($s, $job)['state'])->toBe('done');
});
