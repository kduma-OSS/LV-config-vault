<?php

declare(strict_types=1);

use App\Editor\Editor;
use App\Editor\EditorApi;
use App\Editor\EnvKeyTarget;
use App\Editor\Http\Request;
use App\Editor\KeyTtl;
use App\Editor\KeyUnlock;
use App\Editor\SigningSession;
use App\Keys\SigningKeyResolver;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;
use Tests\Tui\FakeUnlockTarget;

/** @return array{int, array<string, mixed>|null, string} */
function sgnCall(EditorApi $api, string $path, ?array $body, ?string $token, string $method = 'POST'): array
{
    $headers = $token !== null ? ['x-vault-reveal' => $token] : [];
    $response = $api->handle(new Request($method, $path, $path, [], $headers, json_encode($body ?? [])), 'csrf-token');
    $data = json_decode($response->body, true);

    return [$response->status, is_array($data) ? $data : null, $response->body];
}

/**
 * @param  array<string, string>  $env  the environment of the SigningKeyResolver
 * @param  array<string, string>  $revealEnv  when not empty, reveal is enabled with this environment
 * @return array{EditorApi, ?string, SigningKeyResolver, ?array<string, mixed>} the api, the capability token, the resolver, the first matrix
 */
function sgnApi(object $t, array $env, bool $verified = true, bool $signing = true, array $revealEnv = []): array
{
    $resolver = new SigningKeyResolver($t->dir, null, static fn (string $name): ?string => $env[$name] ?? null);
    $session = $signing ? new SigningSession($t->vault, $verified ? TrustedKeys::fromString($t->key->publicKey()) : null, $resolver) : null;
    $keys = $revealEnv === [] ? null : new KeyResolver($t->dir, static fn (string $name): ?string => $revealEnv[$name] ?? null);
    $api = new EditorApi($t->vault, keys: $keys, unlock: new KeyUnlock, signing: $session);
    [, $matrix] = sgnCall($api, '/api/matrix', null, null, 'GET');

    return [$api, $matrix['revealKey'] ?? null, $resolver, $matrix];
}

/** @return array<string, string> */
function sgnHashes(array $matrix): array
{
    return array_map(static fn (array $s): string => (string) $s['sha256'], $matrix['signatures']['envs']);
}

/** @param  list<string>  $envs */
function sgnBody(array $matrix, array $envs, array $extra = []): array
{
    return ['envs' => $envs, 'expected' => array_intersect_key(sgnHashes($matrix), array_flip($envs))] + $extra;
}

function sgnWait(EditorApi $api, string $token, string $job, ?callable $until = null): array
{
    $deadline = microtime(true) + 15;

    do {
        [, $data] = sgnCall($api, '/api/key/status', ['job' => $job], $token);
        usleep(30_000);
    } while ($data['state'] === 'running' && ! ($until !== null && $until($data)) && microtime(true) < $deadline);

    return $data;
}

/** A signing key command that asks for a PIN through the fake age plugin, handing the seed out after the right PIN (123456). */
function sgnPinCommand(object $t): string
{
    $fixtures = dirname(__DIR__, 2).'/Fixtures/age';
    $php = escapeshellarg(PHP_BINARY).' -n';
    file_put_contents($t->tools.'/age-plugin-fake', "#!/bin/sh\nFAKE_PLUGIN_KEY=".escapeshellarg($t->key->seed()).' FAKE_PLUGIN_SLEEP=0 exec '.$php.' '.escapeshellarg($fixtures.'/fake-plugin.php')." \"\$@\"\n");
    chmod($t->tools.'/age-plugin-fake', 0755);
    file_put_contents($t->root.'/identity.txt', "AGE-PLUGIN-FAKE-1PIN\n");
    putenv('PATH='.$t->tools.':'.$t->originalPath);

    return $php.' '.escapeshellarg($fixtures.'/fake-age.php').' -d -i '.escapeshellarg($t->root.'/identity.txt').' x.age';
}

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-signapi-'.bin2hex(random_bytes(4));
    $this->dir = $this->root.'/vault';
    $this->tools = $this->root.'/tools';
    mkdir($this->dir, 0775, true);
    mkdir($this->tools);
    $this->originalPath = (string) getenv('PATH');
    file_put_contents($this->dir.'/default.env', "A=1\n");
    file_put_contents($this->dir.'/dev.env', "A=2\n");
    file_put_contents($this->dir.'/prod.env', "A=3\n");
    $this->vault = new Vault($this->dir);
    $this->vault->ensureGitignore();
    $this->key = SigningKey::generate();
    $this->env = ['VAULT_SIGNING_KEY' => $this->key->seed()];
})->skip(PHP_OS_FAMILY === 'Windows');

