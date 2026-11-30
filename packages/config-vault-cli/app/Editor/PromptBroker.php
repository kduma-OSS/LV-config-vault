<?php

declare(strict_types=1);

namespace App\Editor;

use App\Support\Standalone;

/**
 * The editor's end of the prompt helper (resources/helper/prompt-helper.php): a private unix socket the helper connects to, so the questions
 * of an age plugin (PIN, "insert the YubiKey") reach the browser. One broker per key command job. JSON lines, token authenticated.
 *
 * Layout of the private directory (0700): s (the socket, 0600), prompt-helper.php (a copy of the helper) and bin/age-plugin-* (sh shims that
 * run the helper with the real plugin). A native binary has no `php -n`: there the shims run the binary itself with
 * --config-vault-prompt-helper (see the entry script) and no copy of the helper is made. The key command gets the shim directory first on its PATH.
 *
 * POSIX only; elsewhere create() returns null and the feature degrades to the plain key command.
 */
final class PromptBroker
{
    private const MAX_LINE = 65536;

    private const MAX_TEXT = 2000;

    private const KINDS = ['secret', 'public', 'confirm'];

    /** @var resource|null */
    private $server;

    /** @var array<int, array{stream: resource, buffer: string, authed: bool, plugin: string}> */
    private array $connections = [];

    /** @var list<array{id: int, kind: string, source: string, text: string, yes?: string, no?: string, conn: int}> */
    private array $queue = [];

    private int $nextId = 1;

    /** @var list<array{type: string, text: string, source: string}> */
    private array $events = [];

    /** @var array<int, true> connections whose helper reported "waiting for the device" */
    private array $waiting = [];

    private bool $shimmed = false;

    private bool $closed = false;

    /** @param  resource  $server */
    private function __construct(private readonly string $directory, $server, private readonly string $token, private readonly string $program, private readonly bool $standalone)
    {
        $this->server = $server;
    }

    /** Whether a broker can work here: POSIX and a usable executable to run the helper with (PHP, or the native binary). */
    public static function supported(string $os = PHP_OS_FAMILY, string $php = PHP_BINARY): bool
    {
        return $os !== 'Windows' && $os !== '' && $php !== '' && is_file($php) && is_executable($php) && function_exists('stream_socket_server');
    }

