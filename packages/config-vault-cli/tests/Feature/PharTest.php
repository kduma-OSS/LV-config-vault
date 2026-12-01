<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Tests\CliProject;
use Tests\EditorSession;
use Tests\Runner;
use Tests\Tui\Pty;

/*
 * Smoke test of the built PHAR: CONFIG_VAULT_PHAR=/path/to/config-vault vendor/bin/pest tests/Feature/PharTest.php
 * (bin/build-cli-package produces it as bin/config-vault of the staged package).
 */
function phar(): string
{
    return (string) getenv('CONFIG_VAULT_PHAR');
}

beforeEach(function () {
    if (phar() === '' || ! is_file(phar())) {
        $this->markTestSkipped('CONFIG_VAULT_PHAR does not point to a built PHAR');
    }
});

it('signs and verifies a vault, and notices tampering (phar)', function () {
    signingScenario(phar());
});

it('lists exactly the vault commands (phar)', function () {
    $result = (new CliProject(phar()))->run(['list', '--raw']);

    $names = array_map(
        static fn (string $line): string => explode(' ', $line, 2)[0],
        array_filter(explode("\n", $result->output), static fn (string $line): bool => $line !== ''),
    );

    expect($result->exitCode)->toBe(0)
        ->and($names)->toBe(['access', 'check', 'comment', 'completion', 'disable', 'edit', 'enable', 'export', 'help', 'keys', 'list', 'remove', 'set', 'show', 'sign', 'tui', 'verify', 'yubikey']);
});

it('rejects unknown commands and lists commands without arguments (phar)', function () {
    $project = new CliProject(phar());
    $unknown = $project->run(['sett', 'dev', 'X']);
    $none = $project->run([]);

    expect($unknown->exitCode)->not->toBe(0)
        ->and($unknown->text())->toContain('Command "sett" is not defined')
        ->and($none->exitCode)->toBe(0)
        ->and($none->output)->toContain('Available commands');
});

it('runs the whole workflow in an empty directory (phar)', function () {
    $project = seededProject(phar());

    expect($project->run(['show', 'dev'])->output)->toContain('FOO', 'bar', '******')
        ->and($project->run(['show', 'dev', '--reveal'])->output)->toContain('s3cret-value')
        ->and(json_decode($project->run(['export', 'dev', '--format=json'])->output, true))->toBe(['FOO' => 'bar', 'SECRET' => 's3cret-value'])
        ->and($project->run(['check', 'dev', '--decrypt'])->output)->toContain('Decrypted 2 entries')
        ->and($project->run(['remove', 'dev', 'FOO'])->exitCode)->toBe(0);
});

it('uses --vault-dir and the .env of its project (phar)', function () {
    $project = new CliProject(phar());
    $option = '--vault-dir=sub/vault';
    $project->run(['keys', 'dev', $option]);
    $project->run(['set', 'dev', 'SECRET', $option], input: "v1\n");
    $key = trim($project->read('sub/vault/dev.decrypt.key'));
    unlink($project->path('sub/vault/dev.decrypt.key'));
    $project->write('sub/.env', "VAULT_DECRYPTION_KEY_DEV={$key}\n");

    expect($project->run(['show', 'dev', '--reveal', $option])->output)->toContain('v1');
});

it('refuses to export into public/ and writes nothing next to the phar (phar)', function () {
    $project = seededProject(phar());
    mkdir($project->path('public'));

    $result = $project->run(['export', 'dev', '--output=public/x']);

    expect($result->exitCode)->not->toBe(0)->and($project->path('public/x'))->not->toBeFile();
    expect(is_dir(dirname(phar()).'/storage'))->toBeFalse();
});

it('reports a malformed .env readably (phar)', function () {
    $project = seededProject(phar());
    $project->write('.env', "BROKEN=\"unterminated\n");

    $result = $project->run(['show', 'dev']);

    expect($result->exitCode)->not->toBe(0)->and($result->text())->not->toContain('Stack trace');
});

it('prints a version (phar)', function () {
    expect((new CliProject(phar()))->run(['--version'])->output)->toMatch('/^config-vault \S+/');
});

