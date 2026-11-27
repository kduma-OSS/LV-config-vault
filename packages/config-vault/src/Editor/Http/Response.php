<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor\Http;

final readonly class Response
{
    /** Sent on every response, including the ones the server produces before a request exists. */
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'",
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'X-Frame-Options' => 'DENY',
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Cross-Origin-Resource-Policy' => 'same-origin',
    ];

    private const array REASONS = [
        200 => 'OK', 204 => 'No Content', 302 => 'Found', 400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden',
        404 => 'Not Found', 405 => 'Method Not Allowed', 408 => 'Request Timeout', 409 => 'Conflict',
        411 => 'Length Required', 413 => 'Content Too Large', 415 => 'Unsupported Media Type',
        421 => 'Misdirected Request', 422 => 'Unprocessable Content', 431 => 'Request Header Fields Too Large',
        500 => 'Internal Server Error', 501 => 'Not Implemented', 503 => 'Service Unavailable',
    ];

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public int $status,
        public array $headers = [],
        #[\SensitiveParameter] public string $body = '',
    ) {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException('Invalid HTTP status.');
        }

        foreach ($headers as $name => $value) {
            if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', (string) $name) !== 1 || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                throw new \InvalidArgumentException('Invalid HTTP header.');
            }
        }
    }

    /**
     * @param  array<mixed>  $data
     */
    public static function json(int $status, #[\SensitiveParameter] array $data): self
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new self($status, ['Content-Type' => 'application/json; charset=utf-8'], $body);
    }

    public static function text(int $status, #[\SensitiveParameter] string $body): self
    {
        return new self($status, ['Content-Type' => 'text/plain; charset=utf-8'], $body);
    }

    public static function empty(int $status): self
    {
        return new self($status);
    }

    public static function redirect(string $location): self
    {
        return new self(302, ['Location' => $location]);
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = array_filter($this->headers, static fn (string $existing): bool => strcasecmp($existing, $name) !== 0, ARRAY_FILTER_USE_KEY);
        $headers[$name] = $value;

        return new self($this->status, $headers, $this->body);
    }

    /** The same response with the security headers (they replace any header of the same name). */
    public function secure(): self
    {
        $response = $this;

        foreach (self::SECURITY_HEADERS as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $existing => $value) {
            if (strcasecmp($existing, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /** The HTTP/1.1 message: always Content-Length and Connection: close, whatever the headers say. */
    public function toWire(): string
    {
        $head = sprintf("HTTP/1.1 %d %s\r\n", $this->status, self::REASONS[$this->status] ?? 'Status');

        foreach ($this->headers as $name => $value) {
            if (in_array(strtolower($name), ['content-length', 'connection', 'transfer-encoding'], true)) {
                continue;
            }

            $head .= $name.': '.$value."\r\n";
        }

        if ($this->status === 204 || $this->status === 304) {
            return $head."Connection: close\r\n\r\n";
        }

        return $head.'Content-Length: '.strlen($this->body)."\r\nConnection: close\r\n\r\n".$this->body;
    }
}