    /** @param  string|null  $standalone  path of the native binary when running as one (default: detected), else null */
    public static function create(string $os = PHP_OS_FAMILY, string $php = PHP_BINARY, ?string $temp = null, ?string $standalone = null): ?self
    {
        $standalone ??= Standalone::binary();

        if (! self::supported($os, $standalone ?? $php)) {
            return null;
        }

        $temp = rtrim($temp ?? sys_get_temp_dir(), '/');

        // sockaddr_un is short (104 bytes on macOS): keep the path short
        if (strlen($temp) > 60) {
            $temp = '/tmp';
        }

        $directory = $temp.'/cv-'.bin2hex(random_bytes(4));

        if (! @mkdir($directory, 0700)) {
            return null;
        }

        @chmod($directory, 0700);
        $server = @stream_socket_server('unix://'.$directory.'/s', $errno, $error);

        if ($server === false) {
            self::remove($directory);

            return null;
        }

        @chmod($directory.'/s', 0600);
        stream_set_blocking($server, false);

        if ($standalone === null) {
            $helper = @file_get_contents(dirname(__DIR__, 2).'/resources/helper/prompt-helper.php'); // also works for phar:// paths

            if ($helper === false || file_put_contents($directory.'/prompt-helper.php', $helper) === false) {
                fclose($server);
                self::remove($directory);

                return null;
            }
        }

        return new self($directory, $server, bin2hex(random_bytes(16)), $standalone ?? $php, $standalone !== null);
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * The environment variables the key command needs: PATH with the shim directory first, and where to connect.
     *
     * @param  array<string, string>  $baseEnv  PATH is read from here, else from the process
     * @return array<string, string>
     */
    public function environment(array $baseEnv = []): array
    {
        $path = $baseEnv['PATH'] ?? getenv('PATH');
        $path = is_string($path) ? $path : '';

        if (! $this->shimmed) {
            $this->shimmed = true;
            $this->writeShims($path);
        }

        return [
            'PATH' => $this->directory.'/bin'.($path !== '' ? ':'.$path : ''),
            'VAULT_PROMPT_SOCKET' => $this->directory.'/s',
            'VAULT_PROMPT_TOKEN' => $this->token,
            'VAULT_PROMPT_SHIMS' => $this->directory.'/bin', // __DIR__ of the helper is no help to it inside a binary
        ];
    }

    private function writeShims(string $path): void
    {
        $bin = $this->directory.'/bin';
        @mkdir($bin, 0700);
        $made = [];

        foreach (explode(':', $path) as $dir) {
            if ($dir === '' || ! is_dir($dir)) {
                continue;
            }

            foreach (@scandir($dir) ?: [] as $file) {
                if (isset($made[$file]) || ! preg_match('/\Aage-plugin-[A-Za-z0-9._-]+\z/', $file)) {
                    continue;
                }

                // Only the directory is resolved: the plugin keeps its own name (argv[0]), which a multi-call binary may depend on.
                $directory = realpath($dir);
                $real = $directory === false ? '' : $directory.'/'.$file;

                if ($real === '' || ! is_file($real) || ! is_executable($real)) {
                    continue;
                }

                $run = $this->standalone ? ' --config-vault-prompt-helper' : ' -n '.escapeshellarg($this->directory.'/prompt-helper.php');
                $script = "#!/bin/sh\nexec ".escapeshellarg($this->program).$run.' plugin '.escapeshellarg($real)." \"\$@\"\n";

                if (file_put_contents($bin.'/'.$file, $script) !== false) {
                    chmod($bin.'/'.$file, 0700);
                    $made[$file] = true;
                }
            }
        }
    }

    /** Non-blocking: accepts connections and reads what the helpers sent. */
    public function pump(): void
    {
        if ($this->closed || $this->server === null) {
            return;
        }

        while (true) {
            $read = [$this->server];
            $write = null;
            $except = null;

            if (@stream_select($read, $write, $except, 0) < 1 || ($stream = @stream_socket_accept($this->server, 0)) === false) {
                break;
            }

            stream_set_blocking($stream, false);
            $this->connections[] = ['stream' => $stream, 'buffer' => '', 'authed' => false, 'plugin' => ''];
        }

        foreach (array_keys($this->connections) as $id) {
            $this->read($id);
        }
    }

    private function read(int $id): void
    {
        $connection = &$this->connections[$id];
        $data = fread($connection['stream'], 8192);

        if ($data !== false && $data !== '') {
            $connection['buffer'] .= $data;
        }

        while (($position = strpos($connection['buffer'], "\n")) !== false) {
            $line = substr($connection['buffer'], 0, $position);
            $connection['buffer'] = substr($connection['buffer'], $position + 1);

            if (! $this->handle($id, $line)) {
                $this->drop($id);

                return;
            }
        }

        if (strlen($connection['buffer']) > self::MAX_LINE || ($data === false || ($data === '' && feof($connection['stream'])))) {
            $this->drop($id);
        }
    }

    /** @return bool false drops the connection */
    private function handle(int $id, string $line): bool
    {
        $message = json_decode($line, true, 8);

        if (! is_array($message) || ! is_string($message['type'] ?? null)) {
            return false;
        }

        $connection = &$this->connections[$id];

        if (! $connection['authed']) {
            if ($message['type'] !== 'hello' || ! is_string($message['token'] ?? null) || ! hash_equals($this->token, $message['token'])) {
                return false;
            }

            $connection['authed'] = true;
            $plugin = $message['plugin'] ?? '';
            $connection['plugin'] = is_string($plugin) ? substr($plugin, 0, 64) : '';

            return true;
        }

        $text = isset($message['text']) && is_string($message['text']) ? substr($message['text'], 0, self::MAX_TEXT) : '';

        switch ($message['type']) {
            case 'message':
            case 'error':
                $this->events[] = ['type' => $message['type'], 'text' => $text, 'source' => $connection['plugin']];

                return true;
            case 'waiting':
                $this->waiting[$id] = true;

                return true;
            case 'active':
                unset($this->waiting[$id]);

                return true;
            case 'prompt':
                $kind = $message['kind'] ?? null;

                if (! is_string($kind) || ! in_array($kind, self::KINDS, true)) {
                    return false;
                }

                $prompt = ['id' => $this->nextId++, 'kind' => $kind, 'source' => $connection['plugin'], 'text' => $text, 'conn' => $id];

                foreach (['yes', 'no'] as $label) {
                    if ($kind === 'confirm' && isset($message[$label]) && is_string($message[$label])) {
                        $prompt[$label] = substr($message[$label], 0, 200);
                    }
                }

                unset($this->waiting[$id]);
                $this->queue[] = $prompt;

                return true;
        }

        return true; // unknown events are ignored
    }

    private function drop(int $id): void
    {
        if (isset($this->connections[$id])) {
            @fclose($this->connections[$id]['stream']);
            unset($this->connections[$id]);
        }

        unset($this->waiting[$id]);
        $this->queue = array_values(array_filter($this->queue, static fn (array $p): bool => $p['conn'] !== $id));
    }

    /** The outstanding prompt (the oldest unanswered one), if any. @return array{id: int, kind: string, source: string, text: string, yes?: string, no?: string}|null */
    public function prompt(): ?array
    {
        if ($this->queue === []) {
            return null;
        }

        $prompt = $this->queue[0];
        unset($prompt['conn']);

        return $prompt;
    }

    /**
     * Answers prompt $id: ['value' => string] | ['confirm' => bool] | ['dismiss' => true] | ['fail' => true]. False when it is not the outstanding prompt.
     *
     * @param  array<string, mixed>  $reply
     */
    public function answer(int $id, #[\SensitiveParameter] array $reply): bool
    {
        if ($this->queue === [] || $this->queue[0]['id'] !== $id) {
            return false;
        }

        $connection = $this->queue[0]['conn'];
        array_shift($this->queue);

        $json = json_encode($reply, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        $stream = $this->connections[$connection]['stream'] ?? null;

        if (is_string($json) && $stream !== null) {
            $line = $json."\n";
            @stream_set_blocking($stream, true);
            @stream_set_timeout($stream, 5);
            $written = 0;

            while ($written < strlen($line)) {
                $n = @fwrite($stream, substr($line, $written));

                if ($n === false || $n === 0) {
                    break;
                }

                $written += $n;
            }

            @stream_set_blocking($stream, false);

            if (function_exists('sodium_memzero')) {
                sodium_memzero($line);
            }
        }

        if (is_string($json) && function_exists('sodium_memzero')) {
            sodium_memzero($json);
        }

        return true;
    }

    /** Plugin messages and errors seen so far. @return list<array{type: string, text: string, source: string}> */
    public function events(): array
    {
        return $this->events;
    }

    /** True while a helper reports that its plugin is silent after a secret was given (the person is to touch the device). */
    public function waiting(): bool
    {
        return $this->waiting !== [];
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        foreach ($this->connections as $connection) {
            @fclose($connection['stream']);
        }

        if ($this->server !== null) {
            @fclose($this->server);
            $this->server = null;
        }

        $this->connections = [];
        $this->queue = [];
        $this->waiting = [];
        self::remove($this->directory);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || ! is_dir($path)) {
            @unlink($path); // a file or the socket

            return;
        }

        foreach (@scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path.'/'.$entry);
            }
        }

        @rmdir($path);
    }

    public function __destruct()
    {
        $this->close();
    }
}