it('ignores a .env next to the phar (phar)', function () {
    $beside = sys_get_temp_dir().'/config-vault-beside-'.bin2hex(random_bytes(6));
    mkdir($beside, 0700);
    copy(phar(), $beside.'/config-vault');
    chmod($beside.'/config-vault', 0755);
    file_put_contents($beside.'/.env', "VAULT_DECRYPTION_KEY_DEV=bogus\nVAULT_DECRYPTION_KEY_COMMAND_DEV=touch {$beside}/ran\nAPP_NAME=Hijacked\n");

    try {
        $project = seededProject($beside.'/config-vault');
        $key = trim($project->read('vault/dev.decrypt.key'));
        $project->write('.env', "VAULT_DECRYPTION_KEY_DEV={$key}\n");
        unlink($project->path('vault/dev.decrypt.key'));

        // neither overrides the .env of the project, nor the real environment, nor runs the command of the stray .env
        $fromProject = $project->run(['show', 'dev', '--reveal']);
        $fromEnvironment = $project->run(['show', 'dev', '--reveal'], ['VAULT_DECRYPTION_KEY_DEV' => $key], cwd: $project->path());

        expect($fromProject->output)->toContain('s3cret-value')
            ->and($fromEnvironment->output)->toContain('s3cret-value')
            ->and($beside.'/ran')->not->toBeFile();
    } finally {
        array_map('unlink', glob($beside.'/{.env,config-vault,ran}', GLOB_BRACE) ?: []);
        rmdir($beside);
    }
});

it('ships no tests of its dependencies and declares what it enforces (phar)', function () {
    if (Runner::isNative(phar())) {
        $this->markTestSkipped('a native binary is not a PHAR file that Phar can open');
    }

    // Phar wants a .phar extension
    $copy = sys_get_temp_dir().'/config-vault-'.bin2hex(random_bytes(6)).'.phar';
    copy(phar(), $copy);
    $phar = new Phar($copy);
    $tests = [];

    foreach (new RecursiveIteratorIterator($phar) as $file) {
        if (preg_match('~/[Tt]ests/~', (string) $file) === 1) {
            $tests[] = (string) $file;
        }
    }

    $enforced = array_values(array_unique(array_map(
        static fn (array $r): string => 'ext-'.$r['condition'],
        array_filter(require 'phar://'.$copy.'/.box/.requirements.php', static fn (array $r): bool => $r['type'] === 'extension'),
    )));
    unset($phar);
    unlink($copy);
    $manifest = dirname(phar(), 2).'/composer.json';

    expect($tests)->toBe([])->and($enforced)->toContain('ext-dom', 'ext-sodium', 'ext-fileinfo');

    if (is_file($manifest)) {
        $declared = array_keys((array) (json_decode((string) file_get_contents($manifest), true)['require'] ?? []));
        expect(array_diff($enforced, $declared))->toBe([]);
    }
});

it('runs the prompt helper through the hidden argument (phar)', function () {
    $process = new Process([...Runner::command(phar()), '--config-vault-prompt-helper', 'plugin', dirname(__DIR__).'/Fixtures/age/exit-seven.sh', 'a'], null, ['VAULT_PROMPT_SOCKET' => false, 'VAULT_PROMPT_TOKEN' => false]);
    $process->run();

    expect($process->getExitCode())->toBe(7)->and($process->getOutput())->toBe("args:a\n");
})->skip(PHP_OS_FAMILY === 'Windows');

it('serves the editor over a real socket and saves changes (phar)', function () {
    editorScenario(phar());
});

it('reveals one secret with --reveal (phar)', function () {
    revealScenario(phar());
});

it('has a tui command that refuses to run without a terminal (phar)', function () {
    $result = (new CliProject(phar()))->run(['tui']);

    expect($result->exitCode)->toBe(1)->and($result->text())->toContain('The terminal UI needs an interactive terminal (TTY).');
});

it('opens the terminal editor, shows the seeded variables and quits (phar)', function (): void {
    if (($reason = Pty::unavailable()) !== null) {
        $this->markTestSkipped($reason);
    }

    tuiOpenScenario(phar());
});

it('reveals one secret in the terminal editor with --reveal (phar)', function (): void {
    if (($reason = Pty::unavailable()) !== null) {
        $this->markTestSkipped($reason);
    }

    tuiRevealScenario(phar());
});

it('contains the terminal editor and none of the dev fixtures (phar)', function (): void {
    if (Runner::isNative(phar())) {
        $this->markTestSkipped('a native binary is not a PHAR file that Phar can open');
    }

    $copy = sys_get_temp_dir().'/config-vault-'.bin2hex(random_bytes(6)).'.phar';
    copy(phar(), $copy);

    try {
        $files = [];

        foreach (new RecursiveIteratorIterator(new Phar($copy)) as $file) {
            $files[] = (string) $file;
        }

        $inApp = static fn (string $name): bool => array_filter($files, static fn (string $f): bool => str_ends_with($f, '/app/Tui/'.$name)) !== [];

        expect($inApp('TuiEditor.php'))->toBeTrue()
            ->and($inApp('PosixTty.php'))->toBeTrue()
            ->and($inApp('SecretReveal.php'))->toBeTrue()
            ->and(array_filter($files, static fn (string $f): bool => str_contains($f, '/tests/Tui/') || str_contains($f, '/Fixtures/pty/')))->toBe([]);
    } finally {
        unlink($copy);
    }
});

