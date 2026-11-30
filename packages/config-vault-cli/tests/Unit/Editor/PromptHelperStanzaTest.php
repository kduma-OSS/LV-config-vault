<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/resources/helper/prompt-helper.php';

use App\PromptHelper\LineReader;

use function App\PromptHelper\encodeStanza;
use function App\PromptHelper\pluginEnvironment;
use function App\PromptHelper\pluginName;
use function App\PromptHelper\readStanza;

/** @return array{args: list<string>, body: string}|false|null */
function stanzaFrom(string $wire): array|false|null
{
    $file = tempnam(sys_get_temp_dir(), 'stanza');
    file_put_contents($file, $wire);
    $stream = fopen($file, 'r');

    try {
        return readStanza(new LineReader($stream));
    } finally {
        fclose($stream);
        unlink($file);
    }
}

it('round trips bodies of every interesting size', function (int $size): void {
    $body = $size === 0 ? '' : random_bytes($size);
    $wire = encodeStanza(['file-key', '0'], $body);

    expect(stanzaFrom($wire))->toBe(['args' => ['file-key', '0'], 'body' => $body]);
    $lines = explode("\n", $wire);
    expect(max(array_map('strlen', array_slice($lines, 1, -1))))->toBeLessThanOrEqual(64)
        ->and($wire)->not->toContain('=');
})->with([0, 1, 47, 48, 49, 64, 95, 96, 97, 200]);

it('ends the body with a short line, an empty one when the length is a multiple of 48', function (): void {
    expect(encodeStanza(['done']))->toBe("-> done\n\n")
        ->and(encodeStanza(['msg'], 'a'))->toBe("-> msg\nYQ\n")
        ->and(encodeStanza(['x'], str_repeat('a', 47)))->toBe("-> x\n".rtrim(base64_encode(str_repeat('a', 47)), '=')."\n")
        ->and(encodeStanza(['x'], str_repeat('a', 48)))->toBe("-> x\n".base64_encode(str_repeat('a', 48))."\n\n")
        ->and(encodeStanza(['x'], str_repeat('a', 49)))->toBe("-> x\n".base64_encode(str_repeat('a', 48))."\nYQ\n");
});

it('encodes the responses of the client', function (): void {
    expect(encodeStanza(['ok']))->toBe("-> ok\n\n")
        ->and(encodeStanza(['ok', 'yes']))->toBe("-> ok yes\n\n")
        ->and(encodeStanza(['fail']))->toBe("-> fail\n\n")
        ->and(encodeStanza(['ok'], '1234567'))->toBe("-> ok\nMTIzNDU2Nw\n");
});

it('reads consecutive stanzas and signals the end of the stream', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'stanza');
    file_put_contents($file, encodeStanza(['confirm', 'eWVz', 'bm8'], 'Insert it').encodeStanza(['done']));
    $stream = fopen($file, 'r');
    $reader = new LineReader($stream);

    expect(readStanza($reader))->toBe(['args' => ['confirm', 'eWVz', 'bm8'], 'body' => 'Insert it'])
        ->and(readStanza($reader))->toBe(['args' => ['done'], 'body' => ''])
        ->and(readStanza($reader))->toBeNull();

    fclose($stream);
    unlink($file);
});

it('rejects malformed stanzas', function (string $wire): void {
    expect(fn () => stanzaFrom($wire))->toThrow(RuntimeException::class);
})->with(['no arrow' => ["hello\n"], 'truncated body' => ["-> msg\n".str_repeat('A', 64)."\n"], 'bad base64' => ["-> msg\n!!!\n"]]);

it('names the plugin from its path', function (): void {
    expect(pluginName('/usr/bin/age-plugin-yubikey'))->toBe('yubikey')->and(pluginName('/x/odd'))->toBe('odd');
});

it('waits with a timeout and reports the end of a pipe', function (): void {
    [$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $reader = new LineReader($read);
    $started = microtime(true);

    $result = $reader->line(0.2);
    $waited = microtime(true) - $started;

    expect($result)->toBeFalse()
        ->and($waited)->toBeGreaterThan(0.1) // about half the timeout (select may return a little early), and not forever
        ->and($waited)->toBeLessThan(5.0);

    fwrite($write, "one\ntwo");
    fclose($write);

    expect($reader->line(1.0))->toBe('one')->and($reader->line(1.0))->toBe('two')->and($reader->line(1.0))->toBeNull();
});

it('drops the shim directory from the plugin PATH when PATH reaches it through a symlink (macOS /tmp, /var)', function (): void {
    $real = sys_get_temp_dir().'/cv-real-'.bin2hex(random_bytes(4));
    $link = sys_get_temp_dir().'/cv-link-'.bin2hex(random_bytes(4));
    mkdir($real.'/bin', 0700, true);
    symlink($real, $link);
    $path = (string) getenv('PATH');
    putenv('PATH='.$link.'/bin:/usr/bin:/bin');
    putenv('VAULT_PROMPT_SOCKET=/x/s');
    putenv('VAULT_PROMPT_TOKEN=secret');

    try {
        $env = pluginEnvironment(realpath($real).'/bin'); // what __DIR__ gives the helper copy

        expect($env['PATH'])->toBe('/usr/bin:/bin')
            ->and($env)->not->toHaveKey('VAULT_PROMPT_SOCKET')
            ->and($env)->not->toHaveKey('VAULT_PROMPT_TOKEN');
    } finally {
        putenv('PATH='.$path);
        putenv('VAULT_PROMPT_SOCKET');
        putenv('VAULT_PROMPT_TOKEN');
        unlink($link);
        rmdir($real.'/bin');
        rmdir($real);
    }
})->skip(PHP_OS_FAMILY === 'Windows');

it('takes the shim directory from VAULT_PROMPT_SHIMS and keeps it away from the plugin', function (): void {
    $path = (string) getenv('PATH');
    putenv('PATH=/shims/bin:/usr/bin:/bin');
    putenv('VAULT_PROMPT_SHIMS=/shims/bin');

    try {
        $env = pluginEnvironment();

        expect($env['PATH'])->toBe('/usr/bin:/bin')->and($env)->not->toHaveKey('VAULT_PROMPT_SHIMS');
    } finally {
        putenv('PATH='.$path);
        putenv('VAULT_PROMPT_SHIMS');
    }
});
