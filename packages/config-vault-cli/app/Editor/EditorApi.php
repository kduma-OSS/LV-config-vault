<?php

declare(strict_types=1);

namespace App\Editor;

use App\Editor\Http\Request;
use App\Editor\Http\Response;
use App\Keys\KeyTarget;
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
     * @param  ?SigningSession  $signing  enables the signing state in the matrix and POST /api/sign (and the key routes, with the capability token)
     */
    public function __construct(
        private readonly Vault $vault,
        private readonly ?\Closure $onQuit = null,
        ?Assets $assets = null,
        private readonly ?KeyResolver $keys = null,
        private readonly ?\Closure $onReveal = null,
        private readonly int $idleSeconds = 900,
        ?KeyUnlock $unlock = null,
        private readonly ?SigningSession $signing = null,
        /** @var ?\Closure(): void called between building the matrix and re-reading the manifest hashes (a seam for tests: a change that lands right then) */
        private readonly ?\Closure $betweenReads = null,
    ) {
        $this->assets = $assets ?? new Assets;
        $this->revealer = $keys !== null ? new CellRevealer($vault, $keys, $onReveal) : null;
        // a signing unlock never counts as a reveal (it must not extend the reveal TTL)
        $this->unlock = $keys !== null || $signing !== null
            ? ($unlock ?? new KeyUnlock(static function (UnlockTarget $target) use ($onReveal): void {
                if (! $target instanceof SigningKeyTarget && $onReveal !== null) {
                    $onReveal();
                }
            }))
            : null;
    }

    public function handle(Request $request, string $csrf): Response
    {
        try {
            return $this->route($request, $csrf);
        } catch (BadJson) {
            return Response::json(400, ['error' => 'bad_json']);
        } catch (SaveConflict $e) {
            return Response::json(409, ['error' => 'conflict', 'files' => $e->files]);
        } catch (SignConflict $e) {
            $body = ['error' => 'conflict', 'files' => array_map(static fn (string $env): string => $env.'.sig', $e->envs)];

            if ($e->signed !== []) {
                // the change was found half way: these are signed already and their .sig files need committing
                $body['signed'] = $e->signed;
                $body['commit'] = $this->signing?->commitHint($e->signed);
            }

            return Response::json(409, $body);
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
            $post && $path === '/api/sign' && $this->signing !== null => $this->sign($request),
            $post && $path === '/api/key/status' && $this->unlock !== null => $this->keyStatus($request),
            $post && $path === '/api/key/cancel' && $this->unlock !== null => $this->keyCancel($request),
            $post && $path === '/api/key/answer' && $this->unlock !== null => $this->keyAnswer($request),
            $post && $path === '/api/quit' => $this->quit(),
            default => Response::empty(404),
        };
    }

    private function matrix(string $csrf): Response
    {
        $directory = $this->vault->directory();

        [$matrix, $hashes] = $this->consistentRead();

        $data = [
            'csrf' => $csrf,
            'vault' => ['directory' => basename(dirname($directory)).'/'.basename($directory)],
            'matrix' => $matrix,
            'problems' => $this->vault->check(),
            'idleSeconds' => $this->idleSeconds,
            'reveal' => $this->keys !== null,
        ];

        if ($this->signing !== null) {
            $data['signatures'] = $this->signatures($hashes);
        }

        if ($this->unlock !== null && ! $this->revealKeyIssued) {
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

        $job = $this->jobId($request);
        $label = $this->unlock?->targetLabel($job);

        if ($this->unlock?->cancel($job) !== true) {
            return Response::json(404, ['error' => 'unknown_job']);
        }

        if ($label === KeyTarget::SIGNING) {
            $this->signing?->forgetKey(); // a cancelled signing job must leave no key behind, not even one that finished in that very moment
        }

        return Response::empty(204);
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
        $plan = new SavePlan($this->vault);
        // "changed in this session" means changed by a save here: the signing session watches this write
        $result = $this->signing !== null ? $this->signing->trackSave(static fn (SaveWatch $watch): SaveResult => $plan->save($etags, $changes, $watch)) : $plan->save($etags, $changes);

        [$matrix, $hashes] = $this->consistentRead();
        $data = ['saved' => $result->saved, 'matrix' => $matrix];

        if ($this->signing !== null) {
            $data['signatures'] = $this->signatures($hashes);
        }

        return Response::json(200, $data);
    }

    /**
     * The grid and the manifest hashes of the same files: the hashes are read before and after the grid is built, and the build is
     * repeated while they differ (a few times). The hashes kept are those read before, so even when the files keep changing the grid is
     * at least as new as the hashes, and a sign with them finds a conflict instead of vouching for content that was never shown.
     *
     * @return array{0: array<string, mixed>, 1: ?array<string, string>} the matrix and, with signing on, the hashes
     */
    private function consistentRead(): array
    {
        if ($this->signing === null) {
            return [VaultMatrix::build($this->vault)->toArray(), null];
        }

        for ($attempt = 1; ; $attempt++) {
            $before = $this->signing->manifestHashes();
            $matrix = VaultMatrix::build($this->vault)->toArray();

            if ($this->betweenReads !== null) {
                ($this->betweenReads)();
            }

            if ($attempt >= 3 || $before === $this->signing->manifestHashes()) {
                return [$matrix, $before];
            }
        }
    }

    /**
     * @param  ?array<string, string>  $hashes  the hashes that belong to the grid sent with it (null: current ones, for a response without a grid)
     * @return array<string, mixed> the signing block of the matrix and of the save and sign responses
     */
    private function signatures(?array $hashes = null): array
    {
        $session = $this->signing ?? throw new \LogicException('Signing is off.');

        return [
            'enabled' => true,
            'inUse' => $session->inUse(),
            'canSign' => $session->canSign(),
            'cannotSignReason' => $session->cannotSignReason(),
            'verified' => $session->verified(),
            'envs' => (object) $session->states($hashes), // an object also for an environment named 0 (a list otherwise)
            'attention' => $session->attention(),
            'warnings' => $session->warnings(),
        ];
    }

    /**
     * Signs the given environments with the signing key. The key may need an unlock first: then 202 with a job, and the client
     * answers it through /api/key/* and posts the same request again. The reviewed manifest hash per environment binds the
     * signature to what the user saw (409 when the vault changed since).
     *
     * `pending` and `confirmReview` are advisory flags from the trusted page (it holds the capability token): they are a guard against
     * a slip, not against the page. `confirmReview` says the user reviewed `git diff vault/` for environments that need it (always
     * without a local trust anchor, else the ones this editor did not save itself); the server decides which those are.
     *
     * The signing key never outlives the request that used it: whatever the outcome, the key is forgotten, except while the
     * answer is 202 (the unlock was just started and the retry needs the key).
     */
    private function sign(Request $request): Response
    {
        if (! $this->revealAllowed($request)) {
            return Response::empty(403);
        }

        $response = null;

        try {
            return $response = $this->signRequest($request);
        } finally {
            if ($response?->status !== 202) {
                $this->signing?->forgetKey();
            }
        }
    }

    private function signRequest(Request $request): Response
    {
        $session = $this->signing;
        $data = $this->jsonObject($request);

        if ($session === null || $this->unlock === null || array_diff(array_keys($data), ['envs', 'expected', 'confirmReview', 'pending']) !== []) {
            throw new VaultException('Vault: the sign request has unknown fields.');
        }

        $envs = $data['envs'] ?? null;
        $expected = $this->expectedHashes($request);
        $confirm = $data['confirmReview'] ?? false;

        if (! is_array($envs) || $envs === [] || ! array_is_list($envs) || array_filter($envs, static fn (mixed $env): bool => ! is_string($env)) !== []
            || $expected === null
            || ! is_bool($confirm) || ! is_bool($data['pending'] ?? false)) {
            throw new VaultException('Vault: signing needs "envs" (a list), "expected" (environment => manifest hash) and optionally "confirmReview".');
        }

        if (($data['pending'] ?? false) === true) {
            throw new VaultException('Vault: save or discard your pending changes before signing.');
        }

        if (! $session->canSign()) {
            throw new VaultException('Vault: '.$session->cannotSignReason());
        }

        /** @var list<string> $envs */
        $envs = array_values(array_unique($envs));
        $states = $session->states();

        foreach ($envs as $env) {
            if (! isset($states[$env])) {
                throw new VaultException(sprintf('Vault: unknown environment "%s".', $env));
            }

            if (! is_string($expected[$env] ?? null)) {
                throw new VaultException(sprintf('Vault: no reviewed manifest hash for environment "%s"; reload and review it first.', $env));
            }
        }

        $session->assertReviewed($envs, $confirm);

        foreach ($envs as $env) {
            if ($states[$env]['sha256'] !== $expected[$env]) {
                return Response::json(409, ['error' => 'conflict', 'files' => [$env.'.sig']]);
            }
        }

        try {
            $job = $this->unlock->begin($session->unlockTarget());
        } catch (KeyBusy $busy) {
            return Response::json(409, ['error' => 'key_busy', 'env' => $busy->env]);
        }

        if ($job !== null) {
            return Response::json(202, ['pending' => true, 'job' => $job['job'], 'env' => $job['env']]);
        }

        $result = $session->sign($envs, $expected, confirmReview: $confirm); // SignConflict becomes a 409 in handle()

        return Response::json(200, [
            'signed' => array_column($result['signed'], 'env'),
            'kid' => $result['kid'],
            'warning' => $result['warning'],
            'commit' => $session->commitHint($envs),
            'signatures' => $this->signatures(),
        ]);
    }

    /**
     * The "expected" map of a sign request: environment => hash. A JSON object only (an empty object, or one with the keys "0", "1", ...
     * decodes to a PHP list, so it is read as an object, not as an array), every value a string; null when it is anything else.
     *
     * @return ?array<int|string, string> keys are environment names (a numeric name such as 42 becomes an int key in PHP; lookups by the string work)
     */
    private function expectedHashes(Request $request): ?array
    {
        try {
            $raw = json_decode($request->body, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! $raw instanceof \stdClass || ! ($raw->expected ?? null) instanceof \stdClass) {
            return null;
        }

        $expected = [];

        foreach ((array) $raw->expected as $env => $hash) {
            if (! is_string($hash)) {
                return null;
            }

            $expected[$env] = $hash;
        }

        return $expected;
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
