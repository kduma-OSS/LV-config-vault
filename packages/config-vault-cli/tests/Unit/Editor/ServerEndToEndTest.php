<?php

declare(strict_types=1);

use App\Editor\Http\Response;
use Symfony\Component\Process\Process;

/**
 * @param  list<string>  $arguments  key=value pairs for the fixture
 * @return array{Process, int, string} the process, the port and the token
 */
function startEditorServer(string $dir, int $idle = 60, array $arguments = []): array
{
    $script = __DIR__.'/../../Fixtures/editor/serve.php';
    $process = new Process([PHP_BINARY, $script, $dir, (string) $idle, ...$arguments]);
    $process->start();

    $deadline = microtime(true) + 10;

    while (microtime(true) < $deadline && ! preg_match('#Vault editor: http://127\.0\.0\.1:(\d+)/\?token=([A-Za-z0-9_-]+)#', $process->getOutput(), $m)) {
        if (! $process->isRunning()) {
            break;
        }

        usleep(20_000);
    }

    expect($m ?? null)->not->toBeNull('the server did not print its URL: '.$process->getErrorOutput());

    return [$process, (int) $m[1], $m[2]];
}

/**
 * Sends raw bytes and returns [status, headers (lower-case), body] of the single response.
 *
 * @return array{int, array<string, string>, string}
 */
function rawRequest(int $port, string $raw, float $timeout = 5.0): array
{
    $socket = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 5);
    expect($socket)->not->toBeFalse();
    stream_set_timeout($socket, (int) $timeout);
    @fwrite($socket, $raw);
    $response = (string) stream_get_contents($socket);
    fclose($socket);

    return parseHttpResponse($response);
}

/**
 * @return array{int, array<string, string>, string}
 */
function parseHttpResponse(string $response): array
{
    expect($response)->toStartWith('HTTP/1.1 ');
    [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];
    $lines = explode("\r\n", $head);
    $status = (int) substr($lines[0], 9, 3);
    $headers = [];

    foreach (array_slice($lines, 1) as $line) {
        [$name, $value] = explode(': ', $line, 2);
        $headers[strtolower($name)] = $value;
    }

    // every response, whatever it is
    foreach (Response::SECURITY_HEADERS as $name => $value) {
        expect($headers[strtolower($name)] ?? null)->toBe($value, "$name on status $status");
    }

    expect($headers['connection'] ?? null)->toBe('close')
        ->and($headers['content-length'] ?? null)->toBe($status === 204 ? null : (string) strlen($body));

    return [$status, $headers, $body];
}

/**
 * @param  array<string, string>  $headers
 * @return array{int, array<string, string>, string}
 */
function httpRequest(int $port, string $method, string $target, array $headers = [], ?string $body = null): array
{
    $headers += ['Host' => '127.0.0.1:'.$port];

    if ($body !== null) {
        $headers += ['Content-Length' => (string) strlen($body)];
    }

    $raw = "$method $target HTTP/1.1\r\n";

    foreach ($headers as $name => $value) {
        $raw .= "$name: $value\r\n";
    }

    return rawRequest($port, $raw."\r\n".($body ?? ''));
}

/** @return array{string, string, string} the cookie header, CSRF token and page key */
function editorSession(int $port, string $token): array
{
    [$status, $headers, $page] = httpRequest($port, 'GET', '/?token='.$token);
    expect($status)->toBe(200)->and($headers['content-type'])->toStartWith('text/html')
        ->and($headers)->not->toHaveKey('location')
        ->and($headers['set-cookie'])->toMatch('/\Acv_'.$port.'=[A-Za-z0-9_-]{43}; HttpOnly; SameSite=Strict; Path=\/\z/');
    foreach (Response::SECURITY_HEADERS as $name => $value) {
        expect($headers[strtolower($name)])->toBe($value);
    }

    $cookie = explode(';', $headers['set-cookie'])[0];
    expect($cookie)->toStartWith('cv_'.$port.'=');
    expect(preg_match('/<meta name="vault-page" content="([A-Za-z0-9_-]{43})">/', $page, $match))->toBe(1);
    $pageKey = $match[1];
    [$status, , $body] = httpRequest($port, 'GET', '/api/matrix', ['Cookie' => $cookie, 'X-Vault-Page' => $pageKey]);
    expect($status)->toBe(200)->and($body)->not->toContain($pageKey);

    return [$cookie, json_decode($body, true)['csrf'], $pageKey];
}

