<?php

declare(strict_types=1);

use KDuma\ConfigVault\AgeEnvelope;
use KDuma\ConfigVault\AgeIdentities;
use KDuma\ConfigVault\Editor\EditorApi;
use KDuma\ConfigVault\Editor\Http\Request;
use KDuma\ConfigVault\Editor\KeyUnlock;
use KDuma\ConfigVault\Editor\PromptBroker;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Tests\Fixtures\Age\Bech32;
use KDuma\ConfigVault\UserConfig;
use KDuma\ConfigVault\Vault;

/** @return array{int, array<string, mixed>|null, string} */
function promptCall(EditorApi $api, string $path, array $body, ?string $revealKey): array
{
    $headers = $revealKey !== null ? ['x-vault-reveal' => $revealKey] : [];
    $response = $api->handle(new Request('POST', $path, $path, [], $headers, json_encode($body)), 'csrf-token');
    $data = json_decode($response->body, true);

    return [$response->status, is_array($data) ? $data : null, $response->body];
}

/**
 * Sets up the fake age + fake plugin and an editor API whose key command is the fake age (or, with $envelope, whose age envelope is read
 * by a fake `age` binary on PATH with an identities.txt holding the fake plugin identity).
 *
 * @return array{EditorApi, string, KeyResolver, ArrayObject<int, PromptBroker>} the last one collects the brokers that were created
 */
function promptSetup(object $t, string $identity, float $sleep = 2.5, int $timeout = 120, int $promptSeconds = 120, bool $envelope = false): array
{
    $fixtures = dirname(__DIR__, 2).'/Fixtures/age';
    $php = escapeshellarg(PHP_BINARY).' -n';
    file_put_contents($t->tools.'/age-plugin-fake', "#!/bin/sh\necho \$\$ > ".escapeshellarg($t->root.'/plugin.pid').'; FAKE_PLUGIN_KEY='.escapeshellarg($t->pair->secretKey()).' FAKE_PLUGIN_SLEEP='.$sleep.' FAKE_PLUGIN_DUMP='.escapeshellarg($t->root.'/plugin.env').' exec '.$php.' '.escapeshellarg($fixtures.'/fake-plugin.php')." \"\$@\"\n");
    chmod($t->tools.'/age-plugin-fake', 0755);
    file_put_contents($t->root.'/identity.txt', $identity."\n");
    putenv('PATH='.$t->tools.':'.$t->originalPath);

    $env = $envelope ? [] : ['VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' => $php.' '.escapeshellarg($fixtures.'/fake-age.php').' -d -i '.escapeshellarg($t->root.'/identity.txt').' vault/production.decrypt.key.age'];
    $keys = new KeyResolver($t->dir, static fn (string $name): ?string => $env[$name] ?? null, $timeout);

    if ($envelope) {
        file_put_contents($t->tools.'/age', "#!/bin/sh\nexec ".$php.' '.escapeshellarg($fixtures.'/fake-age.php')." \"\$@\"\n");
        chmod($t->tools.'/age', 0755);
        file_put_contents($t->dir.'/production.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
        mkdir($t->root.'/xdg/config-vault', 0777, true);
        file_put_contents($t->root.'/xdg/config-vault/identities.txt', $identity."\n");
        $keys->useEnvelope(new AgeEnvelope($t->dir, new AgeIdentities(new UserConfig(fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $t->root.'/xdg' : null)), $timeout));
    }

    $brokers = new ArrayObject;
    $unlock = new KeyUnlock($keys, null, static function () use ($brokers): ?PromptBroker {
        $broker = PromptBroker::create();
        $brokers->append($broker);

        return $broker;
    }, $promptSeconds);
    $api = new EditorApi(new Vault($t->dir), keys: $keys, unlock: $unlock);
    $matrix = json_decode($api->handle(new Request('GET', '/api/matrix', '/api/matrix', [], [], ''), 'csrf-token')->body, true);

    return [$api, $matrix['revealKey'], $keys, $brokers];
}

/** Polls the status until $until says so (or the job ended) and records every response body in $t->bodies. */
function promptPoll(object $t, EditorApi $api, string $key, string $job, ?callable $until = null, float $seconds = 15): array
{
    $deadline = microtime(true) + $seconds;

    do {
        [, $data, $body] = promptCall($api, '/api/key/status', ['job' => $job], $key);
        $t->bodies[] = $body;
        usleep(30_000);
    } while ($data['state'] === 'running' && ! ($until !== null && $until($data)) && microtime(true) < $deadline);

    return $data;
}

function promptAnswer(object $t, EditorApi $api, string $key, string $job, array $prompt, array $answer): array
{
    $result = promptCall($api, '/api/key/answer', ['job' => $job, 'prompt' => $prompt['id']] + $answer, $key);
    $t->bodies[] = $result[2];

    return $result;
}

function promptStart(object $t, EditorApi $api, string $key): string
{
    [$status, $data] = promptCall($api, '/api/reveal', $t->cell, $key);
    expect($status)->toBe(202);

    return $data['job'];
}

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-prompt-'.bin2hex(random_bytes(4));
    $this->dir = $this->root.'/vault';
    $this->tools = $this->root.'/tools';
    mkdir($this->dir, 0775, true);
    mkdir($this->tools);
    $this->originalPath = (string) getenv('PATH');
    $this->bodies = [];
    $this->pair = KeyPair::generate();
    $this->secret = 'hunter2-'.bin2hex(random_bytes(6));
    $vault = new Vault($this->dir);
    file_put_contents($this->dir.'/.gitignore', implode("\n", Vault::GITIGNORE_PATTERNS)."\n");
    file_put_contents($this->dir.'/default.env', "APP=base\n");
    file_put_contents($this->dir.'/production.public.key', $this->pair->publicKey());
    file_put_contents($this->dir.'/production.env', 'TOKEN='.$vault->encrypt('production', 'TOKEN', $this->secret)."\n");
    $this->cell = ['column' => 'production', 'name' => 'TOKEN'];
})->skip(PHP_OS_FAMILY === 'Windows');