afterEach(function (): void {
    putenv('PATH='.$this->originalPath);

    foreach ([$this->dir, $this->tools, $this->root] as $directory) {
        foreach (glob($directory.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        is_dir($directory) && rmdir($directory);
    }
});

it('reports the signing block, verified and unverified', function (): void {
    [, $token, , $matrix] = sgnApi($this, $this->env);

    expect($matrix['signatures'])->toMatchArray(['enabled' => true, 'canSign' => true, 'cannotSignReason' => null, 'verified' => true])
        ->and($matrix['signatures']['envs']['dev'])->toMatchArray(['status' => 'missing', 'good' => false, 'sessionStale' => false])
        ->and($matrix['signatures']['attention'])->toBe(['session' => [], 'preexisting' => ['dev', 'prod'], 'untrusted' => []])
        ->and($token)->toBeString();

    [, , , $unverified] = sgnApi($this, $this->env, verified: false);

    expect($unverified['signatures']['verified'])->toBeFalse()
        ->and($unverified['signatures']['envs']['dev']['status'])->toBe('missing');
});

it('says why nothing can be signed', function (): void {
    [, , , $matrix] = sgnApi($this, []);

    expect($matrix['signatures']['canSign'])->toBeFalse()->and($matrix['signatures']['cannotSignReason'])->toContain('signing.key');
});

it('marks an environment session-stale after a save and returns the block', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env);
    [, $signed] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev', 'prod'], ['confirmReview' => true]), $token);
    [, $before] = sgnCall($api, '/api/matrix', null, null, 'GET');
    $etags = [];

    foreach (['dev.env'] as $file) {
        $etags[$file] = hash('sha256', (string) file_get_contents($this->dir.'/'.$file));
    }
    [$status, $saved] = sgnCall($api, '/api/save', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'dev', 'name' => 'A', 'value' => 'changed']]], null);

    expect($signed)->toHaveKey('signatures')
        ->and($before['signatures']['attention']['session'])->toBe([])
        ->and($status)->toBe(200)
        ->and($saved['signatures']['envs']['dev'])->toMatchArray(['status' => 'stale', 'sessionStale' => true])
        ->and($saved['signatures']['attention'])->toBe(['session' => ['dev'], 'preexisting' => [], 'untrusted' => []]);
});

it('signs with a plain VAULT_SIGNING_KEY, without reveal', function (): void {
    [$api, $token, $resolver, $matrix] = sgnApi($this, $this->env);
    [$status, $data] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);

    expect($status)->toBe(200)
        ->and($data['signed'])->toBe(['dev'])
        ->and($data['kid'])->toBe($this->key->keyId())
        ->and($data['commit'])->toBe('Commit vault/dev.sig')
        ->and($data['signatures']['envs']['dev'])->toMatchArray(['status' => 'valid', 'good' => true])
        ->and($data['signatures']['attention']['preexisting'])->toBe(['prod'])
        ->and(is_file($this->dir.'/dev.sig'))->toBeTrue()
        ->and($resolver->isResolved())->toBeFalse(); // the key is forgotten right after signing
});

it('unlocks the signing key through the PIN prompt and then signs', function (): void {
    $command = sgnPinCommand($this);
    [$api, $token, $resolver, $matrix] = sgnApi($this, ['VAULT_SIGNING_KEY_COMMAND' => $command]);
    $body = sgnBody($matrix, ['dev'], ['confirmReview' => true]);
    [$status, $pending] = sgnCall($api, '/api/sign', $body, $token);

    expect($status)->toBe(202)->and($pending)->toMatchArray(['pending' => true, 'env' => 'signing.key'])
        ->and(is_file($this->dir.'/dev.sig'))->toBeFalse();

    $prompt = sgnWait($api, $token, $pending['job'], fn (array $s): bool => isset($s['prompt']))['prompt'];
    expect($prompt['kind'])->toBe('secret');
    [$answer] = sgnCall($api, '/api/key/answer', ['job' => $pending['job'], 'prompt' => $prompt['id'], 'value' => '123456'], $token);
    expect($answer)->toBe(204)->and(sgnWait($api, $token, $pending['job'])['state'])->toBe('done');

    [$status, $data, $raw] = sgnCall($api, '/api/sign', $body, $token);

    expect($status)->toBe(200)->and($data['signed'])->toBe(['dev'])
        ->and($raw)->not->toContain($this->key->seed())->not->toContain('123456')
        ->and(is_file($this->dir.'/dev.sig'))->toBeTrue()
        ->and($resolver->isResolved())->toBeFalse();
});

it('leaves no signature and no key when the unlock is cancelled', function (): void {
    $command = sgnPinCommand($this);
    [$api, $token, $resolver, $matrix] = sgnApi($this, ['VAULT_SIGNING_KEY_COMMAND' => $command]);
    [, $pending] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);
    sgnWait($api, $token, $pending['job'], fn (array $s): bool => isset($s['prompt']));
    [$status] = sgnCall($api, '/api/key/cancel', ['job' => $pending['job']], $token);

    expect($status)->toBe(204)
        ->and(sgnWait($api, $token, $pending['job'])['state'])->toBe('cancelled')
        ->and($resolver->isResolved())->toBeFalse()
        ->and(glob($this->dir.'/*.sig'))->toBe([]);
});

