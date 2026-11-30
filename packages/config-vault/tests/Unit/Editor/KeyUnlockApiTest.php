<?php

declare(strict_types=1);

use KDuma\ConfigVault\AgeEnvelope;
use KDuma\ConfigVault\AgeIdentities;
use KDuma\ConfigVault\Editor\EditorApi;
use KDuma\ConfigVault\Editor\Http\Request;
use KDuma\ConfigVault\Editor\KeyUnlock;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\UserConfig;
use KDuma\ConfigVault\Vault;

/** @return array{int, array<string, mixed>|null, string} */
function unlockCall(EditorApi $api, string $path, array $body, ?string $revealKey, string $method = 'POST'): array
{
    $headers = $revealKey !== null ? ['x-vault-reveal' => $revealKey] : [];
    $response = $api->handle(new Request($method, $path, $path, [], $headers, json_encode($body)), 'csrf-token');
    $data = json_decode($response->body, true);

    return [$response->status, is_array($data) ? $data : null, $response->body];
}

/** @param  array<string, string>  $env */
function unlockApi(object $t, array $env, int $timeout = 120): array
{
    $reader = static fn (string $name): ?string => $env[$name] ?? null;
    $keys = new KeyResolver($t->dir, $reader, $timeout);
    $unlocked = 0;
    $api = new EditorApi(new Vault($t->dir), keys: $keys, unlock: new KeyUnlock($keys, static function () use (&$unlocked): void {
        $unlocked++;
    }));
    $matrix = json_decode($api->handle(new Request('GET', '/api/matrix', '/api/matrix', [], [], ''), 'csrf-token')->body, true);

    return [$api, $matrix['revealKey'], $keys];
}

/** Enables an envelope for production backed by a fake `age` (the script body runs instead of age) on PATH. */
function unlockFakeEnvelope(object $t, KeyResolver $keys, string $ageBody): void
{
    $bin = $t->root.'/bin';
    @mkdir($bin);
    file_put_contents($t->root.'/secret.txt', $t->pair->secretKey()."\n");
    file_put_contents($bin.'/age', "#!/bin/sh\n".str_replace('SECRET', $t->root.'/secret.txt', $ageBody)."\n");
    chmod($bin.'/age', 0755);
    $t->oldPath = (string) getenv('PATH');
    putenv('PATH='.$bin.':'.$t->oldPath);
    file_put_contents($t->dir.'/production.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    @mkdir($t->root.'/xdg/config-vault', 0777, true);
    file_put_contents($t->root.'/xdg/config-vault/identities.txt', "AGE-SECRET-KEY-1ABC\n");
    $keys->useEnvelope(new AgeEnvelope($t->dir, new AgeIdentities(new UserConfig(fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $t->root.'/xdg' : null))));
}

/** @return array<string, mixed> */
function unlockWait(EditorApi $api, string $key, string $job): array
{
    $deadline = microtime(true) + 15;

    do {
        [, $data] = unlockCall($api, '/api/key/status', ['job' => $job], $key);
        usleep(50_000);
    } while ($data['state'] === 'running' && microtime(true) < $deadline);

    return $data;
}

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-unlock-'.bin2hex(random_bytes(4));
    $this->dir = $this->root.'/vault';
    mkdir($this->dir, 0775, true);
    $this->pair = KeyPair::generate();
    $this->secret = 'hunter2-'.bin2hex(random_bytes(6));
    $vault = new Vault($this->dir);
    file_put_contents($this->dir.'/.gitignore', implode("\n", Vault::GITIGNORE_PATTERNS)."\n");
    file_put_contents($this->dir.'/default.env', "APP=base\n");
    file_put_contents($this->dir.'/production.public.key', $this->pair->publicKey());
    file_put_contents($this->dir.'/production.env', "PLAIN=1\nTOKEN=".$vault->encrypt('production', 'TOKEN', $this->secret)."\n");
    $other = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $other->publicKey());
    file_put_contents($this->dir.'/staging.env', 'TOKEN='.$vault->encrypt('staging', 'TOKEN', 'x')."\n");
    $this->cell = ['column' => 'production', 'name' => 'TOKEN'];
    $this->goodCommand = 'printf %s '.escapeshellarg($this->pair->secretKey());
});

afterEach(function (): void {
    isset($this->oldPath) && putenv('PATH='.$this->oldPath);

    foreach (['/bin/age', '/secret.txt', '/xdg/config-vault/identities.txt'] as $file) {
        is_file($this->root.$file) && unlink($this->root.$file);
    }

    foreach (['/bin', '/xdg/config-vault', '/xdg'] as $dir) {
        is_dir($this->root.$dir) && rmdir($this->root.$dir);
    }

    foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
        is_file($file) && unlink($file);
    }
    @rmdir($this->dir);
    @rmdir($this->root);
});

