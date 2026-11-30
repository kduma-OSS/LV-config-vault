<?php

declare(strict_types=1);

/*
 * Prompt helper of the config-vault editor: stands between `age` and an age plugin (age-plugin-yubikey, ...) so the plugin's questions
 * (PIN, "insert the YubiKey") can be answered in the editor's browser UI instead of the terminal.
 *
 *   php -n prompt-helper.php plugin <absolute path of the real plugin> <plugin arguments...>
 *
 * The editor puts a tiny `age-plugin-*` shim first on the PATH of the key command; the shim runs this file. It has no dependencies (no
 * autoloader, no extensions beyond the PHP core) because it is copied out of a possible phar and run with `php -n`.
 *
 * Without VAULT_PROMPT_SOCKET/VAULT_PROMPT_TOKEN, with a failing socket or for anything but `--age-plugin=identity-v1` it only runs the real
 * plugin with inherited stdio. Otherwise it proxies the age plugin protocol (C2SP age-plugin): phase 1 (client to plugin) is copied up to
 * `-> done`; in phase 2 (plugin to client) every plugin command gets exactly one client response stanza. `msg`, `request-secret`,
 * `request-public` and `confirm` go to the editor (JSON lines over the unix socket); the rest is forwarded to age untouched. A prompt the
 * person dismisses in the browser is forwarded to age as well (so age may ask in the terminal).
 *
 * Secrets: a typed value only passes through memory of this process; it is never written to stderr or a log.
 */

namespace App\PromptHelper;

/** Buffered, line oriented reader of a stream that can wait with a timeout and watch a second stream for its end. */
final class LineReader
{
    private string $buffer = '';

    private bool $eof = false;

    public bool $watchClosed = false;

    /** @param  resource  $stream */
    public function __construct(private $stream)
    {
        stream_set_blocking($stream, false);
    }

    /**
     * The next line without its "\n"; null at the end of the stream (or when $watch ended); false when $timeout seconds passed without a line.
     *
     * @param  list<resource>  $watch  streams whose end (not their data) stops the wait
     */
    public function line(?float $timeout = null, array $watch = []): string|false|null
    {
        $deadline = $timeout === null ? null : microtime(true) + $timeout;

        while (true) {
            $position = strpos($this->buffer, "\n");

            if ($position !== false) {
                $line = substr($this->buffer, 0, $position);
                $this->buffer = substr($this->buffer, $position + 1);

                return $line;
            }

            if ($this->eof) {
                $rest = $this->buffer;
                $this->buffer = '';

                return $rest !== '' ? $rest : null;
            }

            $read = [$this->stream, ...$watch];

            $write = null;
            $except = null;
            $seconds = null;
            $micro = 0;

            if ($deadline !== null) {
                $left = max(0.0, $deadline - microtime(true));
                $seconds = (int) floor($left);
                $micro = (int) (($left - $seconds) * 1_000_000);
            }

            $ready = @stream_select($read, $write, $except, $seconds, $micro);

            if ($ready === false) {
                $this->eof = true;

                continue;
            }

            if ($ready === 0) {
                return false;
            }

            foreach ($watch as $stream) {
                if (! in_array($stream, $read, true)) {
                    continue;
                }

                $data = fread($stream, 8192);

                if ($data === false || ($data === '' && feof($stream))) {
                    $this->watchClosed = true;

                    return null;
                }
            }

            if (in_array($this->stream, $read, true)) {
                $data = fread($this->stream, 8192);

                if ($data === false || ($data === '' && feof($this->stream))) {
                    $this->eof = true;
                } else {
                    $this->buffer .= $data;
                }
            }
        }
    }
}

/**
 * One stanza: "-> arg arg\n" and a body of standard base64 without padding, wrapped at 64 columns, ended by a line shorter than 64.
 *
 * @param  list<string>  $arguments
 */
