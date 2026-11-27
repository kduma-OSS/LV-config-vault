<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor;

use KDuma\ConfigVault\Editor\Http\Request;
use KDuma\ConfigVault\Editor\Http\Response;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Matrix\VaultMatrix;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/** The authenticated routes of the editor (the Guard has already checked host, origin, session and CSRF). */
final class EditorApi
{
    private readonly Assets $assets;

    /** Issued with the first /api/matrix response only; the UI keeps it in memory, a later holder of the session cookie cannot get it. */
    private ?string $revealKey = null;

    private bool $revealKeyIssued = false;

    /**
     * @param  ?KeyResolver  $keys  enables reveal (POST /api/reveal) when given
     * @param  ?\Closure(): void  $onReveal  called when a reveal needed the private key (resets the key TTL)
     */
    public function __construct(
        private readonly Vault $vault,
        private readonly ?\Closure $onQuit = null,
        ?Assets $assets = null,
        private readonly ?KeyResolver $keys = null,
        private readonly ?\Closure $onReveal = null,
        private readonly int $idleSeconds = 900,
    ) {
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
            $get && $path === '/api/export.csv' => $this->export(),
            $post && $path === '/api/reveal' && $this->keys !== null => $this->reveal($request),
            $post && $path === '/api/quit' => $this->quit(),
            default => Response::empty(404),
        };
    }

    private function matrix(string $csrf): Response
    {
        $directory = $this->vault->directory();

        $data = [
            'csrf' => $csrf,
            'vault' => ['directory' => basename(dirname($directory)).'/'.basename($directory)],
            'matrix' => VaultMatrix::build($this->vault)->toArray(),
            'problems' => $this->vault->check(),
            'idleSeconds' => $this->idleSeconds,
            'reveal' => $this->keys !== null,
        ];

        if ($this->keys !== null && ! $this->revealKeyIssued) {
            $this->revealKeyIssued = true;
            $this->revealKey = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $data['revealKey'] = $this->revealKey;
        }

        return Response::json(200, $data);
    }

    private function export(): Response
    {
        return new Response(200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="vault.csv"',
        ], CsvExport::render(VaultMatrix::build($this->vault)));
    }

    /** Decrypts exactly one encrypted entry of the column's own layer; the only place where a plaintext leaves the process. */
    private function reveal(Request $request): Response
    {
        $given = $request->headers['x-vault-reveal'] ?? '';

        if ($this->revealKey === null || ! hash_equals($this->revealKey, $given)) {
            return Response::empty(403);
        }

        $data = null;

        if (str_starts_with(ltrim($request->body), '{')) {
            try {
                $data = json_decode($request->body, true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $data = null;
            }
        }

        if (! is_array($data)) {
            throw new BadJson;
        }

        $column = $data['column'] ?? null;
        $name = $data['name'] ?? null;
        $columns = ChangeSet::columns($this->vault);

        if (array_diff(array_keys($data), ['column', 'name']) !== [] || ! is_string($column) || ! isset($columns[$column]) || ! is_string($name) || ! Vault::isValidVariableName($name)) {
            throw new VaultException('Vault: reveal needs a "column" and a "name" of a variable.');
        }
        [$env, $variant] = $columns[$column];

        if ($env === null) {
            throw new VaultException('Vault: default.env holds no encrypted values.');
        }

        $path = $this->vault->layerPath($env, $variant);

        if (is_link($path)) {
            throw new VaultException(sprintf('Vault: the file of column "%s" is a symbolic link; the editor does not read through it.', $column));
        }

        $entry = is_file($path) ? ($this->vault->readLayer($path)[$name] ?? null) : null;

        if ($entry === null) {
            throw new VaultException(sprintf('Vault: %s is not defined in the file of column "%s"; if it is inherited, reveal it in the column that defines it.', $name, $column));
        }

        if (! $entry->encrypted) {
            throw new VaultException(sprintf('Vault: %s is not encrypted in column "%s".', $name, $column));
        }

        $key = $this->keys?->resolve($env)
            ?? throw VaultException::missingKey($env, [$name], $this->keys?->ignoredGenericKey($env) ?? false);

        if ($this->onReveal !== null) {
            ($this->onReveal)();
        }

        $value = $key->open($env, $name, $entry->rawValue);
        $data = ['column' => $column, 'name' => $name, 'value' => $value];

        if (! mb_check_encoding($value, 'UTF-8')) {
            $data['notUtf8'] = true; // JSON carries it with U+FFFD in place of the invalid bytes: not the exact value
        }

        return Response::json(200, $data);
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