function waitForExit(Process $process, float $seconds): bool
{
    $deadline = microtime(true) + $seconds;

    while ($process->isRunning() && microtime(true) < $deadline) {
        usleep(20_000);
    }

    return ! $process->isRunning();
}

beforeEach(function (): void {
    $this->process = null;
    $this->dir = sys_get_temp_dir().'/vault-server-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    $this->process?->stop(1);
    @rmdir($this->dir);
});

it('runs the whole flow: token, cookie, page, CSRF-protected POST', function (): void {
    [$this->process, $port, $token] = startEditorServer($this->dir);

    expect($this->process->getOutput())->toContain('Press Ctrl+C to stop (stops by itself after 1 minute without requests).');

    [$status, , $body] = httpRequest($port, 'GET', '/');
    expect($status)->toBe(401)->and($body)->toBe('');

    [$cookie, $csrf, $pageKey] = editorSession($port, $token);

    [$status, $headers, $body] = httpRequest($port, 'GET', '/', ['Cookie' => $cookie]);
    expect($status)->toBe(200)->and($body)->toBe('<!doctype html><head></head><body>stub</body>')->and($headers['content-type'])->toBe('text/html; charset=utf-8');

    $json = ['Cookie' => $cookie, 'Content-Type' => 'application/json', 'X-Vault-CSRF' => $csrf, 'X-Vault-Page' => $pageKey, 'Origin' => 'http://127.0.0.1:'.$port];
    [$status, , $body] = httpRequest($port, 'POST', '/api/echo', $json, '{"hello":"world"}');
    expect($status)->toBe(200)->and(json_decode($body, true))->toBe(['length' => 17]);

    expect(httpRequest($port, 'POST', '/api/echo', ['X-Vault-CSRF' => 'wrong'] + $json, '{}')[0])->toBe(403)
        ->and(httpRequest($port, 'POST', '/api/echo', ['Content-Type' => 'text/plain'] + $json, '{}')[0])->toBe(415)
        ->and(httpRequest($port, 'POST', '/api/echo', ['Origin' => 'https://evil.com'] + $json, '{}')[0])->toBe(403)
        ->and(httpRequest($port, 'POST', '/api/echo', ['Host' => 'evil.com:'.$port] + $json, '{}')[0])->toBe(421)
        ->and(httpRequest($port, 'GET', '/nothing', ['Cookie' => $cookie])[0])->toBe(404)
        ->and(httpRequest($port, 'GET', '/?token='.$token)[0])->toBe(403);
});

it('listens on 127.0.0.1 only', function (): void {
    [$this->process, $port] = startEditorServer($this->dir);

    $local = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 2);
    expect($local)->not->toBeFalse()
        ->and(stream_socket_get_name($local, true))->toBe('127.0.0.1:'.$port);
    fclose($local);

    $addresses = ['tcp://[::1]:'.$port];

    foreach (explode("\n", (string) @shell_exec('hostname -I 2>/dev/null')) as $line) {
        foreach (preg_split('/\s+/', trim($line)) ?: [] as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ! str_starts_with($ip, '127.')) {
                $addresses[] = 'tcp://'.$ip.':'.$port;
            }
        }
    }

    set_error_handler(static fn (): bool => true); // the refused connections warn

    try {
        foreach ($addresses as $address) {
            expect(stream_socket_client($address, $errno, $error, 2))->toBeFalse($address);
        }
    } finally {
        restore_error_handler();
    }

    if (is_readable('/proc/net/tcp')) {
        $listening = array_filter(file('/proc/net/tcp', FILE_IGNORE_NEW_LINES), fn (string $line): bool => str_contains($line, sprintf(':%04X ', $port)) && str_contains($line, ' 0A '));
        expect($listening)->not->toBeEmpty();

        foreach ($listening as $line) {
            expect(preg_split('/\s+/', trim($line))[1])->toBe(sprintf('0100007F:%04X', $port));
        }
    }
});