function encodeStanza(array $arguments, string $body = ''): string
{
    $text = '-> '.implode(' ', $arguments)."\n";
    $encoded = rtrim(base64_encode($body), '=');
    $lines = $encoded === '' ? [] : str_split($encoded, 64);

    if ($encoded === '' || strlen($encoded) % 64 === 0) {
        $lines[] = '';
    }

    return $text.implode("\n", $lines)."\n";
}

/**
 * Reads one stanza. Null at the end of the stream, false on timeout (only while waiting for its first line).
 *
 * @param  list<resource>  $watch
 * @return array{args: list<string>, body: string}|false|null
 *
 * @throws \RuntimeException on malformed input
 */
function readStanza(LineReader $reader, ?float $timeout = null, array $watch = []): array|false|null
{
    $line = $reader->line($timeout, $watch);

    if ($line === false || $line === null) {
        return $line;
    }

    if (! str_starts_with($line, '-> ')) {
        throw new \RuntimeException('malformed stanza');
    }

    $arguments = explode(' ', substr($line, 3));
    $encoded = '';

    while (true) {
        $part = $reader->line();

        if ($part === null || $part === false) {
            throw new \RuntimeException('truncated stanza');
        }

        $encoded .= $part;

        if (strlen($part) < 64) {
            break;
        }
    }

    $body = base64_decode($encoded, true);

    if ($body === false) {
        throw new \RuntimeException('malformed stanza body');
    }

    return ['args' => $arguments, 'body' => $body];
}

/** @param  resource  $stream */
function writeAll($stream, string $data): bool
{
    $length = strlen($data);
    $written = 0;

    while ($written < $length) {
        $n = @fwrite($stream, substr($data, $written));

        if ($n === false || $n === 0) {
            return false;
        }

        $written += $n;
    }

    return @fflush($stream) !== false;
}

/** The editor's side of the socket: JSON lines. */
final class EditorLink
{
    private bool $dead = false;

    private LineReader $reader;

    /** @param  resource  $socket */
    private function __construct(private $socket)
    {
        $this->reader = new LineReader($socket);
    }

    public static function connect(string $path, string $token, string $plugin): ?self
    {
        $socket = @stream_socket_client('unix://'.$path, $errno, $error, 2.0);

        if ($socket === false) {
            return null;
        }

        $link = new self($socket);
        $link->send(['type' => 'hello', 'token' => $token, 'plugin' => $plugin]);

        return $link->dead ? null : $link;
    }

    /** @param  array<string, mixed>  $event */
    public function send(array $event): void
    {
        if ($this->dead) {
            return;
        }

        $json = json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

        if ($json === false || ! writeAll($this->socket, $json."\n")) {
            $this->dead = true;
        }
    }

    /**
     * Sends a prompt and waits for the answer: ['value' => string] | ['confirm' => bool] | ['dismiss' => true] | ['fail' => true]
     * (['gone' => true] when a $watch stream, the client side, ended meanwhile).
     *
     * @param  array<string, mixed>  $prompt
     * @param  list<resource>  $watch
     * @return array<string, mixed>
     */
    public function ask(array $prompt, array $watch = []): array
    {
        $this->send($prompt);

        if ($this->dead) {
            return ['fail' => true];
        }

        $line = $this->reader->line(null, $watch);

        if (! is_string($line)) {
            if ($this->reader->watchClosed) {
                return ['gone' => true];
            }

            $this->dead = true;

            return ['fail' => true];
        }

        $reply = json_decode($line, true);

        return is_array($reply) ? $reply : ['fail' => true];
    }

    public function alive(): bool
    {
        return ! $this->dead;
    }

    /** @return list<resource> the socket, to notice that the editor went away */
    public function watch(): array
    {
        return $this->dead ? [] : [$this->socket];
    }
}

