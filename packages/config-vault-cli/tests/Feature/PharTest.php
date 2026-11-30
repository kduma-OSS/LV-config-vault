<?php

declare(strict_types=1);

use Tests\CliProject;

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

it('lists exactly the vault commands (phar)', function () {
    $result = (new CliProject(phar()))->run(['list', '--raw']);

    $names = array_map(
        static fn (string $line): string => explode(' ', $line, 2)[0],
        array_filter(explode("\n", $result->output), static fn (string $line): bool => $line !== ''),
    );

    expect($result->exitCode)->toBe(0)
        ->and($names)->toBe(['access', 'check', 'comment', 'completion', 'edit', 'export', 'help', 'keys', 'list', 'remove', 'set', 'show', 'tui', 'yubikey']);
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

it('sets up and reports a YubiKey identity (phar)', function () {
    yubikeyScenario(phar());
});