afterEach(function (): void {
    putenv('PATH='.$this->originalPath);

    foreach ([$this->dir, $this->tools, $this->root.'/xdg/config-vault', $this->root.'/xdg', $this->root] as $directory) {
        foreach (glob($directory.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        is_dir($directory) && rmdir($directory);
    }
});

it('answers the PIN in the browser and then reveals', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $job = promptStart($this, $api, $key);
    $status = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']));

    expect($status['prompt'])->toMatchArray(['kind' => 'secret', 'source' => 'fake', 'text' => 'Enter PIN for YubiKey with serial 12345678'])
        ->and($status['prompt']['id'])->toBeInt();

    [$code, , $body] = promptAnswer($this, $api, $key, $job, $status['prompt'], ['value' => '123456']);

    expect($code)->toBe(204)->and($body)->toBe('');

    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('done')->and($final)->not->toHaveKey('prompt')->not->toHaveKey('error');

    [$code, $data] = promptCall($api, '/api/reveal', $this->cell, $key);

    expect($code)->toBe(200)->and($data['value'])->toBe($this->secret)
        ->and(implode("\n", $this->bodies))->not->toMatch('/(?<![0-9A-Za-z])123456(?![0-9A-Za-z])/')->toContain('serial 12345678')
        ->and(implode("\n", $this->bodies))->not->toContain($this->pair->secretKey());
});

it('asks again with the plugin text when the PIN is too short', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $job = promptStart($this, $api, $key);
    $first = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];

    promptAnswer($this, $api, $key, $job, $first, ['value' => '12345']);

    $second = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']) && $s['prompt']['id'] !== $first['id'])['prompt'];

    expect($second['text'])->toBe('PIN was too short. Enter PIN for YubiKey with serial 12345678')
        ->and($second['id'])->not->toBe($first['id']);

    // the first prompt is stale now
    expect(promptAnswer($this, $api, $key, $job, $first, ['value' => '123456']))->toBe([409, ['error' => 'stale_prompt'], '{"error":"stale_prompt"}']);

    promptAnswer($this, $api, $key, $job, $second, ['value' => '123456']);

    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('done')->and(implode("\n", $this->bodies))->toContain('serial 12345678')->not->toContain('serial [redacted]');
});

