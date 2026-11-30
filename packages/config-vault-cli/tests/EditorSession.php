<?php

declare(strict_types=1);

namespace Tests;

use Symfony\Component\Process\Process;

/** Runs `edit` as a child process and talks to it over a real socket with raw HTTP. */
final class EditorSession
{
    public readonly Process $process;

    public readonly int $port;

    public readonly string $token;

    public string $cookie = '';

    public string $pageKey = '';

    /** Everything the server answered, to assert that no secret was ever sent. */
    public string $transcript = '';

    /**
     * @param  string|null  $binary  Script or PHAR to run, with the command line of the CLI (a test script, e.g. tests/Fixtures/edit-server.php, may stand in); default: the entry script of this checkout
     * @param  list<string>  $options  more options of `edit`, e.g. --reveal
     * @param  array<string, string|false>  $env  added to the environment of the child (false removes a variable)
     */
    public function __construct(string $vaultDirectory, ?string $binary = null, string $cwd = '/', array $options = [], array $env = [])
    {
        $binary ??= dirname(__DIR__).'/config-vault';
        $this->process = new Process([...(Runner::isNative($binary) ? [$binary] : [PHP_BINARY, $binary]), '--no-ansi', '--no-interaction', 'edit', '--idle=1', '--port=0', '--vault-dir='.$vaultDirectory, ...$options], $cwd, $env === [] ? null : $env, null, 60);
        $this->process->start();

        $deadline = microtime(true) + 30;

        while (microtime(true) < $deadline && ! preg_match('#http://127\.0\.0\.1:(\d+)/\?token=([A-Za-z0-9_-]+)#', $this->process->getOutput(), $m)) {
            if (! $this->process->isRunning()) {
                break;
            }

            usleep(50_000);
        }

        if (! isset($m)) {
            throw new \RuntimeException('The editor did not print its URL: '.$this->process->getOutput().$this->process->getErrorOutput());
        }

        $this->port = (int) $m[1];
        $this->token = $m[2];
    }

    public function __destruct()
    {
        if ($this->process->isRunning()) {
            $this->process->stop(1);
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function request(string $method, string $target, array $headers = [], ?string $body = null): array
    {
        $socket = stream_socket_client('tcp://127.0.0.1:'.$this->port, $errno, $error, 10);

        if ($socket === false) {
            throw new \RuntimeException('Cannot connect: '.$error);
        }

        $headers += ['Host' => '127.0.0.1:'.$this->port];

        if ($body !== null) {
            $headers += ['Content-Length' => (string) strlen($body)];
        }

        $raw = $method.' '.$target." HTTP/1.1\r\n";

        foreach ($headers as $name => $value) {
            $raw .= $name.': '.$value."\r\n";
        }

        fwrite($socket, $raw."Connection: close\r\n\r\n".($body ?? ''));
        stream_set_timeout($socket, 10);
        $response = (string) stream_get_contents($socket);
        fclose($socket);
        $this->transcript .= $response;

        [$head, $content] = array_pad(explode("\r\n\r\n", $response, 2), 2, '');
        $lines = explode("\r\n", $head);
        preg_match('#^HTTP/1\.1 (\d{3})#', (string) array_shift($lines), $status);
        $parsed = [];

        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $parsed[strtolower($name)] = trim($value);
        }

        return ['status' => (int) ($status[1] ?? 0), 'headers' => $parsed, 'body' => $content];
    }

    /** Exchanges the one-time token for the session cookie and page key. */
    public function login(): void
    {
        $response = $this->request('GET', '/?token='.$this->token);

        if ($response['status'] !== 200 || ! preg_match('/^(cv_\d+=[^;]+)/', $response['headers']['set-cookie'] ?? '', $m)) {
            throw new \RuntimeException('Token exchange failed with status '.$response['status']);
        }

        $this->cookie = $m[1];
        if (! preg_match('/<meta name="vault-page" content="([A-Za-z0-9_-]+)">/', $response['body'], $page)) {
            throw new \RuntimeException('Editor page did not provide its page key');
        }
        $this->pageKey = $page[1];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    public function get(string $path): array
    {
        return $this->request('GET', $path, ['Cookie' => $this->cookie, 'X-Vault-Page' => $this->pageKey]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function post(string $path, string $csrf, array $payload): array
    {
        return $this->request('POST', $path, [
            'Cookie' => $this->cookie,
            'X-Vault-Page' => $this->pageKey,
            'Content-Type' => 'application/json',
            'X-Vault-CSRF' => $csrf,
        ], json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