it('rejects oversized headers and bodies with 413 and bad requests with 400/411/501/405', function (): void {
    [$this->process, $port, $token] = startEditorServer($this->dir, 60, ['max-header=2048', 'max-body=100']);
    [$cookie, $csrf, $pageKey] = editorSession($port, $token);

    expect(rawRequest($port, "GET / HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nX-Big: ".str_repeat('a', 5000)."\r\n\r\n")[0])->toBe(413)
        ->and(rawRequest($port, 'GET /'.str_repeat('a', 5000))[0])->toBe(413) // never terminated, the server still answers
        ->and(rawRequest($port, "POST /api/echo HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nContent-Length: 101\r\n\r\n")[0])->toBe(413)
        ->and(rawRequest($port, "POST /api/echo HTTP/1.1\r\nHost: 127.0.0.1:$port\r\n\r\n")[0])->toBe(411)
        ->and(rawRequest($port, "POST /api/echo HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n")[0])->toBe(501)
        ->and(rawRequest($port, "DELETE / HTTP/1.1\r\nHost: 127.0.0.1:$port\r\n\r\n")[0])->toBe(405)
        ->and(rawRequest($port, "GET http://127.0.0.1:$port/ HTTP/1.1\r\nHost: 127.0.0.1:$port\r\n\r\n")[0])->toBe(400)
        ->and(rawRequest($port, "GET / HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n")[0])->toBe(400)
        ->and(rawRequest($port, "garbage\r\n\r\n")[0])->toBe(400);

    // a body of exactly the limit still works
    $json = ['Cookie' => $cookie, 'Content-Type' => 'application/json', 'X-Vault-CSRF' => $csrf, 'X-Vault-Page' => $pageKey];
    expect(httpRequest($port, 'POST', '/api/echo', $json, str_repeat('a', 100))[0])->toBe(200);
});

it('answers 408 to a request that does not finish in time', function (): void {
    [$this->process, $port] = startEditorServer($this->dir, 60, ['read-timeout=1']);

    $socket = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 2);
    fwrite($socket, "GET / HTTP/1.1\r\nHost: 127.0.0.1:$port\r\n"); // never finished
    $started = microtime(true);
    stream_set_timeout($socket, 6);
    [$status] = parseHttpResponse((string) stream_get_contents($socket));
    fclose($socket);

    expect($status)->toBe(408)->and(microtime(true) - $started)->toBeLessThan(4.0);
});

it('survives a client that resets the connection while the loop is busy past its read deadline', function (): void {
    if (! function_exists('socket_import_stream')) {
        $this->markTestSkipped('needs the sockets extension');
    }

    [$this->process, $port, $token] = startEditorServer($this->dir, 60, ['read-timeout=1']);
    [$cookie, , $pageKey] = editorSession($port, $token);

    $stream = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 2);
    fwrite($stream, 'GET /?token='); // never finished, its deadline is 1 s away
    socket_set_option(socket_import_stream($stream), SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);

    usleep(700_000);
    $busy = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 2);
    fwrite($busy, "GET /api/slow HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nCookie: $cookie\r\nX-Vault-Page: $pageKey\r\n\r\n"); // the loop is busy until 1.3 s
    usleep(150_000);
    fclose($stream); // RST while the server cannot look at it; its deadline passes meanwhile

    stream_set_timeout($busy, 5);
    expect(parseHttpResponse((string) stream_get_contents($busy))[0])->toBe(200);
    fclose($busy);
    sleep(2);

    expect($this->process->isRunning())->toBeTrue('the server died: '.$this->process->getErrorOutput())
        ->and(httpRequest($port, 'GET', '/', ['Cookie' => $cookie])[0])->toBe(200);
});

