<?php

declare(strict_types=1);

use KDuma\ConfigVault\Editor\EditorOptions;
use KDuma\ConfigVault\Editor\Http\HttpError;
use KDuma\ConfigVault\Editor\Http\Request;
use KDuma\ConfigVault\Editor\Http\RequestReader;

function readerFor(string $raw, ?EditorOptions $options = null): ?Request
{
    return (new RequestReader($options ?? new EditorOptions))->feed($raw);
}

function readerStatus(string $raw, ?EditorOptions $options = null): int
{
    try {
        readerFor($raw, $options);
    } catch (HttpError $e) {
        return $e->status;
    }

    return 0;
}

it('parses a GET request with query and case-insensitive headers', function (): void {
    $request = readerFor("GET /?token=a%2Bb&x=1&token=second HTTP/1.1\r\nHOST: 127.0.0.1:80\r\nX-Thing:  spaced \t\r\nAccept: a\r\naccept: b\r\n\r\n");

    expect($request)->toBeInstanceOf(Request::class)
        ->and($request->method)->toBe('GET')
        ->and($request->path)->toBe('/')
        ->and($request->target)->toBe('/?token=a%2Bb&x=1&token=second')
        ->and($request->query)->toBe(['token' => 'a+b', 'x' => '1'])
        ->and($request->headers)->toBe(['host' => '127.0.0.1:80', 'x-thing' => 'spaced', 'accept' => 'a, b'])
        ->and($request->header('Host'))->toBe('127.0.0.1:80')
        ->and($request->body)->toBe('');
});

it('can be fed byte by byte, also inside the terminator and the body', function (): void {
    $raw = "POST /api/save HTTP/1.1\r\nHost: h\r\nContent-Length: 5\r\n\r\nhello";
    $reader = new RequestReader(new EditorOptions);
    $request = null;

    foreach (str_split($raw) as $i => $byte) {
        $request = $reader->feed($byte);

        if ($i < strlen($raw) - 1) {
            expect($request)->toBeNull();
        }
    }

    expect($request?->body)->toBe('hello')->and($request->method)->toBe('POST');
});

it('waits for the full body and ignores bytes after it', function (): void {
    $reader = new RequestReader(new EditorOptions);

    expect($reader->feed("POST / HTTP/1.1\r\nContent-Length: 4\r\n\r\nab"))->toBeNull()
        ->and($reader->feed('cdEXTRA')?->body)->toBe('abcd');
});

