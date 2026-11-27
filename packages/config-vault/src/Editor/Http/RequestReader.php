<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor\Http;

use KDuma\ConfigVault\Editor\EditorOptions;

/**
 * Incremental HTTP/1.1 request parser: feed it whatever arrives, it returns the Request once it is complete.
 * Any violation throws an HttpError; the reader is not usable afterwards. Bytes after the end of the request are ignored
 * (every connection serves exactly one request).
 */
final class RequestReader
{
    private const array SINGLE_HEADERS = ['host', 'content-length', 'origin', 'cookie'];

    private string $buffer = '';

    private ?Request $head = null;

    private int $length = 0;

    private bool $failed = false;

    public function __construct(private readonly EditorOptions $options) {}

    public function feed(#[\SensitiveParameter] string $bytes): ?Request
    {
        if ($this->failed) {
            throw new HttpError(400, 'reader already failed');
        }

        try {
            return $this->consume($bytes);
        } catch (HttpError $e) {
            $this->failed = true;
            $this->buffer = '';

            throw $e;
        }
    }

    private function consume(string $bytes): ?Request
    {
        $this->buffer .= $bytes;

        if ($this->head === null) {
            $end = strpos($this->buffer, "\r\n\r\n");

            if ($end === false) {
                if (strlen($this->buffer) > $this->options->maxHeaderBytes) {
                    throw new HttpError(413, 'header block too large');
                }

                return null;
            }

            if ($end + 4 > $this->options->maxHeaderBytes) {
                throw new HttpError(413, 'header block too large');
            }

            $this->head = $this->parseHead(substr($this->buffer, 0, $end));
            $this->buffer = substr($this->buffer, $end + 4);
        }

        if (strlen($this->buffer) < $this->length) {
            return null;
        }

        $head = $this->head;

        return new Request($head->method, $head->target, $head->path, $head->query, $head->headers, substr($this->buffer, 0, $this->length));
    }

    private function parseHead(string $block): Request
    {
        $lines = explode("\r\n", $block);
        $requestLine = array_shift($lines);

        $parts = explode(' ', $requestLine);

        if (count($parts) !== 3 || preg_match('/\A[A-Z]{1,16}\z/', $parts[0]) !== 1 || preg_match('/\AHTTP\/1\.[01]\z/', $parts[2]) !== 1) {
            throw new HttpError(400, 'malformed request line');
        }

        [$method, $target] = $parts;

        // origin-form only: absolute-form and "*" are rejected; no control characters, no fragment
        if (! str_starts_with($target, '/') || preg_match('/[\x00-\x20\x7F#]/', $target) === 1) {
            throw new HttpError(400, 'bad request target');
        }

        $headers = [];

        foreach ($lines as $line) {
            if ($line === '' || $line[0] === ' ' || $line[0] === "\t") {
                throw new HttpError(400, 'obsolete line folding or empty header line');
            }

            $colon = strpos($line, ':');

            if ($colon === false || preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', substr($line, 0, $colon)) !== 1) {
                throw new HttpError(400, 'malformed header line');
            }

            $name = strtolower(substr($line, 0, $colon));
            $value = trim(substr($line, $colon + 1), " \t");

            if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                throw new HttpError(400, 'control character in header value');
            }

            if (isset($headers[$name])) {
                if (in_array($name, self::SINGLE_HEADERS, true)) {
                    throw new HttpError(400, 'duplicate header');
                }

                $headers[$name] .= ', '.$value;
            } else {
                $headers[$name] = $value;
            }
        }

        if (isset($headers['transfer-encoding'])) {
            throw new HttpError(501, 'transfer-encoding is not supported');
        }

        if (! in_array($method, ['GET', 'POST'], true)) {
            throw new HttpError(405, 'method not allowed');
        }

        $this->length = 0;

        if (isset($headers['content-length'])) {
            if (preg_match('/\A[0-9]{1,15}\z/', $headers['content-length']) !== 1) {
                throw new HttpError(400, 'bad content-length');
            }

            $this->length = (int) $headers['content-length'];

            if ($this->length > $this->options->maxBodyBytes) {
                throw new HttpError(413, 'body too large');
            }
        } elseif ($method === 'POST') {
            throw new HttpError(411, 'content-length required');
        }

        $question = strpos($target, '?');
        $path = $question === false ? $target : substr($target, 0, $question);

        return new Request($method, $target, $path, $question === false ? [] : self::parseQuery(substr($target, $question + 1)), $headers);
    }

    /**
     * @return array<string, string>
     */
    private static function parseQuery(string $query): array
    {
        $result = [];

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = rawurldecode(str_replace('+', ' ', $name));
            $result[$name] ??= rawurldecode(str_replace('+', ' ', $value));
        }

        return $result;
    }
}
