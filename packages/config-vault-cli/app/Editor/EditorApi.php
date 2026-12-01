<?php

declare(strict_types=1);

namespace App\Editor;

use App\Editor\Http\Request;
use App\Editor\Http\Response;
use App\Matrix\VaultMatrix;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

/** The authenticated routes of the editor (the Guard has already checked host, origin, session and CSRF). */
final class EditorApi
{
    private readonly Assets $assets;

    /** Issued with the first /api/matrix response only; the UI keeps it in memory, a later holder of the session cookie cannot get it. */
    private ?string $revealKey = null;

    private bool $revealKeyIssued = false;

    private readonly ?CellRevealer $revealer;

    private readonly ?KeyUnlock $unlock;

    /**
     * @param  ?KeyResolver  $keys  enables reveal (POST /api/reveal) when given
     * @param  ?\Closure(): void  $onReveal  called when a reveal needed the private key (resets the key TTL)
     * @param  ?KeyUnlock  $unlock  the background key command runner (the editor pumps it between requests); created when omitted
     */
    public function __construct(
        private readonly Vault $vault,
        private readonly ?\Closure $onQuit = null,
        ?Assets $assets = null,
        private readonly ?KeyResolver $keys = null,
        private readonly ?\Closure $onReveal = null,
        private readonly int $idleSeconds = 900,
        ?KeyUnlock $unlock = null,
    ) {
        $this->assets = $assets ?? new Assets;
        $this->revealer = $keys !== null ? new CellRevealer($vault, $keys, $onReveal) : null;
        $this->unlock = $keys !== null ? ($unlock ?? new KeyUnlock($onReveal)) : null;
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
            $post && $path === '/api/key/status' && $this->keys !== null => $this->keyStatus($request),
            $post && $path === '/api/key/cancel' && $this->keys !== null => $this->keyCancel($request),
            $post && $path === '/api/key/answer' && $this->keys !== null => $this->keyAnswer($request),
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
        if (! $this->revealAllowed($request)) {
            return Response::empty(403);
        }

        $data = $this->jsonObject($request);
        $column = $data['column'] ?? null;
        $name = $data['name'] ?? null;

        $disabled = array_key_exists('disabled', $data) ? $data['disabled'] : false;

        if (! is_bool($disabled) || array_diff(array_keys($data), ['column', 'name', 'disabled']) !== [] || ! is_string($column) || ! is_string($name) || $this->revealer === null || $this->unlock === null) {
            throw new VaultException('Vault: reveal needs a "column" and a "name" of a variable.');
        }

        $env = $this->revealer->locate($column, $name, $disabled)['env']; // validation comes before any key work

        try {
            $job = $this->unlock->begin(new EnvKeyTarget($this->keys, $env));
        } catch (KeyBusy $busy) {
            return Response::json(409, ['error' => 'key_busy', 'env' => $busy->env]);
        }

        if ($job !== null) {
            return Response::json(202, ['pending' => true, 'job' => $job['job'], 'env' => $job['env']]);
        }

        $value = $this->revealer->reveal($column, $name, $disabled);
        $data = ['column' => $column, 'name' => $name, 'value' => $value];

        if (! mb_check_encoding($value, 'UTF-8')) {
            $data['notUtf8'] = true; // JSON carries it with U+FFFD in place of the invalid bytes: not the exact value
        }

        return Response::json(200, $data);
    }

    /** Progress of the background key command: only stderr lines (sanitized, redacted), never stdout or the key. */
    private function keyStatus(Request $request): Response
    {
        if (! $this->revealAllowed($request)) {
            return Response::empty(403);
        }

        $status = $this->unlock?->status($this->jobId($request));

        return $status === null ? Response::json(404, ['error' => 'unknown_job']) : Response::json(200, $status);
    }

    private function keyCancel(Request $request): Response
    {
        if (! $this->revealAllowed($request)) {
            return Response::empty(403);
        }

        return $this->unlock?->cancel($this->jobId($request)) === true ? Response::empty(204) : Response::json(404, ['error' => 'unknown_job']);
    }

    /** Gives the outstanding prompt of the key command its answer (a PIN, yes/no). The value is never echoed or logged. */
    private function keyAnswer(Request $request): Response
    {
        if (! $this->revealAllowed($request)) {
            return Response::empty(403);
        }

        $data = $this->jsonObject($request);
        $job = $data['job'] ?? null;
        $prompt = $data['prompt'] ?? null;
        unset($data['job'], $data['prompt']);
        $reply = null;

        if (is_string($job) && is_int($prompt) && count($data) === 1) {
            $reply = match (array_key_first($data)) {
                'value' => is_string($data['value']) ? ['value' => $data['value']] : null,
                'confirm' => is_bool($data['confirm']) ? ['confirm' => $data['confirm']] : null,
                'dismiss' => $data['dismiss'] === true ? ['dismiss' => true] : null,
                'fail' => $data['fail'] === true ? ['fail' => true] : null,
                default => null,
            };
        }

        if ($reply === null || ! is_string($job) || ! is_int($prompt)) {
            throw new VaultException('Vault: the answer needs a "job", a "prompt" and exactly one of "value", "confirm", "dismiss" or "fail".');
        }

        $result = $this->unlock?->answer($job, $prompt, $reply);

        return match ($result) {
            true => Response::empty(204),
            false => Response::json(409, ['error' => 'stale_prompt']),
            default => Response::json(404, ['error' => 'unknown_job']),
        };
    }

    private function jobId(Request $request): string
    {
        $data = $this->jsonObject($request);
        $job = $data['job'] ?? null;

        if (array_keys($data) !== ['job'] || ! is_string($job)) {
            throw new VaultException('Vault: the request needs a "job".');
        }

        return $job;
    }

    private function revealAllowed(Request $request): bool
    {
        $given = $request->headers['x-vault-reveal'] ?? '';

        return $this->revealKey !== null && hash_equals($this->revealKey, $given);
    }

    /** @return array<mixed> */
    private function jsonObject(Request $request): array
    {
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

        return $data;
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
                // Preserve the object/list distinction inside layout documents.
                if (is_array($data['changes'] ?? null) && array_is_list($data['changes'])) {
                    $decoded = json_decode($request->body, false, 64, JSON_THROW_ON_ERROR);
                    if (! is_array($decoded->changes ?? null)) {
                        throw new VaultException('Vault: "changes" must be a list of change objects.');
                    }

                    foreach ($data['changes'] as $index => $change) {
                        if (is_array($change) && ($change['op'] ?? null) === 'layout') {
                            $data['changes'][$index]['document'] = $decoded->changes[$index]->document ?? null;
                        }
                    }
                }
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
