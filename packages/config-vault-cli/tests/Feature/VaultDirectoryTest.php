<?php

declare(strict_types=1);

it('uses --vault-dir=path (relative to the working directory)', function (string $style) {
    $project = project();
    $dir = 'elsewhere/vault';
    $option = $style === 'equals' ? ['--vault-dir='.$dir] : ['--vault-dir', $dir];

    expect($project->run(['keys', 'dev', ...$option])->exitCode)->toBe(0)
        ->and($project->path('elsewhere/vault/dev.public.key'))->toBeFile()
        ->and($project->path('vault'))->not->toBeDirectory();

    expect($project->run(['set', 'dev', 'FOO', 'bar', '--plain', ...$option])->exitCode)->toBe(0)
        ->and($project->run(['show', 'dev', ...$option])->output)->toContain('FOO');
})->with(['equals', 'separate']);

it('accepts --vault-dir before the command and an absolute path', function () {
    $project = project();

    $result = $project->run(['--vault-dir', $project->path('abs/vault'), 'keys', 'dev'], cwd: sys_get_temp_dir());

    expect($result->exitCode)->toBe(0)->and($project->path('abs/vault/dev.public.key'))->toBeFile();
});

it('takes the project (.env, public/) from the parent of --vault-dir, not from the working directory', function () {
    $project = project();
    $project->write('other/.env', "VAULT_DECRYPTION_KEY_DEV=placeholder\n");
    mkdir($project->path('other/public'));
    $option = '--vault-dir=other/vault';

    $project->run(['keys', 'dev', $option]);
    $project->run(['set', 'dev', 'SECRET', $option], input: "v\n");
    $result = $project->run(['export', 'dev', $option, '--output=other/public/x']);

    expect($result->exitCode)->not->toBe(0)->and($result->text())->toContain('Refusing');
});