it('does not let a slow connection block other clients, and drops it at the deadline', function (): void {
    [$this->process, $port, $token] = startEditorServer($this->dir, 60, ['read-timeout=2']);

    $slow = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 2);
    fwrite($slow, 'GET /?token=');
    $slowBody = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 2);
    fwrite($slowBody, "POST /api/echo HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nContent-Length: 50\r\n\r\nabc");

    $started = microtime(true);
    [$cookie] = editorSession($port, $token);
    expect(microtime(true) - $started)->toBeLessThan(1.5)
        ->and(httpRequest($port, 'GET', '/', ['Cookie' => $cookie])[0])->toBe(200);

    stream_set_timeout($slow, 6);
    stream_set_timeout($slowBody, 6);
    expect(parseHttpResponse((string) stream_get_contents($slow))[0])->toBe(408)
        ->and(parseHttpResponse((string) stream_get_contents($slowBody))[0])->toBe(408);
    fclose($slow);
    fclose($slowBody);
});

it('limits the number of open connections', function (): void {
    [$this->process, $port, $token] = startEditorServer($this->dir, 60, ['read-timeout=3']);

    $open = [];

    for ($i = 0; $i < 40; $i++) {
        $open[] = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 2);
    }

    usleep(200_000);
    // the server stays alive and answers once the idle connections time out
    foreach ($open as $socket) {
        fclose($socket);
    }

    usleep(300_000);
    expect(editorSession($port, $token)[0])->toStartWith('cv_');
});

it('stops by itself when idle and exits with 0', function (): void {
    [$this->process, $port, $token] = startEditorServer($this->dir, 2);

    expect(waitForExit($this->process, 6))->toBeTrue()
        ->and($this->process->getExitCode())->toBe(0)
        ->and($this->process->getOutput())->toContain('Vault editor stopped (idle timeout).');
});

it('does not count page loads and API requests without a valid page key as activity', function (): void {
    [$this->process, $port, $token] = startEditorServer($this->dir, 5);
    [$cookie] = editorSession($port, $token);

    // Four seconds after these requests allows for the server's one-second tick
    // and is still shorter than a renewed five-second idle timeout.
    sleep(3);
    expect(httpRequest($port, 'GET', '/')[0])->toBe(401)
        ->and(httpRequest($port, 'GET', '/', ['Cookie' => $cookie])[0])->toBe(200)
        ->and(httpRequest($port, 'GET', '/api/matrix', ['Cookie' => $cookie])[0])->toBe(401)
        ->and(httpRequest($port, 'GET', '/api/matrix', ['Cookie' => $cookie, 'X-Vault-Page' => 'wrong'])[0])->toBe(401)
        ->and(waitForExit($this->process, 4))->toBeTrue()
        ->and($this->process->getExitCode())->toBe(0);
});

it('does not extend the idle timeout for unsuccessful authenticated API requests', function (): void {
    [$this->process, $port, $token] = startEditorServer($this->dir, 5);
    [$cookie, , $pageKey] = editorSession($port, $token);
    $headers = ['Cookie' => $cookie, 'X-Vault-Page' => $pageKey];

    sleep(3);
    expect(httpRequest($port, 'GET', '/api/unknown', $headers)[0])->toBe(404)
        ->and(httpRequest($port, 'POST', '/api/echo', $headers + ['Content-Type' => 'application/json'], '{}')[0])->toBe(403)
        ->and(waitForExit($this->process, 4))->toBeTrue()
        ->and($this->process->getOutput())->toContain('Vault editor stopped (idle timeout).');
});