it('fails with the exact plugin error and the tries left after a wrong PIN', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $job = promptStart($this, $api, $key);
    $prompt = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    promptAnswer($this, $api, $key, $job, $prompt, ['value' => '654321x']);
    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('failed')
        ->and($final['error']['detail'])->toContain('age: error: fake plugin: Invalid PIN (2 tries remaining before it is blocked)')
        ->and($final['error']['triesLeft'])->toBe(2)
        ->and($final['error'])->not->toHaveKey('locked')
        ->and(json_encode($final))->not->toContain('654321x');

    // the plugin error is also kept when stderr does not carry it
    expect(implode("\n", $this->bodies))->not->toContain('654321x');
});

it('answers a confirmation, then asks for the PIN', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1CONFIRM');
    $job = promptStart($this, $api, $key);
    $confirm = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];

    expect($confirm)->toMatchArray(['kind' => 'confirm', 'text' => 'Please insert YubiKey with serial 12345678', 'yes' => 'YubiKey is plugged in', 'no' => 'Skip this YubiKey']);

    expect(promptAnswer($this, $api, $key, $job, $confirm, ['confirm' => true])[0])->toBe(204);

    $pin = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']) && $s['prompt']['id'] !== $confirm['id'])['prompt'];

    expect($pin['kind'])->toBe('secret');

    promptAnswer($this, $api, $key, $job, $pin, ['value' => '123456']);

    expect(promptPoll($this, $api, $key, $job)['state'])->toBe('done');
});

it('fails when the device is skipped', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1CONFIRM');
    $job = promptStart($this, $api, $key);
    $confirm = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    promptAnswer($this, $api, $key, $job, $confirm, ['confirm' => false]);
    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('failed')->and($final['error']['detail'])->toContain('age: error: fake plugin: No YubiKey available');
});

it('shows plugin messages in the log', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1MSG');
    $job = promptStart($this, $api, $key);
    $status = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']));

    expect($status['log'])->toContain('age-plugin-fake: Using the fake YubiKey');

    promptAnswer($this, $api, $key, $job, $status['prompt'], ['value' => '123456']);

    expect(promptPoll($this, $api, $key, $job)['state'])->toBe('done');
});

it('hands a dismissed prompt to age, which fails it without a terminal', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $job = promptStart($this, $api, $key);
    $prompt = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];

    expect(promptAnswer($this, $api, $key, $job, $prompt, ['dismiss' => true])[0])->toBe(204);

    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('failed')->and($final['error']['detail'])->toContain('age: error: fake plugin: PIN entry cancelled');
});

it('fails the prompt on request', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $job = promptStart($this, $api, $key);
    $prompt = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    promptAnswer($this, $api, $key, $job, $prompt, ['fail' => true]);

    expect(promptPoll($this, $api, $key, $job)['state'])->toBe('failed');
});

it('cancels during a prompt: the processes are gone and the broker directory too', function (): void {
    [$api, $key, , $brokers] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $job = promptStart($this, $api, $key);
    promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']));
    $dir = $brokers[0]->directory();
    $pid = (int) trim((string) file_get_contents($this->root.'/plugin.pid'));

    expect(is_dir($dir))->toBeTrue()->and(promptCall($api, '/api/key/cancel', ['job' => $job], $key)[0])->toBe(204)
        ->and(promptCall($api, '/api/key/status', ['job' => $job], $key)[1]['state'])->toBe('cancelled')
        ->and(is_dir($dir))->toBeFalse();

    $deadline = microtime(true) + 5;

    do {
        exec('kill -0 '.$pid.' 2>/dev/null', $output, $alive);
        usleep(50_000);
    } while ($alive === 0 && microtime(true) < $deadline);

    expect($alive)->not->toBe(0);
});