it('answers 409 conflict when the vault changed since it was shown', function (): void {
    [$api, $token, $resolver, $matrix] = sgnApi($this, $this->env);
    $body = sgnBody($matrix, ['dev'], ['confirmReview' => true]);
    file_put_contents($this->dir.'/dev.env', "A=changed\n");
    [$status, $data] = sgnCall($api, '/api/sign', $body, $token);

    expect($status)->toBe(409)->and($data['error'])->toBe('conflict')
        ->and(glob($this->dir.'/*.sig'))->toBe([])
        ->and($resolver->isResolved())->toBeFalse();
});

it('names the environments that were already signed when a later one changes half way through a multi-environment sign', function (): void {
    $resolver = new SigningKeyResolver($this->dir, null, fn (string $name): ?string => $this->env[$name] ?? null);
    $changed = false;
    $session = new SigningSession($this->vault, TrustedKeys::fromString($this->key->publicKey()), $resolver, null, function (string $env) use (&$changed): void {
        if ($env === 'dev' && ! $changed) {
            $changed = true;
            file_put_contents($this->dir.'/prod.env', "A=changed\n");
        }
    });
    $api = new EditorApi($this->vault, unlock: new KeyUnlock, signing: $session);
    [, $matrix] = sgnCall($api, '/api/matrix', null, null, 'GET');
    [$status, $data] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev', 'prod'], ['confirmReview' => true]), $matrix['revealKey']);

    expect($status)->toBe(409)
        ->and($data['error'])->toBe('conflict')
        ->and($data['files'])->toBe(['prod.sig'])
        ->and($data['signed'])->toBe(['dev'])
        ->and($data['commit'])->toBe('Commit vault/dev.sig')
        ->and(is_file($this->dir.'/dev.sig'))->toBeTrue()
        ->and(is_file($this->dir.'/prod.sig'))->toBeFalse();

    // a plain conflict carries no such fields
    [$status, $data] = sgnCall($api, '/api/sign', sgnBody($matrix, ['prod'], ['confirmReview' => true]), $matrix['revealKey']);
    expect($status)->toBe(409)->and($data)->not->toHaveKey('signed');
});

it('refuses pre-existing environments without confirmation', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env);
    [$status, $data] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev']), $token);

    expect($status)->toBe(422)->and($data['messages'][0])->toContain('not validly signed before you saved in this editor')
        ->and(glob($this->dir.'/*.sig'))->toBe([]);

    [$status] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);

    expect($status)->toBe(200);
});

it('refuses to sign while changes are pending, and malformed requests', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env);
    [$status, $data] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true, 'pending' => true]), $token);

    expect($status)->toBe(422)->and($data['messages'][0])->toContain('pending changes')
        ->and(sgnCall($api, '/api/sign', ['envs' => ['dev']], $token)[0])->toBe(422)
        ->and(sgnCall($api, '/api/sign', sgnBody($matrix, ['nope']), $token)[0])->toBe(422)
        ->and(sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['extra' => 1]), $token)[0])->toBe(422)
        ->and(glob($this->dir.'/*.sig'))->toBe([]);
});

it('needs the capability token and the page rules', function (): void {
    [$api, , , $matrix] = sgnApi($this, $this->env);

    expect(sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), null)[0])->toBe(403)
        ->and(sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), 'wrong')[0])->toBe(403)
        ->and(sgnCall($api, '/api/key/status', ['job' => 'x'], null)[0])->toBe(403);
});

it('answers key_busy for a sign while a reveal unlocks, and for a reveal while a sign unlocks', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/production.public.key', $pair->publicKey());
    file_put_contents($this->dir.'/production.env', 'TOKEN='.$this->vault->encrypt('production', 'TOKEN', 'value')."\n");
    $cell = ['column' => 'production', 'name' => 'TOKEN'];
    $slow = ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'sleep 5; printf %s '.escapeshellarg($pair->secretKey())];

    [$api, $token, , $matrix] = sgnApi($this, ['VAULT_SIGNING_KEY_COMMAND' => 'sleep 5; printf %s '.escapeshellarg($this->key->seed())], revealEnv: $slow);
    [, $reveal] = sgnCall($api, '/api/reveal', $cell, $token);
    [$status, $busy] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);

    expect($status)->toBe(409)->and($busy)->toBe(['error' => 'key_busy', 'env' => 'production']);
    sgnCall($api, '/api/key/cancel', ['job' => $reveal['job']], $token);

    [, $sign] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);
    [$status, $busy] = sgnCall($api, '/api/reveal', $cell, $token);

    expect($sign['pending'])->toBeTrue()->and($status)->toBe(409)->and($busy)->toBe(['error' => 'key_busy', 'env' => 'signing.key']);
    sgnCall($api, '/api/key/cancel', ['job' => $sign['job']], $token);
});