/** Waits for a finished process and returns its exit code (proc_get_status reports it only once). */
function waitExit($process): int
{
    $code = -1;

    while (true) {
        $status = proc_get_status($process);

        if (! $status['running']) {
            $code = $status['exitcode'];

            break;
        }

        usleep(10_000);
    }

    proc_close($process);

    return $code;
}

/**
 * The environment of the real plugin: without the editor's socket, token and shim directory (VAULT_PROMPT_*) and without the shim
 * directory in PATH (those are for the key command, `age`, only).
 *
 * @return array<string, string>
 */
function pluginEnvironment(?string $shims = null): array
{
    // in a native binary __DIR__ is inside the phar, the editor tells where the shims are
    $given = getenv('VAULT_PROMPT_SHIMS');
    $shims ??= is_string($given) && $given !== '' ? $given : __DIR__.'/bin';
    $env = [];

    foreach (getenv() as $name => $value) {
        if ($name !== 'VAULT_PROMPT_SOCKET' && $name !== 'VAULT_PROMPT_TOKEN' && $name !== 'VAULT_PROMPT_SHIMS') {
            $env[$name] = $value;
        }
    }

    if (isset($env['PATH'])) {
        // compare resolved paths too: on macOS /tmp and /var are symlinks, and __DIR__ is the resolved one
        $target = realpath($shims);
        $env['PATH'] = implode(':', array_filter(explode(':', $env['PATH']), static fn (string $dir): bool => rtrim($dir, '/') !== rtrim($shims, '/')
            && ($target === false || realpath($dir) !== $target)));
    }

    return $env;
}

/** @param  list<string>  $arguments */
function passthrough(string $path, array $arguments): int
{
    $process = @proc_open([$path, ...$arguments], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, pluginEnvironment());

    if (! is_resource($process)) {
        fwrite(STDERR, "prompt-helper: cannot run $path\n");

        return 127;
    }

    return waitExit($process);
}

function pluginName(string $path): string
{
    $name = basename($path);

    return str_starts_with($name, 'age-plugin-') ? substr($name, strlen('age-plugin-')) : $name;
}

/**
 * Proxies the plugin protocol between age (STDIN/STDOUT) and the plugin.
 *
 * @param  list<string>  $arguments
 */