it('reports waiting-device while the plugin is silent after the PIN', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1SLOW', sleep: 3.0);
    $job = promptStart($this, $api, $key);
    $prompt = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    promptAnswer($this, $api, $key, $job, $prompt, ['value' => '123456']);
    $waiting = promptPoll($this, $api, $key, $job, fn (array $s): bool => ($s['status'] ?? null) === 'waiting-device');

    expect($waiting['status'])->toBe('waiting-device');

    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('done')->and($final)->not->toHaveKey('status');
});

it('does not count the time a prompt waits against the command timeout', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN', timeout: 2);
    $job = promptStart($this, $api, $key);
    $prompt = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    $until = microtime(true) + 3.2;

    while (microtime(true) < $until) {
        $status = promptCall($api, '/api/key/status', ['job' => $job], $key)[1];
        expect($status['state'])->toBe('running')->and($status['prompt']['id'])->toBe($prompt['id']);
        usleep(200_000);
    }

    promptAnswer($this, $api, $key, $job, $prompt, ['value' => '123456']);

    expect(promptPoll($this, $api, $key, $job)['state'])->toBe('done');
});

it('fails a prompt nobody answers within its own limit', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN', promptSeconds: 1);
    $job = promptStart($this, $api, $key);
    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('failed');
});

it('validates answers: 403, 404, 409 and 422 without ever echoing the value', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $job = promptStart($this, $api, $key);
    $prompt = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    $id = $prompt['id'];

    expect(promptCall($api, '/api/key/answer', ['job' => $job, 'prompt' => $id, 'value' => 'zz'], null)[0])->toBe(403)
        ->and(promptCall($api, '/api/key/answer', ['job' => 'nope', 'prompt' => $id, 'value' => 'zz'], $key)[0])->toBe(404)
        ->and(promptCall($api, '/api/key/answer', ['job' => $job, 'prompt' => $id + 5, 'value' => 'zz'], $key)[0])->toBe(409);

    foreach ([
        ['job' => $job, 'prompt' => $id],
        ['job' => $job, 'prompt' => $id, 'value' => 'secretvalue', 'fail' => true],
        ['job' => $job, 'prompt' => $id, 'value' => 5],
        ['job' => $job, 'prompt' => $id, 'confirm' => 'yes'],
        ['job' => $job, 'prompt' => $id, 'dismiss' => false],
        ['job' => $job, 'prompt' => '1', 'value' => 'secretvalue'],
        ['job' => $job, 'value' => 'secretvalue'],
        ['job' => $job, 'prompt' => $id, 'value' => 'secretvalue', 'extra' => 1],
    ] as $body) {
        [$status, , $text] = promptCall($api, '/api/key/answer', $body, $key);

        expect($status)->toBe(422)->and($text)->not->toContain('secretvalue');
    }

    promptCall($api, '/api/key/cancel', ['job' => $job], $key);

    // nothing to answer once the job is over
    expect(promptCall($api, '/api/key/answer', ['job' => $job, 'prompt' => $id, 'value' => 'zz'], $key)[0])->toBe(409);
});

it('runs without a broker like before', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $keys = new KeyResolver($this->dir, fn (string $n): ?string => $n === 'VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION' ? 'echo "hello" >&2; printf %s '.escapeshellarg($this->pair->secretKey()) : null);
    $api = new EditorApi(new Vault($this->dir), keys: $keys, unlock: new KeyUnlock($keys, null, static fn () => null));
    $key = json_decode($api->handle(new Request('GET', '/api/matrix', '/api/matrix', [], [], ''), 'csrf-token')->body, true)['revealKey'];
    $job = promptStart($this, $api, $key);

    expect(promptPoll($this, $api, $key, $job)['state'])->toBe('done');
});

