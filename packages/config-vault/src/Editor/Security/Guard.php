<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor\Security;

use KDuma\ConfigVault\Editor\Http\Request;
use KDuma\ConfigVault\Editor\Http\Response;

/**
 * The security boundary in front of the editor application: DNS rebinding (Host), cross-site requests (Origin, SameSite
 * cookie, CSRF header, JSON content type) and other local processes (one-time start token, then a session cookie and a page key).
 */
final class Guard
{
    public const array SECURITY_HEADERS = Response::SECURITY_HEADERS;

    private ?string $token;

    private ?string $session = null;

    private ?string $pageKey = null;

    private ?string $csrf = null;

    /**
     * @param  \Closure(Request, string): Response  $app  receives the request and the CSRF token of the session
     */
    public function __construct(
        private readonly int $port,
        #[\SensitiveParameter] string $token,
        private readonly \Closure $app,
    ) {
        $this->token = $token;
    }

    /** 32 random bytes, base64url without padding. */
    public static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public function cookieName(): string
    {
        return 'cv_'.$this->port;
    }

    public function handle(Request $request): Response
    {
        return $this->check($request)->secure();
    }

    /** Only authenticated API requests count as activity. */
    public function isAuthenticated(Request $request): bool
    {
        return str_starts_with($request->path, '/api/')
            && $this->hostAllowed($request)
            && $this->hasSession($request)
            && $this->hasPageKey($request);
    }

    private function check(Request $request): Response
    {
        if (! $this->hostAllowed($request)) {
            return Response::empty(421);
        }

        $origin = $request->header('origin');

        if ($origin !== null && $origin !== 'http://'.$request->header('host')) {
            return Response::empty(403);
        }

        if ($request->method === 'GET' && $request->path === '/' && isset($request->query['token'])) {
            // the start URL opened again in the browser that already has the session: just drop the token from the address bar
            return $this->hasSession($request) ? Response::redirect('/') : $this->exchange($request, $request->query['token']);
        }

        if (! $this->hasSession($request) || (str_starts_with($request->path, '/api/') && ! $this->hasPageKey($request))) {
            return Response::empty(401);
        }

        if ($request->method === 'POST') {
            $type = strtolower(trim(explode(';', $request->header('content-type') ?? '', 2)[0]));

            if ($type !== 'application/json') {
                return Response::empty(415);
            }

            if (! hash_equals((string) $this->csrf, $request->header('x-vault-csrf') ?? '')) {
                return Response::empty(403);
            }
        }

        return ($this->app)($request, (string) $this->csrf);
    }

    /**
     * A successful exchange answers with the page itself instead of a redirect: a navigation started from a file:// launcher is
     * cross-site, and the browser would withhold the SameSite=Strict cookie from the redirected request.
     */
    private function exchange(Request $request, #[\SensitiveParameter] string $given): Response
    {
        $expected = $this->token;

        if ($expected === null || ! hash_equals($expected, $given)) {
            return Response::empty(403);
        }

        $this->token = null; // single use
        $csrf = self::randomToken();
        $page = ($this->app)(new Request('GET', '/', '/', [], $request->headers), $csrf);

        if ($page->status >= 400) {
            return $page;
        }

        $pageKey = self::randomToken();
        $meta = '<meta name="vault-page" content="'.$pageKey.'">';
        $html = preg_replace('~</head>~i', $meta.'$0', $page->body, 1, $count);
        if ($html === null || $count !== 1) {
            return Response::empty(500);
        }

        $this->session = self::randomToken();
        $this->csrf = $csrf;
        $this->pageKey = $pageKey;

        $page = new Response($page->status, $page->headers, $html);

        return $page->withHeader('Set-Cookie', $this->cookieName().'='.$this->session.'; HttpOnly; SameSite=Strict; Path=/');
    }

    private function hostAllowed(Request $request): bool
    {
        $host = $request->header('host');

        return $host === '127.0.0.1:'.$this->port || $host === 'localhost:'.$this->port;
    }

    private function hasPageKey(Request $request): bool
    {
        return $this->pageKey !== null && hash_equals($this->pageKey, $request->header('x-vault-page') ?? '');
    }

    private function hasSession(Request $request): bool
    {
        if ($this->session === null) {
            return false;
        }

        $matched = false;

        foreach (explode(';', $request->header('cookie') ?? '') as $pair) {
            $pair = trim($pair, " \t");
            $equals = strpos($pair, '=');

            if ($equals === false || substr($pair, 0, $equals) !== $this->cookieName()) {
                continue;
            }

            $value = substr($pair, $equals + 1);

            if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
                $value = substr($value, 1, -1);
            }

            $matched = hash_equals($this->session, $value) || $matched;
        }

        return $matched;
    }
}
