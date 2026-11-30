<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Tests\Runner;

/** The same behaviour from the sources and, when CONFIG_VAULT_PHAR is set, from the PHAR. */
dataset('binaries', function () {
    yield 'sources' => [null];

    $phar = (string) getenv('CONFIG_VAULT_PHAR');

    if ($phar !== '' && is_file($phar)) {
        yield 'phar' => [$phar];
    }
});

/** A project whose key lives only in $file (not in the vault directory). Returns [project, key]. */
function projectWithKeyIn(string $file, ?string $binary, string $extra = ''): array
{
    $project = seededProject($binary);
    $key = trim($project->read('vault/dev.decrypt.key'));
    unlink($project->path('vault/dev.decrypt.key'));
    $project->write($file, "VAULT_DECRYPTION_KEY_DEV={$key}\n{$extra}");

    return [$project, $key];
}

it('loads .env.{APP_ENV} even without a plain .env', function (?string $binary) {
    [$project] = projectWithKeyIn('.env.staging', $binary);

    expect($project->run(['export', 'dev', '--format=json'], ['APP_ENV' => 'staging'])->output)->toContain('s3cret-value');
})->with('binaries');

it('loads .env.{name} for --env=name even without a plain .env', function (?string $binary) {
    [$project] = projectWithKeyIn('.env.staging', $binary);

    expect($project->run(['export', 'dev', '--format=json', '--env=staging'])->output)->toContain('s3cret-value');
})->with('binaries');

it('never reads the config or services cache of a Laravel application', function (?string $binary) {
    $project = seededProject($binary);
    $project->write('cache/config.php', "<?php throw new RuntimeException('Loaded the project config cache');\n");
    $project->write('cache/services.php', "<?php throw new RuntimeException('Loaded the project services cache');\n");
    $env = [
        'APP_CONFIG_CACHE' => $project->path('cache/config.php'),
        'APP_SERVICES_CACHE' => $project->path('cache/services.php'),
        'APP_PACKAGES_CACHE' => $project->path('cache/packages.php'),
        'APP_EVENTS_CACHE' => $project->path('cache/events.php'),
        'APP_ROUTES_CACHE' => $project->path('cache/routes.php'),
    ];

    $fromEnvironment = $project->run(['show', 'dev'], $env);
    $project->write('.env', 'APP_CONFIG_CACHE='.$project->path('cache/config.php')."\n"
        .'APP_SERVICES_CACHE='.$project->path('cache/services.php')."\n");
    $fromDotenv = $project->run(['show', 'dev']);

    expect($fromEnvironment->exitCode)->toBe(0, $fromEnvironment->text())->and($fromEnvironment->output)->toContain('FOO')
        ->and($fromDotenv->exitCode)->toBe(0, $fromDotenv->text())->and($fromDotenv->output)->toContain('FOO');
})->with('binaries');

it('stops with a readable error when the working directory is gone', function (?string $binary) {
    $binary ??= dirname(__DIR__, 2).'/config-vault';
    $project = project();
    $process = new Process(
        ['sh', '-c', 'mkdir gone && cd gone && rmdir ../gone && exec "$@"', 'sh', ...Runner::command($binary), '--no-ansi', 'list'],
        $project->path(),
        ['APP_ENV' => false],
        null,
        60,
    );
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput().$process->getOutput())->toContain('cannot determine the working directory');
})->with('binaries');