it('passes through to the real plugin when the editor cannot be reached', function (?string $socket): void {
    promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/age';
    $shims = $this->root.'/shims';
    mkdir($shims);
    file_put_contents($shims.'/age-plugin-fake', "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(dirname(__DIR__, 3).'/resources/helper/prompt-helper.php').' plugin '.escapeshellarg($this->tools.'/age-plugin-fake')." \"\$@\"\n");
    chmod($shims.'/age-plugin-fake', 0755);

    $env = ['PATH' => $shims.':'.$this->tools.':'.$this->originalPath, 'VAULT_PROMPT_TOKEN' => 'x'] + ($socket !== null ? ['VAULT_PROMPT_SOCKET' => $socket] : []);
    $process = proc_open([PHP_BINARY, '-n', $fixtures.'/fake-age.php', '-d', '-i', $this->root.'/identity.txt', 'x'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);

    expect(proc_close($process))->toBe(1)->and($stdout)->toBe('')->and($stderr)->toContain('age: error: fake plugin: PIN entry cancelled');

    unlink($shims.'/age-plugin-fake');
    rmdir($shims);
})->with(['no socket' => [null], 'dead socket' => ['/nonexistent/s']]);

it('asks the PIN in the browser for the age envelope too', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN', envelope: true);
    $job = promptStart($this, $api, $key);
    $status = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']));

    expect($status['prompt'])->toMatchArray(['kind' => 'secret', 'source' => 'fake', 'text' => 'Enter PIN for YubiKey with serial 12345678']);

    expect(promptAnswer($this, $api, $key, $job, $status['prompt'], ['value' => '123456'])[0])->toBe(204);

    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('done')->and($final)->not->toHaveKey('error');

    [$code, $data] = promptCall($api, '/api/reveal', $this->cell, $key);

    expect($code)->toBe(200)->and($data['value'])->toBe($this->secret)
        ->and(implode("\n", $this->bodies))->not->toMatch('/(?<![0-9A-Za-z])123456(?![0-9A-Za-z])/')->not->toContain($this->pair->secretKey());
});

it('fails the age envelope with its own message, the plugin detail and the tries left after a wrong PIN', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN', envelope: true);
    $job = promptStart($this, $api, $key);
    $prompt = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    promptAnswer($this, $api, $key, $job, $prompt, ['value' => '654321x']);
    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('failed')
        ->and($final['error']['message'])->toBe('Vault: reading production.decrypt.key.age with your age identities for environment "production" failed (exit code 1).')
        ->and($final['error']['detail'])->toContain('age: error: fake plugin: Invalid PIN (2 tries remaining before it is blocked)')
        ->and($final['error']['triesLeft'])->toBe(2)
        ->and(json_encode($final))->not->toContain('654321x');
});

it('gives a plugin that asks again after a timed out prompt its own time window', function (): void {
    [$api, $key] = promptSetup($this, 'AGE-PLUGIN-FAKE-1REASK', promptSeconds: 1);
    $job = promptStart($this, $api, $key);
    $first = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    $second = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']) && $s['prompt']['id'] !== $first['id'])['prompt'];
    $seen = microtime(true);

    expect($second['text'])->toStartWith('Second question. ');

    // the re-asked prompt must stay (it used to be failed at once, on the clock of the first one)
    while (microtime(true) - $seen < 0.6) {
        $status = promptCall($api, '/api/key/status', ['job' => $job], $key)[1];
        expect($status['state'])->toBe('running')->and($status['prompt']['id'])->toBe($second['id']);
        usleep(100_000);
    }

    promptAnswer($this, $api, $key, $job, $second, ['value' => '123456']);

    expect(promptPoll($this, $api, $key, $job)['state'])->toBe('done');
});

it('starts the real plugin without the editor socket, its token and the shim directory', function (): void {
    [$api, $key, , $brokers] = promptSetup($this, 'AGE-PLUGIN-FAKE-1PIN');
    $job = promptStart($this, $api, $key);
    $prompt = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    $shims = $brokers[0]->directory().'/bin';
    promptAnswer($this, $api, $key, $job, $prompt, ['value' => '123456']);

    expect(promptPoll($this, $api, $key, $job)['state'])->toBe('done');

    $seen = json_decode((string) file_get_contents($this->root.'/plugin.env'), true);

    expect($seen['socket'])->toBeFalse()->and($seen['token'])->toBeFalse()
        ->and($seen['path'])->not->toContain($shims)->toContain($this->tools);
    @unlink($this->root.'/plugin.env');
});

