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

it('treats the parent of a symlinked vault directory as the project (.env, public/)', function () {
    $project = project();
    mkdir($project->path('shared/vaults/p3'), 0700, true);
    mkdir($project->path('proj/public'), 0700, true);
    symlink('../shared/vaults/p3', $project->path('proj/vault'));
    $cwd = $project->path('proj');

    expect($project->run(['keys', 'dev'], cwd: $cwd)->exitCode)->toBe(0);
    $project->run(['set', 'dev', 'SECRET', 'v1', '--plain'], cwd: $cwd);
    $project->run(['set', 'dev', 'TOKEN'], input: "v2\n", cwd: $cwd);

    $key = trim($project->read('proj/vault/dev.decrypt.key'));
    unlink($project->path('proj/vault/dev.decrypt.key'));
    expect($project->run(['show', 'dev', '--reveal'], cwd: $cwd)->exitCode)->not->toBe(0);

    $project->write('proj/.env', "VAULT_DECRYPTION_KEY_DEV={$key}\n");
    $shown = $project->run(['show', 'dev', '--reveal'], cwd: $cwd);
    expect($shown->exitCode)->toBe(0, $shown->text())->and($shown->output)->toContain('v2');

    $export = $project->run(['export', 'dev', '--output=public/x'], cwd: $cwd);
    expect($export->exitCode)->not->toBe(0)->and($export->text())->toContain('Refusing')
        ->and($project->path('proj/public/x'))->not->toBeFile();
});