it('has no signing routes, block or token with signing off, and keeps reveal-only behaviour', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env, signing: false);

    expect($matrix)->not->toHaveKey('signatures')->and($token)->toBeNull()
        ->and(sgnCall($api, '/api/sign', ['envs' => ['dev']], 'x')[0])->toBe(404)
        ->and(sgnCall($api, '/api/key/status', ['job' => 'x'], 'x')[0])->toBe(404);

    [$api, $token, , $matrix] = sgnApi($this, $this->env, signing: false, revealEnv: ['X' => 'y']);

    expect($matrix)->not->toHaveKey('signatures')->and($matrix['reveal'])->toBeTrue()->and($token)->toBeString()
        ->and(sgnCall($api, '/api/sign', ['envs' => ['dev']], $token)[0])->toBe(404)
        ->and(sgnCall($api, '/api/key/status', ['job' => 'x'], $token)[0])->toBe(404); // unknown job, but the route exists: 404 unknown_job
});

it('does not enable reveal when only signing is on', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env);

    expect($matrix['reveal'])->toBeFalse()->and(sgnCall($api, '/api/reveal', ['column' => 'dev', 'name' => 'A'], $token)[0])->toBe(404);
});

it('reports inUse false for a vault without any signing and offers nothing after a save', function (): void {
    [$api, , , $quiet] = sgnApi($this, [], verified: false);
    $etags = ['dev.env' => hash('sha256', (string) file_get_contents($this->dir.'/dev.env'))];
    [$status, $saved] = sgnCall($api, '/api/save', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'dev', 'name' => 'A', 'value' => 'again']]], null);

    expect($quiet['signatures']['inUse'])->toBeFalse()
        ->and($status)->toBe(200)
        ->and($saved['signatures']['inUse'])->toBeFalse()
        ->and($saved['signatures']['attention']['session'])->toBe([]);
});

it('reports inUse true once a .sig exists', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env);
    sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);

    [, , , $after] = sgnApi($this, [], verified: false);

    expect($after['signatures']['inUse'])->toBeTrue();
});

it('explains that signing is not set up on an explicit sign', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, [], verified: false);
    [$status, $data] = sgnCall($api, '/api/sign', ['envs' => ['dev'], 'expected' => ['dev' => 'x']], $token ?? 'none');

    expect($matrix['signatures']['cannotSignReason'])->toContain('Signing is not set up');
    expect($status)->toBeIn([403, 422]);
});

it('treats an external change during the session as pre-existing: signing it needs the review confirmation', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env);
    sgnCall($api, '/api/sign', sgnBody($matrix, ['dev', 'prod'], ['confirmReview' => true]), $token);
    file_put_contents($this->dir.'/dev.env', "A=pulled\n"); // a git pull while the editor is open

    [, $now] = sgnCall($api, '/api/matrix', null, null, 'GET');
    expect($now['signatures']['attention'])->toBe(['session' => [], 'preexisting' => ['dev'], 'untrusted' => []]);

    [$status, $data] = sgnCall($api, '/api/sign', sgnBody($now, ['dev']), $token);
    expect($status)->toBe(422)->and($data['messages'][0])->toContain('review `git diff vault/`');

    [$status] = sgnCall($api, '/api/sign', sgnBody($now, ['dev'], ['confirmReview' => true]), $token);
    expect($status)->toBe(200);
});

it('makes the environment a session one after a save of the editor, signable without the confirmation', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env);
    sgnCall($api, '/api/sign', sgnBody($matrix, ['dev', 'prod'], ['confirmReview' => true]), $token);
    $etags = ['dev.env' => hash('sha256', (string) file_get_contents($this->dir.'/dev.env'))];
    [, $saved] = sgnCall($api, '/api/save', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'dev', 'name' => 'A', 'value' => 'edited']]], null);

    expect($saved['signatures']['attention'])->toBe(['session' => ['dev'], 'preexisting' => [], 'untrusted' => []]);

    [$status, $data] = sgnCall($api, '/api/sign', sgnBody(['signatures' => $saved['signatures']], ['dev']), $token);
    expect($status)->toBe(200)->and($data['signatures']['attention']['session'])->toBe([]);
});

it('requires the review confirmation for every sign without a local anchor', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env, verified: false);
    sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);
    $etags = ['dev.env' => hash('sha256', (string) file_get_contents($this->dir.'/dev.env'))];
    [, $saved] = sgnCall($api, '/api/save', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'dev', 'name' => 'A', 'value' => 'edited']]], null);
    expect($saved['signatures']['attention']['session'])->toBe(['dev']);

    [$status, $data] = sgnCall($api, '/api/sign', sgnBody($saved, ['dev']), $token);
    expect($status)->toBe(422)->and($data['messages'][0])->toContain('VAULT_SIGNING_PUBLIC_KEYS is not set here')
        ->and(sgnCall($api, '/api/sign', sgnBody($saved, ['dev'], ['confirmReview' => true]), $token)[0])->toBe(200);
});

