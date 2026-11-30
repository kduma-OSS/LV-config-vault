<?php

declare(strict_types=1);

use KDuma\ConfigVault\Editor\Http\Request;
use KDuma\ConfigVault\Editor\Http\Response;
use KDuma\ConfigVault\Editor\Security\Guard;

const GUARD_PORT = 4321;

/**
 * @param  array<string, string>  $headers  lower-case names
 * @param  array<string, string>  $query
 */
function guardRequest(string $method, string $path, array $headers = [], array $query = [], string $body = ''): Request
{
    return new Request($method, $path, $path, $query, ['host' => '127.0.0.1:'.GUARD_PORT] + $headers, $body);
}

/**
 * @return array{Guard, string, list<array{Request, string}>}
 */
function newGuard(): array
{
    $token = Guard::randomToken();
    $calls = new ArrayObject;
    $guard = new Guard(GUARD_PORT, $token, function (Request $request, string $csrf) use ($calls): Response {
        $calls[] = [$request, $csrf];

        return $request->path === '/'
            ? new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<!doctype html><head></head>')
            : Response::json(200, ['csrf' => $csrf]);
    });

    return [$guard, $token, $calls];
}

/** Performs the token exchange and returns [guard, cookie header, csrf, application calls and page key]. */
function loggedIn(): array
{
    [$guard, $token, $calls] = newGuard();
    $response = $guard->handle(guardRequest('GET', '/', [], ['token' => $token]));
    preg_match('/\A(cv_4321=[^;]+);/', $response->header('Set-Cookie'), $m);
    $cookie = $m[1];
    expect(preg_match('/<meta name="vault-page" content="([A-Za-z0-9_-]{43})">/', $response->body, $page))->toBe(1);
    $pageKey = $page[1];
    $csrf = json_decode($guard->handle(guardRequest('GET', '/api/matrix', ['cookie' => $cookie, 'x-vault-page' => $pageKey]))->body, true)['csrf'];

    return [$guard, $cookie, $csrf, $calls, $pageKey];
}

