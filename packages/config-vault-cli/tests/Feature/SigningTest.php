<?php

declare(strict_types=1);
use KDuma\ConfigVault\Signing\SigningKey;

it('keys, sign, verify and tamper with the real entry script', function () {
    signingScenario();
});

it('prints nothing but the public key on stdout, and the problem on stderr', function () {
    $project = project();
    $result = $project->run(['keys', 'signing.key', '--public']);

    expect($result->exitCode)->toBe(1)
        ->and($result->output)->toBe('')
        ->and($result->errorOutput)->toContain('there is no signing key');
});

it('signs with the key of VAULT_SIGNING_KEY_COMMAND and never prints the seed', function () {
    $project = seededProject();
    $seed = SigningKey::generate()->seed();

    $result = $project->run(['sign', 'dev'], ['VAULT_SIGNING_KEY_COMMAND' => 'echo '.$seed]);

    expect($result->exitCode)->toBe(0)->and($result->text())->toContain('Signed dev as')
        ->and($result->text())->not->toContain($seed);

    $failing = $project->run(['sign', 'dev', '--force'], ['VAULT_SIGNING_KEY_COMMAND' => 'echo "touch it" >&2; exit 3']);
    expect($failing->exitCode)->not->toBe(0)->and($failing->output)->not->toContain($seed)->and($failing->text())->toContain('VAULT_SIGNING_KEY_COMMAND')->toContain('exit code 3');
});

it('refuses --show and --rotate for the signing key', function () {
    $project = project();

    expect($project->run(['keys', 'signing.key', '--show'])->exitCode)->toBe(1)
        ->and($project->run(['keys', 'signing.key', '--rotate'])->exitCode)->toBe(1)
        ->and(is_file($project->path('vault/signing.key')))->toBeFalse();
});
