<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

use KDuma\ConfigVault\Editor\Http\Response;

/** The static UI files; only the fixed paths below are ever served (the request path is never used to build a file name). */
final readonly class Assets
{
    private const array FILES = [
        '/' => ['index.html', 'text/html; charset=utf-8'],
        '/app.js' => ['app.js', 'text/javascript; charset=utf-8'],
        '/app.css' => ['app.css', 'text/css; charset=utf-8'],
    ];

    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = rtrim($directory ?? dirname(__DIR__, 2).'/resources/editor', '/');
    }

    public function handles(string $path): bool
    {
        return isset(self::FILES[$path]);
    }

    public function serve(string $path): Response
    {
        if (! isset(self::FILES[$path])) {
            return Response::empty(404);
        }
        [$file, $type] = self::FILES[$path];
        set_error_handler(static fn (): bool => true); // a missing file is reported as false
        try {
            $content = file_get_contents($this->directory.'/'.$file); // also works for phar:// paths
        } finally {
            restore_error_handler();
        }

        if ($content === false) {
            return Response::json(500, ['error' => 'internal']);
        }

        return new Response(200, ['Content-Type' => $type], $content);
    }
}