function expectSecureHeaders(Response $response): void
{
    foreach (Response::SECURITY_HEADERS as $name => $value) {
        expect($response->header($name))->toBe($value);
    }

    expect(Response::SECURITY_HEADERS)->toBe(Guard::SECURITY_HEADERS)
        ->and(array_keys(Response::SECURITY_HEADERS))->toBe([
            'Cache-Control', 'Content-Security-Policy', 'X-Content-Type-Options', 'Referrer-Policy',
            'X-Frame-Options', 'Cross-Origin-Opener-Policy', 'Cross-Origin-Resource-Policy',
        ])
        ->and(Response::SECURITY_HEADERS['Content-Security-Policy'])->toBe("default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
}

it('generates 43 character base64url tokens', function (): void {
    $token = Guard::randomToken();

    expect($token)->toMatch('/\A[A-Za-z0-9_-]{43}\z/')->and(Guard::randomToken())->not->toBe($token);
});

it('accepts only the exact Host', function (?string $host, int $status): void {
    [$guard] = newGuard();
    $request = new Request('GET', '/api/matrix', '/api/matrix', [], $host === null ? [] : ['host' => $host]);
    $response = $guard->handle($request);

    expect($response->status)->toBe($status)->and($response->body)->toBe('');
    expectSecureHeaders($response);
})->with([
    'missing' => [null, 421],
    'evil.com' => ['evil.com', 421],
    'evil.com with port' => ['evil.com:4321', 421],
    'no port' => ['127.0.0.1', 421],
    'wrong port' => ['127.0.0.1:4322', 421],
    'ipv6' => ['[::1]:4321', 421],
    'localhost without port' => ['localhost', 421],
    'suffix' => ['127.0.0.1:4321.evil.com', 421],
    'prefix' => ['x127.0.0.1:4321', 421],
    'trailing dot' => ['localhost.:4321', 421],
    'upper-case' => ['LOCALHOST:4321', 421],
    'comma list' => ['127.0.0.1:4321, evil.com', 421],
    'ip' => ['127.0.0.1:4321', 401],
    'localhost' => ['localhost:4321', 401],
]);

it('checks Host before anything else', function (): void {
    [$guard, $token] = newGuard();
    $response = $guard->handle(new Request('GET', '/', '/', ['token' => $token], ['host' => 'evil.com:4321', 'origin' => 'null']));

    expect($response->status)->toBe(421);
    // and the token was not consumed
    expect($guard->handle(guardRequest('GET', '/', [], ['token' => $token]))->status)->toBe(200);
});

it('rejects a foreign or null Origin', function (string $origin): void {
    [$guard, $cookie, , , $pageKey] = loggedIn();
    $response = $guard->handle(guardRequest('GET', '/api/matrix', ['cookie' => $cookie, 'x-vault-page' => $pageKey, 'origin' => $origin]));

    expect($response->status)->toBe(403)->and($response->body)->toBe('');
    expectSecureHeaders($response);
})->with([
    'null' => ['null'],
    'other site' => ['https://evil.com'],
    'other port' => ['http://127.0.0.1:1'],
    'https' => ['https://127.0.0.1:4321'],
    'other host name' => ['http://localhost:4321'], // must equal the Host of this request (127.0.0.1)
    'trailing slash' => ['http://127.0.0.1:4321/'],
    'empty' => [''],
]);

it('accepts the matching Origin and no Origin', function (): void {
    [$guard, $cookie, , , $pageKey] = loggedIn();

    expect($guard->handle(guardRequest('GET', '/api/matrix', ['cookie' => $cookie, 'x-vault-page' => $pageKey, 'origin' => 'http://127.0.0.1:4321']))->status)->toBe(200)
        ->and($guard->handle(new Request('GET', '/api/matrix', '/api/matrix', [], ['host' => 'localhost:4321', 'cookie' => $cookie, 'x-vault-page' => $pageKey, 'origin' => 'http://localhost:4321']))->status)->toBe(200)
        ->and($guard->handle(guardRequest('GET', '/api/matrix', ['cookie' => $cookie, 'x-vault-page' => $pageKey]))->status)->toBe(200);
});

it('exchanges the token for a session cookie exactly once', function (): void {
    [$guard, $token, $calls] = newGuard();

    $response = $guard->handle(guardRequest('GET', '/', [], ['token' => $token]));

    // no redirect: the browser may withhold the SameSite=Strict cookie from a redirect after a cross-site navigation
    expect($response->status)->toBe(200)
        ->and($response->header('Location'))->toBeNull()
        ->and($response->header('Set-Cookie'))->toMatch('/\Acv_4321=[A-Za-z0-9_-]{43}; HttpOnly; SameSite=Strict; Path=\/\z/')
        ->and($calls)->toHaveCount(1)
        ->and($calls[0][0]->method.' '.$calls[0][0]->path)->toBe('GET /')
        ->and($calls[0][0]->query)->toBe([])
        ->and($response->body)->toMatch('/<meta name="vault-page" content="[A-Za-z0-9_-]{43}">/')
        ->and($response->body)->not->toContain($calls[0][1]);
    expectSecureHeaders($response);

    $again = $guard->handle(guardRequest('GET', '/', [], ['token' => $token]));
    expect($again->status)->toBe(403)->and($again->body)->toBe('')->and($again->header('Set-Cookie'))->toBeNull();
    expectSecureHeaders($again);
});

it('inserts one page key before the closing head while preserving the HTML', function (): void {
    $token = Guard::randomToken();
    $html = '<!doctype html><head><title>Vault</title></head><body><!-- </head> --></body>';
    $guard = new Guard(GUARD_PORT, $token, fn () => new Response(200, ['Content-Type' => 'text/html'], $html));

    $response = $guard->handle(guardRequest('GET', '/', [], ['token' => $token]));

    expect(substr_count($response->body, '<meta name="vault-page"'))->toBe(1)
        ->and(preg_match('/(<meta name="vault-page" content="[A-Za-z0-9_-]{43}">)<\/head><body>/', $response->body, $matches))->toBe(1)
        ->and(str_replace($matches[1], '', $response->body))->toBe($html);
});

it('fails the token exchange when the page has no closing head', function (): void {
    $token = Guard::randomToken();
    $guard = new Guard(GUARD_PORT, $token, fn () => new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><body>Vault</body>'));

    $response = $guard->handle(guardRequest('GET', '/', [], ['token' => $token]));

    expect($response->status)->toBe(500)
        ->and($response->body)->toBe('')
        ->and($response->header('Set-Cookie'))->toBeNull();
    expectSecureHeaders($response);
});

it('redirects the start URL opened again with a valid session instead of refusing it', function (): void {
    [$guard, $cookie] = loggedIn();

    $again = $guard->handle(guardRequest('GET', '/', ['cookie' => $cookie], ['token' => 'used-or-anything']));
    $stranger = $guard->handle(guardRequest('GET', '/', [], ['token' => 'used-or-anything']));

    expect($again->status)->toBe(302)->and($again->header('Location'))->toBe('/')->and($again->header('Set-Cookie'))->toBeNull()
        ->and($stranger->status)->toBe(403);
    expectSecureHeaders($again);
});

it('rejects a wrong token without burning the real one', function (): void {
    [$guard, $token] = newGuard();

    foreach (['', 'x', substr($token, 0, -1), $token.'x', strtoupper($token)] as $wrong) {
        $response = $guard->handle(guardRequest('GET', '/', [], ['token' => $wrong]));
        expect($response->status)->toBe(403)->and($response->body)->toBe('');
        expectSecureHeaders($response);
    }

    expect($guard->handle(guardRequest('GET', '/', [], ['token' => $token]))->status)->toBe(200);
});

it('does not consume the token on a request with a foreign Origin', function (): void {
    [$guard, $token] = newGuard();

    // a foreign Origin never reaches the exchange
    expect($guard->handle(guardRequest('GET', '/', ['origin' => 'https://evil.com'], ['token' => $token]))->status)->toBe(403)
        ->and($guard->handle(guardRequest('GET', '/', [], ['token' => $token]))->status)->toBe(200);
});

it('does not treat the token as a login anywhere else', function (): void {
    [$guard, $token] = newGuard();

    expect($guard->handle(guardRequest('GET', '/api/matrix', [], ['token' => $token]))->status)->toBe(401)
        ->and($guard->handle(guardRequest('POST', '/', ['content-type' => 'application/json'], ['token' => $token]))->status)->toBe(401)
        ->and($guard->handle(guardRequest('GET', '/', [], ['token' => $token]))->status)->toBe(200);
});

it('answers 401 with an empty body without a valid session cookie', function (array $headers): void {
    [$guard, , , , $pageKey] = loggedIn();
    $response = $guard->handle(guardRequest('GET', '/api/matrix', $headers + ['x-vault-page' => $pageKey]));

    expect($response->status)->toBe(401)->and($response->body)->toBe('')->and($response->header('Content-Type'))->toBeNull();
    expectSecureHeaders($response);
})->with([
    'no cookie' => [[]],
    'wrong value' => [['cookie' => 'cv_4321=nope']],
    'other port cookie' => [['cookie' => 'cv_1234=nope']],
    'empty' => [['cookie' => '']],
    'name only' => [['cookie' => 'cv_4321']],
    'prefix of the name' => [['cookie' => 'xcv_4321=abc']],
]);

it('finds the session cookie among others', function (): void {
    [$guard, $cookie, , , $pageKey] = loggedIn();
    $value = substr($cookie, strlen('cv_4321='));

    foreach (["a=b; $cookie", "$cookie; a=b", "a=b;  $cookie ; c=d", "cv_1234=x; cv_4321=wrong; $cookie", 'cv_4321="'.$value.'"'] as $header) {
        expect($guard->handle(guardRequest('GET', '/api/matrix', ['cookie' => $header, 'x-vault-page' => $pageKey]))->status)->toBe(200);
    }

    expect($guard->handle(guardRequest('GET', '/api/matrix', ['cookie' => 'cv_4321='.$value.'x', 'x-vault-page' => $pageKey]))->status)->toBe(401)
        ->and($guard->handle(guardRequest('GET', '/api/matrix', ['cookie' => 'cv_4321='.substr($value, 1), 'x-vault-page' => $pageKey]))->status)->toBe(401);
});

it('requires the session cookie before the content type or the CSRF header', function (): void {
    [$guard] = loggedIn();

    expect($guard->handle(guardRequest('POST', '/api/save', ['content-type' => 'text/plain']))->status)->toBe(401);
});

it('rejects an API write with valid CSRF but without the page key', function (): void {
    [$guard, $cookie, $csrf, $calls] = loggedIn();
    $response = $guard->handle(guardRequest('POST', '/api/save', [
        'cookie' => $cookie,
        'content-type' => 'application/json',
        'x-vault-csrf' => $csrf,
    ], [], '{}'));

    expect($response->status)->toBe(401)->and($response->body)->toBe('')
        ->and($calls)->toHaveCount(2);
    expectSecureHeaders($response);
});

it('requires JSON and the CSRF token on POST', function (): void {
    [$guard, $cookie, $csrf, $calls, $pageKey] = loggedIn();
    $post = fn (array $headers) => $guard->handle(guardRequest('POST', '/api/save', ['cookie' => $cookie, 'x-vault-page' => $pageKey] + $headers, [], '{}'));

    $cases = [
        'no csrf' => [$post(['content-type' => 'application/json']), 403],
        'wrong csrf' => [$post(['content-type' => 'application/json', 'x-vault-csrf' => 'x'.$csrf]), 403],
        'empty csrf' => [$post(['content-type' => 'application/json', 'x-vault-csrf' => '']), 403],
        'csrf of nothing' => [$post(['content-type' => 'application/json', 'x-vault-csrf' => substr($csrf, 1)]), 403],
        'no content type' => [$post(['x-vault-csrf' => $csrf]), 415],
        'form' => [$post(['content-type' => 'application/x-www-form-urlencoded', 'x-vault-csrf' => $csrf]), 415],
        'text' => [$post(['content-type' => 'text/plain', 'x-vault-csrf' => $csrf]), 415],
        'json suffix' => [$post(['content-type' => 'application/jsonx', 'x-vault-csrf' => $csrf]), 415],
        'vendor json' => [$post(['content-type' => 'application/vnd.api+json', 'x-vault-csrf' => $csrf]), 415],
        'wrong type first' => [$post(['content-type' => 'text/plain; application/json', 'x-vault-csrf' => $csrf]), 415],
    ];

    foreach ($cases as $name => [$response, $status]) {
        expect($response->status)->toBe($status, $name)->and($response->body)->toBe('');
        expectSecureHeaders($response);
    }

    expect($calls)->toHaveCount(2); // only the exchange and the loggedIn() GET reached the application
});

it('passes valid requests to the application with the CSRF token and secures its response', function (string $contentType): void {
    [$guard, $cookie, $csrf, $calls, $pageKey] = loggedIn();
    $response = $guard->handle(guardRequest('POST', '/api/save', ['cookie' => $cookie, 'x-vault-page' => $pageKey, 'content-type' => $contentType, 'x-vault-csrf' => $csrf], [], '{"a":1}'));

    expect($response->status)->toBe(200)
        ->and($response->header('Content-Type'))->toBe('application/json; charset=utf-8')
        ->and(json_decode($response->body, true))->toBe(['csrf' => $csrf])
        ->and($calls[count($calls) - 1][0]->body)->toBe('{"a":1}')
        ->and($calls[count($calls) - 1][1])->toBe($csrf);
    expectSecureHeaders($response);
})->with([
    'plain' => ['application/json'],
    'charset' => ['application/json; charset=utf-8'],
    'upper case' => ['Application/JSON;charset=UTF-8'],
    'spaces' => ['  application/json  '],
]);

it('does not let the application override the security headers', function (): void {
    $token = Guard::randomToken();
    $guard = new Guard(GUARD_PORT, $token, fn () => new Response(200, ['cache-control' => 'public', 'X-Frame-Options' => 'ALLOWALL'], '<!doctype html><head></head>'));
    $cookie = explode(';', $guard->handle(guardRequest('GET', '/', [], ['token' => $token]))->header('Set-Cookie'))[0];
    $response = $guard->handle(guardRequest('GET', '/', ['cookie' => $cookie]));

    expectSecureHeaders($response);
    expect(array_change_key_case($response->headers))->toHaveCount(count(Response::SECURITY_HEADERS));
});

it('requires the cookie and page key on API reads', function (string $path): void {
    [$guard, $cookie, $csrf, $calls, $pageKey] = loggedIn();
    $headers = ['cookie' => $cookie];

    foreach ([[], ['x-vault-page' => 'wrong'], ['x-vault-page' => $csrf]] as $extra) {
        $response = $guard->handle(guardRequest('GET', $path, $headers + $extra));
        expect($response->status)->toBe(401)->and($response->body)->toBe('');
        expectSecureHeaders($response);
    }

    expect($calls)->toHaveCount(2)
        ->and($guard->handle(guardRequest('GET', $path, ['x-vault-page' => $pageKey]))->status)->toBe(401)
        ->and($guard->handle(guardRequest('GET', $path, $headers + ['x-vault-page' => $pageKey]))->status)->toBe(200)
        ->and($calls)->toHaveCount(3);
})->with(['/api/matrix', '/api/ping', '/api/export.csv', '/api/unknown']);

it('tells the server whether a request authenticates as an API request', function (): void {
    [$guard, $cookie, , , $pageKey] = loggedIn();
    $headers = ['cookie' => $cookie, 'x-vault-page' => $pageKey];

    expect($guard->isAuthenticated(guardRequest('GET', '/api/ping', $headers)))->toBeTrue()
        ->and($guard->isAuthenticated(guardRequest('GET', '/', $headers)))->toBeFalse()
        ->and($guard->isAuthenticated(guardRequest('GET', '/app.js', $headers)))->toBeFalse()
        ->and($guard->isAuthenticated(guardRequest('GET', '/api/ping', ['cookie' => $cookie])))->toBeFalse()
        ->and($guard->isAuthenticated(guardRequest('GET', '/api/ping', ['cookie' => 'cv_4321=x'] + $headers)))->toBeFalse()
        ->and($guard->isAuthenticated(new Request('GET', '/api/ping', '/api/ping', [], ['host' => 'evil.com:4321'] + $headers)))->toBeFalse();
});

it('refuses header values that could split a response', function (): void {
    expect(fn () => new Response(200, ['Location' => "/\r\nSet-Cookie: x=y"]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Response(200, ["X\r\nY" => 'z']))->toThrow(InvalidArgumentException::class);
});

it('serialises responses with Content-Length and Connection: close', function (): void {
    $wire = Response::json(409, ['a' => 'é/'])->withHeader('Content-Length', '999')->withHeader('connection', 'keep-alive')->toWire();

    expect($wire)->toBe("HTTP/1.1 409 Conflict\r\nContent-Type: application/json; charset=utf-8\r\nContent-Length: 11\r\nConnection: close\r\n\r\n{\"a\":\"é/\"}");
});

it('sends no Content-Length and no body with 204', function (): void {
    $wire = Response::empty(204)->toWire();

    expect($wire)->toBe("HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n");
});