it('stops the real plugin when age dies', function (): void {
    promptSetup($this, 'AGE-PLUGIN-FAKE-1SLOW', sleep: 30);
    $broker = PromptBroker::create();
    $fixtures = dirname(__DIR__, 2).'/Fixtures/age';
    $env = $broker->environment(['PATH' => $this->tools.':'.$this->originalPath]) + ['HOME' => $this->root];
    $age = proc_open([PHP_BINARY, '-n', $fixtures.'/fake-age.php', '-d', '-i', $this->root.'/identity.txt', 'x'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $deadline = microtime(true) + 10;
    $answered = false;

    // the PIN is given, the plugin now waits (30 s) for a device
    while (! $answered && microtime(true) < $deadline) {
        $broker->pump();
        $prompt = $broker->prompt();
        $answered = $prompt !== null && $broker->answer($prompt['id'], ['value' => '123456']);
        usleep(20_000);
    }

    expect($answered)->toBeTrue();

    $pid = 0;

    while ($pid === 0 && microtime(true) < $deadline) {
        $pid = (int) @file_get_contents($this->root.'/plugin.pid');
        usleep(20_000);
    }

    usleep(300_000);
    $alive = static function () use ($pid): bool {
        exec('kill -0 '.$pid.' 2>/dev/null', $output, $code);

        return $code === 0;
    };

    expect($pid)->toBeGreaterThan(0)->and($alive())->toBeTrue();

    proc_terminate($age, 9); // age is gone without a word

    $deadline = microtime(true) + 10;

    while ($alive() && microtime(true) < $deadline) {
        usleep(50_000);
    }

    $stillAlive = $alive();
    $stillAlive && exec('kill -9 '.$pid);
    proc_close($age);
    $broker->close();

    expect($stillAlive)->toBeFalse();
});

/**
 * The real `age` binary reads the age envelope through the editor's shim and prompt helper, with an independent plugin (age-plugin-test.php,
 * which shares no code with the helper): the vault key is encrypted with `age -r` for a made up recipient of that plugin.
 *
 * @param  array<string, string>  $plugin  environment of the plugin, see the fixture
 * @return array{EditorApi, string, ArrayObject<int, PromptBroker>}
 */
function realAgeSetup(object $t, array $plugin): array
{
    $fixtures = dirname(__DIR__, 2).'/Fixtures/age';
    require_once $fixtures.'/Bech32.php';

    $assign = '';

    foreach ($plugin + ['PLUGIN_DUMP' => $t->root.'/plugin.env'] as $name => $value) {
        $assign .= $name.'='.escapeshellarg($value).' ';
    }

    file_put_contents($t->tools.'/age-plugin-test', "#!/bin/sh\n".$assign.'exec '.escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($fixtures.'/age-plugin-test.php')." \"\$@\"\n");
    chmod($t->tools.'/age-plugin-test', 0755);
    putenv('PATH='.$t->tools.':'.$t->originalPath);

    $data = random_bytes(32);
    $recipient = Bech32::encode('age1test', $data);
    $identity = strtoupper(Bech32::encode('age-plugin-test-', $data));
    $process = proc_open(['age', '-r', $recipient, '-o', $t->dir.'/production.decrypt.key.age'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $t->pair->secretKey()."\n");
    fclose($pipes[0]);
    $errors = stream_get_contents($pipes[2]);

    expect(proc_close($process))->toBe(0, 'age -r failed: '.$errors);

    mkdir($t->root.'/xdg/config-vault', 0777, true);
    file_put_contents($t->root.'/xdg/config-vault/identities.txt', $identity."\n");

    $keys = new KeyResolver($t->dir, static fn (string $name): ?string => null, 120);
    $keys->useEnvelope(new AgeEnvelope($t->dir, new AgeIdentities(new UserConfig(fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $t->root.'/xdg' : null)), 120));
    $brokers = new ArrayObject;
    $unlock = new KeyUnlock($keys, null, static function () use ($brokers): ?PromptBroker {
        $broker = PromptBroker::create();
        $brokers->append($broker);

        return $broker;
    });
    $api = new EditorApi(new Vault($t->dir), keys: $keys, unlock: $unlock);
    $matrix = json_decode($api->handle(new Request('GET', '/api/matrix', '/api/matrix', [], [], ''), 'csrf-token')->body, true);

    return [$api, $matrix['revealKey'], $brokers];
}

it('unlocks with the real age binary through the proxy: message in the log, PIN prompt, reveal', function (): void {
    [$api, $key, $brokers] = realAgeSetup($this, ['PLUGIN_MSG' => 'Hello from the test plugin', 'PLUGIN_CONFIRM' => 'Insert the test device']);
    $job = promptStart($this, $api, $key);
    $confirm = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];

    expect($confirm)->toMatchArray(['kind' => 'confirm', 'source' => 'test', 'text' => 'Insert the test device', 'yes' => 'Inserted', 'no' => 'Skip']);

    promptAnswer($this, $api, $key, $job, $confirm, ['confirm' => true]);

    $pin = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']) && $s['prompt']['id'] !== $confirm['id']);

    expect($pin['prompt'])->toMatchArray(['kind' => 'secret', 'source' => 'test', 'text' => 'Enter the test PIN'])
        ->and($pin['log'])->toBe(['age-plugin-test: Hello from the test plugin']); // real age discards the plugin's stderr: once, from the broker

    promptAnswer($this, $api, $key, $job, $pin['prompt'], ['value' => '123456']);
    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('done')->and($final)->not->toHaveKey('error')->and($final['log'])->toBe(['age-plugin-test: Hello from the test plugin']);

    [$code, $data] = promptCall($api, '/api/reveal', $this->cell, $key);
    $seen = json_decode((string) file_get_contents($this->root.'/plugin.env'), true);

    expect($code)->toBe(200)->and($data['value'])->toBe($this->secret)
        ->and($seen['socket'])->toBeFalse()->and($seen['token'])->toBeFalse()->and($seen['path'])->not->toContain($brokers[0]->directory())
        ->and(implode("\n", $this->bodies))->not->toMatch('/(?<![0-9A-Za-z])123456(?![0-9A-Za-z])/')->not->toContain($this->pair->secretKey())
        ->and(is_dir($brokers[0]->directory()))->toBeFalse();
    @unlink($this->root.'/plugin.env');
})->skip(fn (): bool => trim((string) shell_exec('command -v age 2>/dev/null')) === '', 'the age binary is not installed');

it('fails with the exact plugin error with the real age binary after a wrong PIN, and asks again when the plugin does', function (bool $retry): void {
    [$api, $key] = realAgeSetup($this, $retry ? ['PLUGIN_RETRY' => '1'] : []);
    $job = promptStart($this, $api, $key);
    $first = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']))['prompt'];
    promptAnswer($this, $api, $key, $job, $first, ['value' => '654321x']);

    if ($retry) {
        $second = promptPoll($this, $api, $key, $job, fn (array $s): bool => isset($s['prompt']) && $s['prompt']['id'] !== $first['id'])['prompt'];

        expect($second['text'])->toBe('Wrong, again: Enter the test PIN');

        promptAnswer($this, $api, $key, $job, $second, ['value' => '123456']);

        expect(promptPoll($this, $api, $key, $job)['state'])->toBe('done');

        return;
    }

    $final = promptPoll($this, $api, $key, $job);

    expect($final['state'])->toBe('failed')
        ->and($final['error']['detail'])->toContain('age: error: test plugin: Invalid PIN (2 tries remaining before it is blocked)')
        ->and($final['error']['triesLeft'])->toBe(2)
        ->and(json_encode($final))->not->toContain('654321x');
    @unlink($this->root.'/plugin.env');
})->with(['wrong PIN fails' => [false], 'plugin asks again' => [true]])->skip(fn (): bool => trim((string) shell_exec('command -v age 2>/dev/null')) === '', 'the age binary is not installed');
