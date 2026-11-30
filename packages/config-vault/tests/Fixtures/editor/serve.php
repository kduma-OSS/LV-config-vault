<?php

declare(strict_types=1);

// Test fixture: serves the editor HTTP layer in a separate process.
// Usage: php serve.php <vault dir> <idle seconds> [app=stub|real] [slow-save=<ms> (real app: sleeps before every save, to test the UI while it is in flight)] [read-timeout=<s>] [max-header=<bytes>] [max-body=<bytes>]
//        [reveal=1] [key-ttl=<s>] [command-timeout=<s>]   (reveal: keys come from the environment of this process)
// The stub application has GET / and /api/matrix (csrf), GET /api/slow (blocks 0.6 s), POST /api/echo (body length) and POST /api/quit.

use KDuma\ConfigVault\Editor\Editor;
use KDuma\ConfigVault\Editor\EditorApi;
use KDuma\ConfigVault\Editor\EditorOptions;
use KDuma\ConfigVault\Editor\Http\Request;
use KDuma\ConfigVault\Editor\Http\Response;
use KDuma\ConfigVault\Editor\Http\Server;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;

require __DIR__.'/../../../../../vendor/autoload.php';

$directory = $argv[1];
$idle = (int) $argv[2];
$args = [];

foreach (array_slice($argv, 3) as $argument) {
    [$name, $value] = explode('=', $argument, 2);
    $args[$name] = $value;
}

$options = new EditorOptions(
    idleSeconds: $idle,
    readTimeoutSeconds: (int) ($args['read-timeout'] ?? 10),
    maxHeaderBytes: (int) ($args['max-header'] ?? 16384),
    maxBodyBytes: (int) ($args['max-body'] ?? 1048576),
    reveal: ($args['reveal'] ?? '0') === '1',
    keyTtlSeconds: (int) ($args['key-ttl'] ?? 300),
);

$say = static function (string $line): void {
    fwrite(STDOUT, $line."\n");
    fflush(STDOUT);
};

if (($args['app'] ?? 'stub') === 'real' && isset($args['slow-save'])) {
    $vault = new Vault($directory);
    exit(Editor::serve($options, static function (Server $server) use ($vault, $options, $args): Closure {
        $api = new EditorApi($vault, onQuit: static fn () => $server->stopAfterResponse(), idleSeconds: $options->idleSeconds);

        return static function (Request $request, string $csrf) use ($api, $args): Response {
            if ($request->method === 'POST' && $request->path === '/api/save') {
                usleep((int) $args['slow-save'] * 1000);
            }

            return $api->handle($request, $csrf);
        };
    }, $say));
}

if (($args['app'] ?? 'stub') === 'real') {
    exit(Editor::run(new Vault($directory), $options, $say, new KeyResolver($directory, null, (int) ($args['command-timeout'] ?? 120))));
}

exit(Editor::serve($options, static fn (Server $server): Closure => static function (Request $request, string $csrf) use ($server): Response {
    return match ([$request->method, $request->path]) {
        ['GET', '/'] => new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<!doctype html><head></head><body>stub</body>'),
        ['GET', '/api/matrix'] => Response::json(200, ['csrf' => $csrf]),
        ['GET', '/api/slow'] => (static function (): Response {
            usleep(600_000); // blocks the single-process loop

            return Response::json(200, []);
        })(),
        ['POST', '/api/echo'] => Response::json(200, ['length' => strlen($request->body)]),
        ['POST', '/api/quit'] => (static function () use ($server): Response {
            $server->stopAfterResponse();

            return new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], '{}');
        })(),
        default => Response::empty(404),
    };
}, $say));