it('sets up and reports a YubiKey identity (phar)', function () {
    yubikeyScenario(phar());
});

it('asks the PIN of an age plugin in the browser (phar)', function () {
    require_once __DIR__.'/../Fixtures/age/Bech32.php'; // not autoloadable (directory case)
    $bech32 = 'Tests\\Fixtures\\Age\\Bech32';

    $project = seededProject(phar());
    $fixtures = dirname(__DIR__).'/Fixtures/age';
    $tools = $project->directory.'-tools';
    mkdir($tools, 0700, true);

    try {
        // an independent plugin behind a real `age`: the vault key is encrypted for a made up recipient of it
        file_put_contents($tools.'/age-plugin-test', "#!/bin/sh\nPLUGIN_MSG='Hello from the test plugin' exec ".escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($fixtures.'/age-plugin-test.php')." \"\$@\"\n");
        chmod($tools.'/age-plugin-test', 0755);

        $data = random_bytes(32);
        $key = trim($project->read('vault/dev.decrypt.key'));
        $age = new Process(['age', '-r', $bech32::encode('age1test', $data), '-o', $project->path('vault/dev.decrypt.key.age')], null, ['PATH' => $tools.':'.getenv('PATH')], $key."\n");
        $age->run();

        expect($age->getExitCode())->toBe(0, 'age -r failed: '.$age->getErrorOutput());

        unlink($project->path('vault/dev.decrypt.key'));
        mkdir($project->configHome.'/config-vault', 0700, true);
        file_put_contents($project->configHome.'/config-vault/identities.txt', strtoupper($bech32::encode('age-plugin-test-', $data))."\n");

        $editor = new EditorSession($project->path('vault'), phar(), '/', ['--reveal'], [
            'PATH' => $tools.':'.getenv('PATH'),
            'XDG_CONFIG_HOME' => $project->configHome,
            'VAULT_DECRYPTION_KEY_DEV' => false,
            'VAULT_DECRYPTION_KEY_COMMAND_DEV' => false,
        ]);
        $editor->login();
        $matrix = json_decode($editor->get('/api/matrix')['body'], true);
        $headers = ['Cookie' => $editor->cookie, 'X-Vault-Page' => $editor->pageKey, 'Content-Type' => 'application/json', 'X-Vault-CSRF' => $matrix['csrf'], 'X-Vault-Reveal' => $matrix['revealKey']];
        $post = static function (string $path, array $payload) use ($editor, $headers): array {
            $response = $editor->request('POST', $path, $headers, json_encode($payload));

            return [$response['status'], json_decode($response['body'], true)];
        };

        [$status, $started] = $post('/api/reveal', ['column' => 'dev', 'name' => 'SECRET']);

        expect($status)->toBe(202)->and($started['job'])->toBeString();

        $job = $started['job'];
        $poll = function (callable $until) use ($post, $job): array {
            $deadline = microtime(true) + 30;

            do {
                [, $state] = $post('/api/key/status', ['job' => $job]);
                usleep(50_000);
            } while ($state['state'] === 'running' && ! $until($state) && microtime(true) < $deadline);

            return $state;
        };

        $pin = $poll(static fn (array $s): bool => isset($s['prompt']));

        expect($pin['prompt'])->toMatchArray(['kind' => 'secret', 'source' => 'test', 'text' => 'Enter the test PIN'])
            ->and($pin['log'])->toBe(['age-plugin-test: Hello from the test plugin']);

        [$answered] = $post('/api/key/answer', ['job' => $job, 'prompt' => $pin['prompt']['id'], 'value' => '123456']);
        $final = $poll(static fn (array $s): bool => false);

        expect($answered)->toBe(204)->and($final['state'])->toBe('done')->and($final)->not->toHaveKey('error');

        [$status, $revealed] = $post('/api/reveal', ['column' => 'dev', 'name' => 'SECRET']);

        expect($status)->toBe(200)->and($revealed['value'])->toBe('s3cret-value')
            ->and($editor->transcript)->not->toMatch('/(?<![0-9A-Za-z])123456(?![0-9A-Za-z])/');

        $editor->post('/api/quit', $matrix['csrf'], []);
        $editor->process->wait();

        expect($editor->process->getExitCode())->toBe(0);
    } finally {
        array_map('unlink', glob($tools.'/*') ?: []);
        rmdir($tools);
    }
})->skip(fn (): bool => PHP_OS_FAMILY === 'Windows' || trim((string) shell_exec('command -v age 2>/dev/null')) === '', 'needs a POSIX shell and the age binary');