it('reports a signing key that the anchor lacks as a warning, and stops offering what it signed', function (): void {
    $other = SigningKey::generate();
    [$api, $token, , $matrix] = sgnApi($this, ['VAULT_SIGNING_KEY' => $other->seed()]);
    [$status, $data] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);

    expect($status)->toBe(200)
        ->and($data['warning'])->toContain('The signing key '.$other->keyId().' is not in VAULT_SIGNING_PUBLIC_KEYS here; verify will not accept it')
        ->and($data['signatures']['envs']['dev']['good'])->toBeFalse()
        ->and($data['signatures']['attention'])->toBe(['session' => [], 'preexisting' => ['prod'], 'untrusted' => ['dev']])
        ->and($data['signatures']['warnings'][0])->toStartWith('dev: The signing key');
});

it('forgets the signing key after an unlock when the retry is refused (409, unconfirmed, pending)', function (): void {
    $command = sgnPinCommand($this);
    $unlockThen = function (array $extra) use ($command): array {
        [$api, $token, $resolver, $matrix] = sgnApi($this, ['VAULT_SIGNING_KEY_COMMAND' => $command]);
        $body = sgnBody($matrix, ['dev'], ['confirmReview' => true]);
        [, $pending] = sgnCall($api, '/api/sign', $body, $token);
        $prompt = sgnWait($api, $token, $pending['job'], fn (array $s): bool => isset($s['prompt']))['prompt'];
        sgnCall($api, '/api/key/answer', ['job' => $pending['job'], 'prompt' => $prompt['id'], 'value' => '123456'], $token);
        sgnWait($api, $token, $pending['job']);
        expect($resolver->isResolved())->toBeTrue(); // unlocked, waiting for the retry

        return [sgnCall($api, '/api/sign', $extra + $body, $token), $resolver];
    };

    foreach ([['confirmReview' => false], ['pending' => true]] as $extra) {
        [[$status], $resolver] = $unlockThen($extra);
        expect($status)->toBe(422)->and($resolver->isResolved())->toBeFalse();
    }

    // the vault changed between the unlock and the retry
    [$api, $token, $resolver, $matrix] = sgnApi($this, ['VAULT_SIGNING_KEY_COMMAND' => $command]);
    $body = sgnBody($matrix, ['dev'], ['confirmReview' => true]);
    [, $pending] = sgnCall($api, '/api/sign', $body, $token);
    $prompt = sgnWait($api, $token, $pending['job'], fn (array $s): bool => isset($s['prompt']))['prompt'];
    sgnCall($api, '/api/key/answer', ['job' => $pending['job'], 'prompt' => $prompt['id'], 'value' => '123456'], $token);
    sgnWait($api, $token, $pending['job']);
    file_put_contents($this->dir.'/dev.env', "A=changed\n");
    [$status] = sgnCall($api, '/api/sign', $body, $token);

    expect($status)->toBe(409)->and($resolver->isResolved())->toBeFalse()->and(glob($this->dir.'/*.sig'))->toBe([]);
});

it('forgets the unlocked signing key when its job is cancelled', function (): void {
    $command = sgnPinCommand($this);
    [$api, $token, $resolver, $matrix] = sgnApi($this, ['VAULT_SIGNING_KEY_COMMAND' => $command]);
    [, $pending] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);
    $prompt = sgnWait($api, $token, $pending['job'], fn (array $s): bool => isset($s['prompt']))['prompt'];
    sgnCall($api, '/api/key/answer', ['job' => $pending['job'], 'prompt' => $prompt['id'], 'value' => '123456'], $token);
    sgnWait($api, $token, $pending['job']);
    expect($resolver->isResolved())->toBeTrue();

    [$status] = sgnCall($api, '/api/key/cancel', ['job' => $pending['job']], $token);

    expect($status)->toBe(204)->and($resolver->isResolved())->toBeFalse();
});