it('answers errors with the right status', function (string $raw, int $status): void {
    expect(readerStatus($raw))->toBe($status);
})->with([
    'missing content-length on POST' => ["POST / HTTP/1.1\r\nHost: h\r\n\r\n", 411],
    'transfer-encoding' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n", 501],
    'transfer-encoding with content-length' => ["POST / HTTP/1.1\r\nTransfer-Encoding: chunked\r\nContent-Length: 1\r\n\r\n", 501],
    'method' => ["PUT / HTTP/1.1\r\nContent-Length: 0\r\n\r\n", 405],
    'garbage request line' => ["hello\r\n\r\n", 400],
    'two parts' => ["GET /\r\n\r\n", 400],
    'four parts' => ["GET / x HTTP/1.1\r\n\r\n", 400],
    'lower-case method' => ["get / HTTP/1.1\r\n\r\n", 400],
    'http/2' => ["GET / HTTP/2.0\r\n\r\n", 400],
    'absolute-form' => ["GET http://127.0.0.1/ HTTP/1.1\r\n\r\n", 400],
    'asterisk' => ["GET * HTTP/1.1\r\n\r\n", 400],
    'no leading slash' => ["GET index HTTP/1.1\r\n\r\n", 400],
    'fragment' => ["GET /#x HTTP/1.1\r\n\r\n", 400],
    'bare LF in request line' => ["GET /\n HTTP/1.1\r\n\r\n", 400],
    'bare LF in header' => ["GET / HTTP/1.1\r\nA: b\nC: d\r\n\r\n", 400],
    'bare CR in header' => ["GET / HTTP/1.1\r\nA: b\rC: d\r\n\r\n", 400],
    'NUL in header value' => ["GET / HTTP/1.1\r\nA: b\0c\r\n\r\n", 400],
    'obs-fold' => ["GET / HTTP/1.1\r\nA: b\r\n c\r\n\r\n", 400],
    'obs-fold with tab' => ["GET / HTTP/1.1\r\nA: b\r\n\tc\r\n\r\n", 400],
    'header without colon' => ["GET / HTTP/1.1\r\nAbc\r\n\r\n", 400],
    'space before colon' => ["GET / HTTP/1.1\r\nHost : x\r\n\r\n", 400],
    'empty header name' => ["GET / HTTP/1.1\r\n: x\r\n\r\n", 400],
    'duplicate Host' => ["GET / HTTP/1.1\r\nHost: a\r\nhost: b\r\n\r\n", 400],
    'duplicate Content-Length' => ["POST / HTTP/1.1\r\nContent-Length: 1\r\nContent-Length: 1\r\n\r\nx", 400],
    'duplicate Origin' => ["GET / HTTP/1.1\r\nOrigin: a\r\nORIGIN: a\r\n\r\n", 400],
    'duplicate Cookie' => ["GET / HTTP/1.1\r\nCookie: a=b\r\nCookie: c=d\r\n\r\n", 400],
    'content-length with sign' => ["POST / HTTP/1.1\r\nContent-Length: +1\r\n\r\nx", 400],
    'content-length with comma' => ["POST / HTTP/1.1\r\nContent-Length: 1, 1\r\n\r\nx", 400],
    'content-length hex' => ["POST / HTTP/1.1\r\nContent-Length: 0x1\r\n\r\nx", 400],
    'content-length empty' => ["POST / HTTP/1.1\r\nContent-Length:\r\n\r\n", 400],
    'content-length negative' => ["POST / HTTP/1.1\r\nContent-Length: -1\r\n\r\n", 400],
]);

it('enforces the limits with 413 before reading the body', function (): void {
    $options = new EditorOptions(maxHeaderBytes: 64, maxBodyBytes: 10);

    expect(readerStatus("GET / HTTP/1.1\r\nX: ".str_repeat('a', 100)."\r\n\r\n", $options))->toBe(413)
        ->and(readerStatus('GET / HTTP/1.1'.str_repeat('a', 100), $options))->toBe(413) // no terminator yet
        ->and(readerStatus("POST / HTTP/1.1\r\nContent-Length: 11\r\n\r\n", $options))->toBe(413) // decided from the headers alone
        ->and(readerStatus("POST / HTTP/1.1\r\nContent-Length: 99999999999999999999\r\n\r\n", $options))->toBe(400)
        ->and(readerFor("POST / HTTP/1.1\r\nContent-Length: 10\r\n\r\n0123456789", $options)?->body)->toBe('0123456789');
});

it('counts the header limit including the terminator', function (): void {
    $head = "GET / HTTP/1.1\r\n\r\n";

    expect(readerFor($head, new EditorOptions(maxHeaderBytes: strlen($head))))->toBeInstanceOf(Request::class)
        ->and(readerStatus($head, new EditorOptions(maxHeaderBytes: strlen($head) - 1)))->toBe(413);
});

it('is unusable after an error', function (): void {
    $reader = new RequestReader(new EditorOptions);

    expect(fn () => $reader->feed("junk\r\n\r\n"))->toThrow(HttpError::class)
        ->and(fn () => $reader->feed("GET / HTTP/1.1\r\n\r\n"))->toThrow(HttpError::class);
});

it('rejects invalid options', function (array $arguments): void {
    expect(fn () => new EditorOptions(...$arguments))->toThrow(InvalidArgumentException::class);
})->with([
    'port' => [['port' => 65536]],
    'negative port' => [['port' => -1]],
    'idle' => [['idleSeconds' => 0]],
    'timeout' => [['readTimeoutSeconds' => 0]],
    'header' => [['maxHeaderBytes' => 0]],
    'body' => [['maxBodyBytes' => -1]],
    'connections' => [['maxConnections' => 0]],
]);