function proxy(string $path, array $arguments, EditorLink $link, float $touchDelay = 1.5): int
{
    $name = pluginName($path);
    $process = @proc_open([$path, ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, null, pluginEnvironment());

    if (! is_resource($process)) {
        fwrite(STDERR, "prompt-helper: cannot run $path\n");

        return 127;
    }

    $toPlugin = $pipes[0];
    $client = new LineReader(STDIN);
    $plugin = new LineReader($pipes[1]);
    $abort = static function () use ($process, $toPlugin, $pipes): int {
        @fclose($toPlugin);
        @fclose($pipes[1]);
        proc_terminate($process);

        $deadline = microtime(true) + 2.0; // a plugin that ignores SIGTERM is killed

        while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
            usleep(10_000);
        }

        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }

        return waitExit($process);
    };

    try {
        // phase 1: client to plugin, up to and including "-> done"
        while (true) {
            $stanza = readStanza($client);

            if (! is_array($stanza)) {
                return $abort() ?: 1;
            }

            writeAll($toPlugin, encodeStanza($stanza['args'], $stanza['body']));

            if ($stanza['args'][0] === 'done') {
                break;
            }
        }

        // phase 2: plugin to client; every command gets one response
        $armed = false; // a secret was just answered: silence from the plugin now means "touch the device"
        $waiting = false;

        $relay = static function (array $stanza) use ($client, $toPlugin): bool {
            writeAll(STDOUT, encodeStanza($stanza['args'], $stanza['body']));
            $response = readStanza($client);

            if (! is_array($response)) {
                return false;
            }

            writeAll($toPlugin, encodeStanza($response['args'], $response['body']));

            return true;
        };

        while (true) {
            $stanza = readStanza($plugin, $armed ? $touchDelay : null, [STDIN, ...$link->watch()]); // age going away ends the proxy as well

            if ($stanza === false) {
                $armed = false;
                $waiting = true;
                $link->send(['type' => 'waiting']);

                continue;
            }

            if ($stanza === null) {
                if ($plugin->watchClosed) { // age or the editor went away (cancelled, aborted): stop the plugin
                    return $abort() ?: 1;
                }

                break; // the plugin ended without "done"
            }

            if ($waiting) {
                $waiting = false;
                $link->send(['type' => 'active']);
            }

            $armed = false;
            $command = $stanza['args'][0];
            $text = $stanza['body'];

            if ($command === 'done') {
                writeAll(STDOUT, encodeStanza(['done']));

                break;
            }

            if ($command === 'msg') {
                $link->send(['type' => 'message', 'text' => $text]);
                fwrite(STDERR, 'age-plugin-'.$name.': '.$text."\n");
                writeAll($toPlugin, encodeStanza(['ok']));

                continue;
            }

            if ($command === 'error') {
                $link->send(['type' => 'error', 'text' => $text]);
                fwrite(STDERR, 'age-plugin-'.$name.': '.$text."\n");

                if (! $relay($stanza)) {
                    return $abort() ?: 1;
                }

                continue;
            }

            if ($command === 'request-secret' || $command === 'request-public' || $command === 'confirm') {
                $prompt = ['type' => 'prompt', 'kind' => $command === 'confirm' ? 'confirm' : ($command === 'request-secret' ? 'secret' : 'public'), 'text' => $text];

                if ($command === 'confirm') {
                    $prompt['yes'] = base64_decode($stanza['args'][1] ?? '') ?: 'Yes';

                    if (isset($stanza['args'][2])) {
                        $prompt['no'] = base64_decode($stanza['args'][2]);
                    }
                }

                $reply = $link->ask($prompt, [STDIN]);

                if (isset($reply['gone'])) {
                    return $abort() ?: 1;
                }

                if (isset($reply['dismiss'])) {
                    if (! $relay($stanza)) {
                        return $abort() ?: 1;
                    }

                    continue;
                }

                if (isset($reply['value']) && is_string($reply['value']) && $command !== 'confirm') {
                    writeAll($toPlugin, encodeStanza(['ok'], $reply['value']));
                    $armed = $command === 'request-secret';
                } elseif (isset($reply['confirm']) && $command === 'confirm') {
                    writeAll($toPlugin, encodeStanza(['ok', $reply['confirm'] === true ? 'yes' : 'no']));
                } else {
                    writeAll($toPlugin, encodeStanza(['fail']));
                }

                unset($reply); // PHP cannot wipe a string; at least drop the reference

                continue;
            }

            if (! $relay($stanza)) { // file-key, unknown commands, ...
                return $abort() ?: 1;
            }
        }
    } catch (\RuntimeException) {
        return $abort() ?: 1;
    }

    @fclose($toPlugin);
    @fclose($pipes[1]);

    return waitExit($process);
}

/** @param  list<string>  $argv */
function main(array $argv): int
{
    $arguments = array_slice($argv, 3);
    $path = $argv[2] ?? '';

    if (($argv[1] ?? '') !== 'plugin' || $path === '') {
        fwrite(STDERR, "usage: prompt-helper.php plugin <plugin path> [arguments...]\n");

        return 2;
    }

    $socket = getenv('VAULT_PROMPT_SOCKET');
    $token = getenv('VAULT_PROMPT_TOKEN');

    if ($arguments !== ['--age-plugin=identity-v1'] || ! is_string($socket) || $socket === '' || ! is_string($token) || $token === '') {
        return passthrough($path, $arguments);
    }

    $link = EditorLink::connect($socket, $token, pluginName($path));

    return $link === null ? passthrough($path, $arguments) : proxy($path, $arguments, $link);
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(main($_SERVER['argv'] ?? []));
}