it('forgets an unlocked signing key nobody signed with after its own deadline, not the reveal TTL', function (): void {
    $command = sgnPinCommand($this);
    $resolver = new SigningKeyResolver($this->dir, null, static fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY_COMMAND' ? $command : null);
    $session = new SigningSession($this->vault, TrustedKeys::fromString($this->key->publicKey()), $resolver);
    $ttl = new KeyTtl;
    $deadline = new KeyTtl;
    $unlock = new KeyUnlock(Editor::unlockCallback($ttl, $deadline));
    $api = new EditorApi($this->vault, unlock: $unlock, signing: $session);
    [, $matrix] = sgnCall($api, '/api/matrix', null, null, 'GET');
    $token = $matrix['revealKey'];
    [, $pending] = sgnCall($api, '/api/sign', sgnBody($matrix, ['dev'], ['confirmReview' => true]), $token);
    $prompt = sgnWait($api, $token, $pending['job'], fn (array $s): bool => isset($s['prompt']))['prompt'];
    sgnCall($api, '/api/key/answer', ['job' => $pending['job'], 'prompt' => $prompt['id'], 'value' => '123456'], $token);
    sgnWait($api, $token, $pending['job']);

    expect($resolver->isResolved())->toBeTrue();

    // the reveal clock was not touched by the signing unlock; before the deadline nothing is forgotten
    Editor::housekeeping($unlock, $ttl, 0, null, $deadline, 3600, $session);
    expect($resolver->isResolved())->toBeTrue();

    Editor::housekeeping($unlock, $ttl, 0, null, $deadline, 0, $session);
    expect($resolver->isResolved())->toBeFalse();

    // and the other way round: a reveal unlock starts the reveal TTL only
    $ttl2 = new KeyTtl;
    $deadline2 = new KeyTtl;
    $callback = Editor::unlockCallback($ttl2, $deadline2);
    $callback(new EnvKeyTarget(new KeyResolver($this->dir, static fn (): ?string => null), 'dev'));

    expect($deadline2->expired(0))->toBeFalse()->and($ttl2->expired(0))->toBeTrue();
});

it('keeps numeric environment names working in the matrix and in a sign, and the per-env map an object', function (): void {
    unlink($this->dir.'/dev.env');
    unlink($this->dir.'/prod.env');
    file_put_contents($this->dir.'/0.env', "A=1\n");
    [$api, $token, , $matrix] = sgnApi($this, $this->env);
    [, , $raw] = sgnCall($api, '/api/matrix', null, null, 'GET');

    expect($matrix['signatures']['envs'])->toHaveKey('0')
        ->and($raw)->toContain('"envs":{"0":{')
        ->and($matrix['signatures']['attention']['preexisting'])->toBe(['0']);

    file_put_contents($this->dir.'/42.env', "A=1\n");
    [, $matrix] = sgnCall($api, '/api/matrix', null, null, 'GET');
    $expected = (object) ['0' => $matrix['signatures']['envs']['0']['sha256'], '42' => $matrix['signatures']['envs']['42']['sha256']];
    [$status, $signed] = sgnCall($api, '/api/sign', ['envs' => ['0', '42'], 'expected' => $expected, 'confirmReview' => true], $token);

    expect($status)->toBe(200)->and($signed['signed'])->toBe(['0', '42'])
        ->and($signed['signatures']['attention'])->toBe(['session' => [], 'preexisting' => [], 'untrusted' => []]);

    // "expected" must be an object (a list, or the keys 0, 1 of a list, is not an environment => hash map)
    [$status] = sgnCall($api, '/api/sign', ['envs' => ['0'], 'expected' => [$expected->{'0'}], 'confirmReview' => true], $token);
    expect($status)->toBe(422);
});

it('binds the grid and the hashes to one frozen snapshot: a change after freezing shows in neither', function (): void {
    $calls = 0;
    $session = new SigningSession($this->vault, TrustedKeys::fromString($this->key->publicKey()), new SigningKeyResolver($this->dir, null, fn (string $n): ?string => $n === 'VAULT_SIGNING_KEY' ? $this->key->seed() : null));
    $before = $session->manifestHashes();
    $api = new EditorApi($this->vault, unlock: new KeyUnlock, signing: $session, afterFreeze: function () use (&$calls): void {
        file_put_contents($this->dir.'/dev.env', 'A=churn-'.(++$calls)."\n"); // changes on every freeze
    });
    [, $data] = sgnCall($api, '/api/matrix', null, null, 'GET');
    $token = $data['revealKey'];

    expect(json_encode($data['matrix']))->not->toContain('churn')
        ->and($data['signatures']['envs']['dev']['sha256'])->toBe($before['dev'])
        ->and($data['signatures']['envs']['dev']['sha256'])->not->toBe($session->manifestHashes()['dev'])
        ->and($calls)->toBe(1);

    [$status] = sgnCall($api, '/api/sign', sgnBody($data, ['dev'], ['confirmReview' => true]), $token);
    expect($status)->toBe(409);
});

it('a vault that returns to the shown content after the freeze is still signed for exactly what was shown', function (): void {
    $session = new SigningSession($this->vault, TrustedKeys::fromString($this->key->publicKey()), new SigningKeyResolver($this->dir, null, fn (string $n): ?string => $n === 'VAULT_SIGNING_KEY' ? $this->key->seed() : null));
    $original = (string) file_get_contents($this->dir.'/dev.env');
    $api = new EditorApi($this->vault, unlock: new KeyUnlock, signing: $session);
    [, $data] = sgnCall($api, '/api/matrix', null, null, 'GET');

    // grid and hashes are of $original; the files move on and come back: the hashes still match what is on disk and what was shown
    file_put_contents($this->dir.'/dev.env', "A=elsewhere\n");
    file_put_contents($this->dir.'/dev.env', $original);

    expect($data['signatures']['envs']['dev']['sha256'])->toBe($session->manifestHashes()['dev']);
});

it('reads the save response from one frozen snapshot too', function (): void {
    $session = new SigningSession($this->vault, TrustedKeys::fromString($this->key->publicKey()), new SigningKeyResolver($this->dir, null, fn (string $n): ?string => $n === 'VAULT_SIGNING_KEY' ? $this->key->seed() : null));
    $before = $session->manifestHashes();
    $api = new EditorApi($this->vault, unlock: new KeyUnlock, signing: $session, afterFreeze: function (): void {
        file_put_contents($this->dir.'/prod.env', "A=behind-the-back\n");
    });
    $etags = ['dev.env' => hash('sha256', (string) file_get_contents($this->dir.'/dev.env'))];
    [$status, $saved, $raw] = sgnCall($api, '/api/save', ['etags' => $etags, 'changes' => [['op' => 'set', 'column' => 'dev', 'name' => 'A', 'value' => 'saved']]], null);

    expect($status)->toBe(200)
        ->and($raw)->toContain('"saved"')
        ->and(json_encode($saved['matrix']))->not->toContain('behind-the-back')
        ->and($saved['signatures']['envs']['prod']['sha256'])->toBe($before['prod'])
        ->and($saved['signatures']['envs']['prod']['sha256'])->not->toBe($session->manifestHashes()['prod']);
});

it('warns about a signing key that shares its key id with a trusted one (full public keys are compared)', function (): void {
    // two different keys with the same key id (found by a birthday search)
    $a = SigningKey::fromSeed('POBWd2DcTDPsgVbfILO0dq8/FyUT22DkYGKwj40PZSI=');
    $b = SigningKey::fromSeed('3RzOimqEtJFlGS9dC5Cwj3AgilY1//cfzF5SYEB+BCM=');
    expect($a->keyId())->toBe($b->keyId())->and($a->publicKey())->not->toBe($b->publicKey());

    $session = new SigningSession($this->vault, TrustedKeys::fromString($b->publicKey()), new SigningKeyResolver($this->dir, null, fn (string $n): ?string => $n === 'VAULT_SIGNING_KEY' ? $a->seed() : null));
    $api = new EditorApi($this->vault, unlock: new KeyUnlock, signing: $session);
    [, $data] = sgnCall($api, '/api/matrix', null, null, 'GET');
    [$status, $signed] = sgnCall($api, '/api/sign', sgnBody($data, ['dev'], ['confirmReview' => true]), $data['revealKey']);

    expect($status)->toBe(200)
        ->and($signed['warning'])->toContain('is not in VAULT_SIGNING_PUBLIC_KEYS')
        ->and($signed['signatures']['attention']['untrusted'])->toBe(['dev']);
});

it('signs an environment named __proto__ (the hash map is an object whose own key survives)', function (): void {
    file_put_contents($this->dir.'/__proto__.env', "A=1\n");
    $session = new SigningSession($this->vault, TrustedKeys::fromString($this->key->publicKey()), new SigningKeyResolver($this->dir, null, fn (string $n): ?string => $n === 'VAULT_SIGNING_KEY' ? $this->key->seed() : null));
    $api = new EditorApi($this->vault, unlock: new KeyUnlock, signing: $session);
    [, $data, $raw] = sgnCall($api, '/api/matrix', null, null, 'GET');

    expect($raw)->toContain('"__proto__":{');

    $body = json_encode(['envs' => ['__proto__'], 'expected' => [], 'confirmReview' => true]);
    $body = str_replace('"expected":[]', '"expected":{"__proto__":"'.$data['signatures']['envs']['__proto__']['sha256'].'"}', (string) $body);
    $response = $api->handle(new Request('POST', '/api/sign', '/api/sign', [], ['x-vault-reveal' => $data['revealKey']], $body), 'csrf-token');
    $signed = json_decode($response->body, true);

    expect($response->status)->toBe(200)->and($signed['signed'])->toBe(['__proto__']);
});

it('enforces each key deadline on its own while another key is being unlocked', function (): void {
    $resolver = new SigningKeyResolver($this->dir, null, fn (string $n): ?string => $n === 'VAULT_SIGNING_KEY' ? $this->key->seed() : null);
    $session = new SigningSession($this->vault, TrustedKeys::fromString($this->key->publicKey()), $resolver);
    $reveal = new KeyResolver($this->dir, static fn (): ?string => null);
    $ttl = new KeyTtl;
    $deadline = new KeyTtl;
    $unlock = new KeyUnlock(Editor::unlockCallback($ttl, $deadline), static fn () => null);

    // the signing key is unlocked (its deadline runs), then a longer env-key job starts
    $resolver->resolve();
    $deadline->touch();
    $unlock->begin(new FakeUnlockTarget('dev', 'sleep 5'));

    expect($unlock->running())->toBeTrue()->and($unlock->runningLabel())->toBe('dev');

    Editor::housekeeping($unlock, $ttl, 3600, $reveal, $deadline, 0, $session);

    // the signing seed went at its own deadline although the env-key job still runs
    expect($resolver->isResolved())->toBeFalse()->and($unlock->running())->toBeTrue();

    // and the other way round: the env-key clock is paused only while that key is being unlocked, not while the signing key is
    $unlock->shutdown();
    $ttl->touch();
    $unlock->begin(new FakeUnlockTarget('signing.key', 'sleep 5'));
    $deadline->touch();
    $resolver->resolve();
    Editor::housekeeping($unlock, $ttl, 0, $reveal, $deadline, 0, $session);

    expect($ttl->expired(0))->toBeFalse() // already consumed by housekeeping: the reveal TTL ran out during the signing unlock
        ->and($resolver->isResolved())->toBeTrue(); // the signing clock is paused while it is being unlocked
    $unlock->shutdown();
});

it('does not make a signed environment stale for a layout-only save, whatever the layout changes', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env);
    sgnCall($api, '/api/sign', sgnBody($matrix, ['dev', 'prod'], ['confirmReview' => true]), $token);
    $etags = static fn (string $dir): array => array_combine(['default.env', 'dev.env', 'prod.env'], array_map(static fn (string $file): string => hash('sha256', (string) file_get_contents($dir.'/'.$file)), ['default.env', 'dev.env', 'prod.env']));
    $document = ['version' => 1, 'sections' => [['name' => 'Core', 'note' => 'The *core*', 'items' => [['group' => 'Sub', 'items' => [['heading' => 'First', 'note' => 'A heading'], ['key' => 'A', 'description' => "The A\nvariable"]]]]]]];

    [$status, $saved] = sgnCall($api, '/api/save', ['etags' => $etags($this->dir), 'changes' => [['op' => 'layout', 'document' => $document]]], null);

    expect($status)->toBe(200, json_encode($saved))
        ->and($saved['saved'])->toContain('dev.env')
        ->and(file_get_contents($this->dir.'/dev.env'))->toContain('Core')->toContain('A=2')
        ->and($saved['signatures']['envs']['dev'])->toMatchArray(['status' => 'valid', 'good' => true, 'sessionStale' => false])
        ->and($saved['signatures']['envs']['prod'])->toMatchArray(['status' => 'valid', 'good' => true, 'sessionStale' => false])
        ->and($saved['signatures']['attention'])->toBe(['session' => [], 'preexisting' => [], 'untrusted' => []]);

    // a second layout save (a note and a description changed, the heading dropped) is as quiet
    $document['sections'][0]['note'] = 'Another note';
    $document['sections'][0]['items'][0]['items'] = [['key' => 'A', 'description' => 'Short']]; // the heading is dropped
    [$status, $again] = sgnCall($api, '/api/save', ['etags' => $etags($this->dir), 'changes' => [['op' => 'layout', 'document' => $document]]], null);

    expect($status)->toBe(200)
        ->and($again['signatures']['attention']['session'])->toBe([])
        ->and($again['signatures']['envs']['dev']['good'])->toBeTrue();
});

