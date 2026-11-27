<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor\Http;

final readonly class Request
{
    /**
     * @param  string  $target  raw request target (origin-form)
     * @param  string  $path  target without the query string (not percent-decoded)
     * @param  array<string, string>  $query  percent-decoded; the first occurrence of a name wins
     * @param  array<string, string>  $headers  lower-case name => value; repeated headers are joined with ", "
     *                                          (Host, Content-Length, Origin and Cookie may not repeat at all)
     */
    public function __construct(
        public string $method,
        public string $target,
        public string $path,
        public array $query,
        public array $headers,
        #[\SensitiveParameter] public string $body = '',
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