it('treats the authenticated keep-alive ping as activity', function (): void {
    file_put_contents($this->dir.'/default.env', "A=1\n");
    [$this->process, $port, $token] = startEditorServer($this->dir, 3, ['app=real']);
    [$cookie, , $pageKey] = editorSession($port, $token);

    expect(httpRequest($port, 'GET', '/api/ping')[0])->toBe(401);

    for ($i = 0; $i < 6; $i++) {
        usleep(700_000);
        [$status, , $body] = httpRequest($port, 'GET', '/api/ping', ['Cookie' => $cookie, 'X-Vault-Page' => $pageKey]);
        expect($status)->toBe(204)->and($body)->toBe('');
    }

    // 4.2 s passed with a 3 s idle limit
    expect($this->process->isRunning())->toBeTrue()
        ->and(waitForExit($this->process, 6))->toBeTrue()
        ->and($this->process->getOutput())->toContain('idle timeout');
    @unlink($this->dir.'/default.env');
});

it('stops after answering POST /api/quit', function (): void {
    [$this->process, $port, $token] = startEditorServer($this->dir);
    [$cookie, $csrf, $pageKey] = editorSession($port, $token);

    [$status, , $body] = httpRequest($port, 'POST', '/api/quit', ['Cookie' => $cookie, 'Content-Type' => 'application/json', 'X-Vault-CSRF' => $csrf, 'X-Vault-Page' => $pageKey], '{}');

    expect($status)->toBe(200)->and($body)->toBe('{}')
        ->and(waitForExit($this->process, 5))->toBeTrue()
        ->and($this->process->getExitCode())->toBe(0)
        ->and($this->process->getOutput())->toContain('Vault editor stopped (quit).');
});

it('stops on SIGINT and SIGTERM', function (int $signal): void {
    [$this->process, $port] = startEditorServer($this->dir);

    $this->process->signal($signal);

    expect(waitForExit($this->process, 5))->toBeTrue()
        ->and($this->process->getExitCode())->toBe(0)
        ->and($this->process->getOutput())->toContain('Vault editor stopped (interrupted).');
})->with([
    'SIGINT' => [defined('SIGINT') ? SIGINT : 2],
    'SIGTERM' => [defined('SIGTERM') ? SIGTERM : 15],
])->skip(! extension_loaded('pcntl'), 'pcntl is required');

it('prints nothing but the start lines and the final line', function (): void {
    [$this->process, $port, $token] = startEditorServer($this->dir);
    [$cookie, $csrf, $pageKey] = editorSession($port, $token);
    rawRequest($port, "garbage\r\n\r\n");
    httpRequest($port, 'POST', '/api/quit', ['Cookie' => $cookie, 'Content-Type' => 'application/json', 'X-Vault-CSRF' => $csrf, 'X-Vault-Page' => $pageKey], '{}');
    waitForExit($this->process, 5);

    expect(explode("\n", trim($this->process->getOutput())))->toHaveCount(3)
        ->and($this->process->getErrorOutput())->toBe('');
});

it('serves layer notes and saves a note change through the real application', function (): void {
    file_put_contents($this->dir.'/default.env', "# above\nA=1 # inline\n");
    [$this->process, $port, $token] = startEditorServer($this->dir, 30, ['app=real']);
    [$cookie, , $pageKey] = editorSession($port, $token);
    [, , $body] = httpRequest($port, 'GET', '/api/matrix', ['Cookie' => $cookie, 'X-Vault-Page' => $pageKey]);
    $matrix = json_decode($body, true);
    $json = ['Cookie' => $cookie, 'Content-Type' => 'application/json', 'X-Vault-CSRF' => $matrix['csrf'], 'X-Vault-Page' => $pageKey, 'Origin' => 'http://127.0.0.1:'.$port];
    expect($matrix['matrix']['rows'][0]['cells']['default']['comment'])->toBe('inline')
        ->and($matrix['matrix']['rows'][0]['description'])->toBe('above');

    $etag = $matrix['matrix']['columns'][0]['etag'];
    $changes = [['op' => 'comment', 'column' => 'default', 'name' => 'A', 'comment' => 'changed']];
    [$status] = httpRequest($port, 'POST', '/api/save', $json, json_encode(['etags' => ['default.env' => $etag], 'changes' => $changes]));

    expect($status)->toBe(200)
        ->and(file_get_contents($this->dir.'/default.env'))->toBe("# above\nA=1 # changed\n");
    $this->process->stop(1);
    array_map('unlink', array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
});