it('attributes parking and restoring a definition to the session, and signs the result', function (): void {
    [$api, $token, , $matrix] = sgnApi($this, $this->env);
    sgnCall($api, '/api/sign', sgnBody($matrix, ['dev', 'prod'], ['confirmReview' => true]), $token);
    $etag = static fn (string $dir): array => ['dev.env' => hash('sha256', (string) file_get_contents($dir.'/dev.env'))];

    [$status, $parked] = sgnCall($api, '/api/save', ['etags' => $etag($this->dir), 'changes' => [['op' => 'disable', 'column' => 'dev', 'name' => 'A']]], null);

    expect($status)->toBe(200)
        ->and(file_get_contents($this->dir.'/dev.env'))->toContain('#~ A=2')
        ->and($parked['signatures']['envs']['dev'])->toMatchArray(['status' => 'stale', 'sessionStale' => true])
        ->and($parked['signatures']['envs']['prod']['good'])->toBeTrue()
        ->and($parked['signatures']['attention']['session'])->toBe(['dev']);

    [, $signed] = sgnCall($api, '/api/sign', sgnBody(['signatures' => $parked['signatures']], ['dev']), $token);
    expect($signed['signatures']['envs']['dev']['good'])->toBeTrue();

    // the parked text is not signed: editing it by hand (outside the editor) keeps the signature
    file_put_contents($this->dir.'/dev.env', str_replace('#~ A=2', '#~ A=other', (string) file_get_contents($this->dir.'/dev.env')));
    [, $now] = sgnCall($api, '/api/matrix', null, null, 'GET');
    expect($now['signatures']['envs']['dev']['good'])->toBeTrue();

    [, $restored] = sgnCall($api, '/api/save', ['etags' => $etag($this->dir), 'changes' => [['op' => 'enable', 'column' => 'dev', 'name' => 'A']]], null);
    expect($restored['signatures']['envs']['dev'])->toMatchArray(['status' => 'stale', 'sessionStale' => true]);
});
