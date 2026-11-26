<?php

declare(strict_types=1);
use Tests\CliProject;

it('reads the private key from the .env of the project', function () {
    $project = seededProject();
    $key = trim($project->read('vault/dev.decrypt.key'));
    unlink($project->path('vault/dev.decrypt.key'));

    expect($project->run(['show', 'dev', '--reveal'])->exitCode)->not->toBe(0);

    $project->write('.env', "VAULT_DECRYPTION_KEY_DEV={$key}\n");

    $result = $project->run(['show', 'dev', '--reveal']);

    expect($result->exitCode)->toBe(0)->and($result->output)->toContain('s3cret-value');
});

it('reads the .env next to the --vault-dir vault, not the one in the working directory', function () {
    $project = new CliProject;
    $option = '--vault-dir=app/vault';
    $project->run(['keys', 'dev', $option]);
    $project->run(['set', 'dev', 'SECRET', $option], input: "v1\n");
    $key = trim($project->read('app/vault/dev.decrypt.key'));
    unlink($project->path('app/vault/dev.decrypt.key'));

    $project->write('.env', "VAULT_DECRYPTION_KEY_DEV={$key}\n");
    expect($project->run(['show', 'dev', '--reveal', $option])->exitCode)->not->toBe(0);

    $project->write('app/.env', "VAULT_DECRYPTION_KEY_DEV={$key}\n");
    expect($project->run(['show', 'dev', '--reveal', $option])->output)->toContain('v1');
});

it('lets a real environment variable win over the .env', function () {
    $project = seededProject();
    $project->write('.env', "APP_ENV=nonexistent\n");

    $fromEnvFile = $project->run(['check', '--decrypt']);
    $fromRealEnv = $project->run(['check', '--decrypt'], env: ['APP_ENV' => 'dev']);

    expect($fromEnvFile->exitCode)->not->toBe(0)
        ->and($fromRealEnv->exitCode)->toBe(0)
        ->and($fromRealEnv->output)->toContain('Decrypted 2 entries of "dev"');
});

it('reads VAULT_VARIANT from the .env', function () {
    $project = seededProject();
    $project->run(['set', 'dev', 'FOO', 'variant', '--plain', '--variant=server1']);
    $project->write('.env', "APP_ENV=dev\nVAULT_VARIANT=server1\n");

    $result = $project->run(['check', '--decrypt']);

    expect($result->exitCode)->toBe(0)
        ->and($project->run(['check', '--decrypt'], env: ['VAULT_VARIANT' => 'missing'])->exitCode)->not->toBe(0);
});

it('reports a malformed .env without a stack trace', function () {
    $project = seededProject();
    $project->write('.env', "BROKEN=\"unterminated\n");

    $result = $project->run(['show', 'dev']);

    expect($result->exitCode)->not->toBe(0)
        ->and($result->text())->not->toContain('Stack trace')
        ->and($result->text())->not->toContain('#0');
});

it('works without any .env', function () {
    expect(seededProject()->run(['show', 'dev'])->exitCode)->toBe(0);
});

it('does not write anything next to the application', function () {
    $before = glob(dirname(__DIR__, 2).'/{storage,bootstrap/cache}/*', GLOB_BRACE) ?: [];

    seededProject()->run(['export', 'dev']);

    expect(glob(dirname(__DIR__, 2).'/{storage,bootstrap/cache}/*', GLOB_BRACE) ?: [])->toBe($before);
});
