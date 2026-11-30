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

/** Fake `age` first on PATH: logs its calls, prints the key of the project; returns the PATH for the run. */
function envelopeProject(bool $identities = true): array
{
    $project = seededProject();
    $key = trim($project->read('vault/dev.decrypt.key'));
    unlink($project->path('vault/dev.decrypt.key'));
    $project->write('vault/dev.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    $bin = $project->directory.'-bin';
    mkdir($bin);
    file_put_contents($bin.'/secret', $key."\n");
    file_put_contents($bin.'/age', "#!/bin/sh\necho \"\$@\" >> {$bin}/calls\ncat {$bin}/secret\n");
    chmod($bin.'/age', 0755);

    if ($identities) {
        mkdir($project->configHome.'/config-vault', 0700, true);
        file_put_contents($project->configHome.'/config-vault/identities.txt', "AGE-SECRET-KEY-1TEST\n");
    }

    return [$project, ['PATH' => $bin.':'.getenv('PATH')], $bin];
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/config-vault-cli-*-bin') ?: [] as $bin) {
        array_map(unlink(...), glob($bin.'/*') ?: []);
        rmdir($bin);
    }
});

it('reads the private key through the age envelope and the identities of the user', function () {
    [$project, $env, $bin] = envelopeProject();

    $result = $project->run(['show', 'dev', '--reveal'], env: $env);

    expect($result->exitCode)->toBe(0)
        ->and($result->output)->toContain('s3cret-value')
        ->and($result->output)->toContain('Resolving the private key for dev')
        ->and(trim(file_get_contents($bin.'/calls')))->toBe('-d -i '.$project->configHome.'/config-vault/identities.txt '.$project->directory.'/vault/dev.decrypt.key.age');
});

it('does not call age when setting a value', function () {
    [$project, $env, $bin] = envelopeProject();

    expect($project->run(['set', 'dev', 'OTHER'], env: $env, input: "v\n")->exitCode)->toBe(0)
        ->and(is_file($bin.'/calls'))->toBeFalse();
});

it('points to yubikey setup when there is an envelope but no identities', function () {
    [$project, $env, $bin] = envelopeProject(identities: false);

    $result = $project->run(['show', 'dev', '--reveal'], env: $env);

    expect($result->exitCode)->not->toBe(0)
        ->and($result->output.$result->errorOutput)->toContain('yubikey setup')
        ->and(is_file($bin.'/calls'))->toBeFalse();
});
