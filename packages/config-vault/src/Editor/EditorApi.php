<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

use KDuma\ConfigVault\Editor\Http\Request;
use KDuma\ConfigVault\Editor\Http\Response;
use KDuma\ConfigVault\Matrix\VaultMatrix;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/** The authenticated routes of the editor (the Guard has already checked host, origin, session and CSRF). */
final readonly class EditorApi
{
    private Assets $assets;

    public function __construct(private Vault $vault, private ?\Closure $onQuit = null, ?Assets $assets = null, private int $idleSeconds = 900)
    {
        $this->assets = $assets ?? new Assets;
    }

    public function handle(Request $request, string $csrf): Response
    {
        try {
            return $this->route($request, $csrf);
        } catch (BadJson) {
            return Response::json(400, ['error' => 'bad_json']);
        } catch (SaveConflict $e) {
            return Response::json(409, ['error' => 'conflict', 'files' => $e->files]);
        } catch (SaveRejected $e) {
            return Response::json(422, ['error' => 'invalid', 'messages' => $e->messages]);
        } catch (VaultException $e) {
            return Response::json(422, ['error' => 'invalid', 'messages' => [$e->getMessage()]]);
        } catch (\Throwable) {
            return Response::json(500, ['error' => 'internal']);
        }
    }

    private function route(Request $request, string $csrf): Response
    {
        $path = $request->path;
        $get = $request->method === 'GET';
        $post = $request->method === 'POST';

        if ($get && $this->assets->handles($path)) {
            return $this->assets->serve($path);
        }

        return match (true) {
            $get && $path === '/api/matrix' => $this->matrix($csrf),
            $get && $path === '/api/ping' => Response::empty(204), // keep-alive: the Guard already counted the authenticated request as activity
            $post && $path === '/api/preview' => $this->preview($request),
            $post && $path === '/api/save' => $this->save($request),
            $post && $path === '/api/quit' => $this->quit(),
            default => Response::empty(404),
        };
    }

    private function matrix(string $csrf): Response
    {
        $directory = $this->vault->directory();

        return Response::json(200, [
            'csrf' => $csrf,
            'vault' => ['directory' => basename(dirname($directory)).'/'.basename($directory)],
            'matrix' => VaultMatrix::build($this->vault)->toArray(),
            'problems' => $this->vault->check(),
            'idleSeconds' => $this->idleSeconds,
        ]);
    }

    private function preview(Request $request): Response
    {
        [$etags, $changes] = $this->body($request);
        $result = (new SavePlan($this->vault))->preview($etags, $changes);

        return Response::json(200, ['files' => $result->files, 'problems' => $result->problems, 'newProblems' => $result->newProblems]);
    }

    private function save(Request $request): Response
    {
        [$etags, $changes] = $this->body($request);
        $result = (new SavePlan($this->vault))->save($etags, $changes);

        return Response::json(200, ['saved' => $result->saved, 'matrix' => VaultMatrix::build($this->vault)->toArray()]);
    }

    private function quit(): Response
    {
        if ($this->onQuit !== null) {
            ($this->onQuit)();
        }

        return new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], '{}');
    }

    /** @return array{0: array<string, ?string>, 1: ChangeSet} */
    private function body(Request $request): array
    {
        $data = null;

        if (str_starts_with(ltrim($request->body), '{')) {
            try {
                $data = json_decode($request->body, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $data = null;
            }
        }

        if (! is_array($data)) {
            throw new BadJson;
        }

        $etags = $data['etags'] ?? null;

        if (! is_array($etags) || ($etags !== [] && array_is_list($etags))) {
            throw new VaultException('Vault: "etags" must be an object of file name => sha256 or null.');
        }
        $clean = [];

        foreach ($etags as $file => $etag) {
            if (($etag !== null && ! is_string($etag)) || ! preg_match('/\A[A-Za-z0-9_.-]+\z/', (string) $file)) {
                throw new VaultException('Vault: "etags" must be an object of file name => sha256 or null.');
            }
            $clean[(string) $file] = $etag;
        }

        unset($data['etags']);
        $extra = array_diff(array_keys($data), ['changes']);

        if ($extra !== []) {
            throw new VaultException('Vault: the request has unknown fields.');
        }

        return [$clean, ChangeSet::parse($data['changes'] ?? null, $this->vault)];
    }
}