it('answers 202, then done, then reveals with 200', function (): void {
    [$api, $key] = unlockApi($this, ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'echo "Touch your YubiKey" >&2; '.$this->goodCommand]);

    [$status, $data, $body] = unlockCall($api, '/api/reveal', $this->cell, $key);

    expect($status)->toBe(202)->and($data['pending'])->toBeTrue()->and($data['env'])->toBe('production')
        ->and($data['job'])->toMatch('/\A[0-9a-f]{16}\z/')
        ->and($body)->not->toContain($this->pair->secretKey());

    $final = unlockWait($api, $key, $data['job']);

    expect($final['state'])->toBe('done')->and($final['log'])->toBe(['Touch your YubiKey'])
        ->and($final)->not->toHaveKey('error')
        ->and(json_encode($final))->not->toContain($this->pair->secretKey());

    [$status, $data, $body] = unlockCall($api, '/api/reveal', $this->cell, $key);

    expect($status)->toBe(200)->and($data['value'])->toBe($this->secret);
});

it('reports a failed job with stderr detail and the parsed tries left', function (): void {
    [$api, $key] = unlockApi($this, ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'echo "age-plugin-yubikey: Invalid PIN (2 tries remaining before it is blocked)" >&2; exit 1']);
    [, $data] = unlockCall($api, '/api/reveal', $this->cell, $key);
    $final = unlockWait($api, $key, $data['job']);

    expect($final['state'])->toBe('failed')
        ->and($final['error']['message'])->toContain('exit code 1')->not->toContain('tries remaining')
        ->and($final['error']['detail'])->toBe(['age-plugin-yubikey: Invalid PIN (2 tries remaining before it is blocked)'])
        ->and($final['error']['triesLeft'])->toBe(2)
        ->and($final['error'])->not->toHaveKey('locked');

    // a retry runs the command again
    [$status, $again] = unlockCall($api, '/api/reveal', $this->cell, $key);

    expect($status)->toBe(202)->and($again['job'])->not->toBe($data['job']);
});

it('flags a locked PIN', function (): void {
    [$api, $key] = unlockApi($this, ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'echo "Error: PIN is blocked" >&2; exit 1']);
    [, $data] = unlockCall($api, '/api/reveal', $this->cell, $key);
    $final = unlockWait($api, $key, $data['job']);

    expect($final['error']['locked'])->toBeTrue();
});

it('never puts the key into a response, even when the command prints it on stderr', function (): void {
    $secret = $this->pair->secretKey();
    [$api, $key] = unlockApi($this, ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'printf %s '.escapeshellarg($secret).'; echo '.escapeshellarg('oops '.$secret).' >&2; exit 1']);
    [, $data] = unlockCall($api, '/api/reveal', $this->cell, $key);
    $bodies = [];
    $deadline = microtime(true) + 15;

    do { // every status body (running and failed) must be free of the key
        [, $status, $bodies[]] = unlockCall($api, '/api/key/status', ['job' => $data['job']], $key);
        usleep(50_000);
    } while ($status['state'] === 'running' && microtime(true) < $deadline);

    expect($status['state'])->toBe('failed')->and(implode("\n", $bodies))->not->toContain($secret)
        ->and(end($bodies))->toContain('[redacted]');
});

it('treats 0 tries remaining as a locked PIN', function (): void {
    [$api, $key] = unlockApi($this, ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'echo "Invalid PIN (0 tries remaining)" >&2; exit 1']);
    [, $data] = unlockCall($api, '/api/reveal', $this->cell, $key);
    $final = unlockWait($api, $key, $data['job']);

    expect($final['error']['triesLeft'])->toBe(0)->and($final['error']['locked'])->toBeTrue();
});

it('lets a reveal that needs no background work proceed while another environment unlocks', function (): void {
    $staging = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $staging->publicKey());
    file_put_contents($this->dir.'/staging.env', 'TOKEN='.(new Vault($this->dir))->encrypt('staging', 'TOKEN', 'stage-value')."\n");
    [$api, $key] = unlockApi($this, [
        'VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'sleep 5; '.$this->goodCommand,
        'VAULT_DECRYPTION_KEY_STAGING' => $staging->secretKey(),
    ]);
    [, $first] = unlockCall($api, '/api/reveal', $this->cell, $key);
    [$status, $data] = unlockCall($api, '/api/reveal', ['column' => 'staging', 'name' => 'TOKEN'], $key);

    expect($status)->toBe(200)->and($data['value'])->toBe('stage-value');

    unlockCall($api, '/api/key/cancel', ['job' => $first['job']], $key);
});

it('answers 409 key_busy for another environment while a job runs, and attaches for the same one', function (): void {
    [$api, $key] = unlockApi($this, [
        'VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'sleep 5; '.$this->goodCommand,
        'VAULT_DECRYPTION_KEY_COMMAND_STAGING' => 'true',
    ]);
    [, $first] = unlockCall($api, '/api/reveal', $this->cell, $key);
    [$status, $busy] = unlockCall($api, '/api/reveal', ['column' => 'staging', 'name' => 'TOKEN'], $key);
    [$sameStatus, $same] = unlockCall($api, '/api/reveal', $this->cell, $key);

    expect($status)->toBe(409)->and($busy)->toBe(['error' => 'key_busy', 'env' => 'production'])
        ->and($sameStatus)->toBe(202)->and($same['job'])->toBe($first['job']);

    unlockCall($api, '/api/key/cancel', ['job' => $first['job']], $key);
});

it('cancels a running job', function (): void {
    [$api, $key] = unlockApi($this, ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'sleep 5; '.$this->goodCommand]);
    [, $data] = unlockCall($api, '/api/reveal', $this->cell, $key);
    $started = microtime(true);
    [$status] = unlockCall($api, '/api/key/cancel', ['job' => $data['job']], $key);
    [, $after] = unlockCall($api, '/api/key/status', ['job' => $data['job']], $key);

    expect($status)->toBe(204)->and($after['state'])->toBe('cancelled')
        ->and(microtime(true) - $started)->toBeLessThan(4.0);

    [$status, $fresh] = unlockCall($api, '/api/reveal', $this->cell, $key); // not memoized: runs again

    expect($status)->toBe(202)->and($fresh['job'])->not->toBe($data['job']);
    unlockCall($api, '/api/key/cancel', ['job' => $fresh['job']], $key);
});

it('answers 404 for an unknown job and 403 without the reveal key', function (): void {
    [$api, $key] = unlockApi($this, ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => $this->goodCommand]);

    expect(unlockCall($api, '/api/key/status', ['job' => 'nope'], $key)[0])->toBe(404)
        ->and(unlockCall($api, '/api/key/cancel', ['job' => 'nope'], $key)[0])->toBe(404)
        ->and(unlockCall($api, '/api/key/status', ['job' => 'nope'], null)[0])->toBe(403)
        ->and(unlockCall($api, '/api/key/cancel', ['job' => 'nope'], str_repeat('a', 43))[0])->toBe(403)
        ->and(unlockCall($api, '/api/reveal', $this->cell, null)[0])->toBe(403)
        ->and(unlockCall($api, '/api/key/status', ['job' => 'x', 'extra' => 1], $key)[0])->toBe(422)
        ->and(unlockCall($api, '/api/key/status', ['job' => 5], $key)[0])->toBe(422)
        ->and($api->handle(new Request('POST', '/api/key/status', '/api/key/status', [], ['x-vault-reveal' => $key], 'nope'), 'c')->status)->toBe(400);
});

it('validates the cell before it starts any key command', function (): void {
    $marker = $this->root.'/ran';
    [$api, $key] = unlockApi($this, ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => 'touch '.escapeshellarg($marker).'; '.$this->goodCommand]);

    foreach ([['production', 'PLAIN'], ['production', 'NOPE'], ['nowhere', 'TOKEN'], ['default', 'TOKEN']] as [$column, $name]) {
        expect(unlockCall($api, '/api/reveal', ['column' => $column, 'name' => $name], $key)[0])->toBe(422);
    }

    sleep(1);

    expect(file_exists($marker))->toBeFalse();
});

it('has no key routes without a key resolver', function (): void {
    $api = new EditorApi(new Vault($this->dir));

    expect(unlockCall($api, '/api/key/status', ['job' => 'x'], 'x')[0])->toBe(404)
        ->and(unlockCall($api, '/api/key/cancel', ['job' => 'x'], 'x')[0])->toBe(404);
});

it('reveals synchronously when the key does not come from a command', function (): void {
    [$api, $key] = unlockApi($this, ['VAULT_DECRYPTION_KEY_PRODUCTION' => $this->pair->secretKey()]);
    [$status, $data] = unlockCall($api, '/api/reveal', $this->cell, $key);

    expect($status)->toBe(200)->and($data['value'])->toBe($this->secret);
});

it('unlocks the age envelope in the background when no key command is set', function (): void {
    [$api, $key, $keys] = unlockApi($this, []);
    unlockFakeEnvelope($this, $keys, 'echo "Touch your YubiKey" >&2; cat SECRET');

    [$status, $data, $body] = unlockCall($api, '/api/reveal', $this->cell, $key);

    expect($status)->toBe(202)->and($data['pending'])->toBeTrue()->and($body)->not->toContain($this->pair->secretKey());

    $final = unlockWait($api, $key, $data['job']);

    expect($final['state'])->toBe('done')->and($final['log'])->toBe(['Touch your YubiKey']);

    [$status, $data] = unlockCall($api, '/api/reveal', $this->cell, $key);

    expect($status)->toBe(200)->and($data['value'])->toBe($this->secret);
});

it('reports a failed envelope with the envelope message, detail and tries left', function (): void {
    [$api, $key, $keys] = unlockApi($this, []);
    unlockFakeEnvelope($this, $keys, 'echo "age-plugin-yubikey: Invalid PIN (2 tries remaining before it is blocked)" >&2; exit 1');

    [, $data] = unlockCall($api, '/api/reveal', $this->cell, $key);
    $final = unlockWait($api, $key, $data['job']);

    expect($final['state'])->toBe('failed')
        ->and($final['error']['message'])->toContain('production.decrypt.key.age')->toContain('exit code 1')->not->toContain('tries remaining')
        ->and($final['error']['detail'])->toBe(['age-plugin-yubikey: Invalid PIN (2 tries remaining before it is blocked)'])
        ->and($final['error']['triesLeft'])->toBe(2);
});
