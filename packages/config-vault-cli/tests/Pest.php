<?php

declare(strict_types=1);

use Tests\CliProject;
use Tests\EditorSession;

/** A temporary project directory (cwd of the CLI) with the CLI run against the sources. */
function project(): CliProject
{
    return new CliProject;
}

/** Seeds a project with the `dev` environment and two entries; returns it. */
function seededProject(?string $binary = null): CliProject
{
    $project = new CliProject($binary);

    expect($project->run(['keys', 'dev'])->exitCode)->toBe(0)
        ->and($project->run(['set', 'dev', 'FOO', 'bar', '--plain'])->exitCode)->toBe(0)
        ->and($project->run(['set', 'dev', 'SECRET'], input: "s3cret-value\n")->exitCode)->toBe(0);

    return $project;
}

/**
 * The shared end-to-end scenario: `edit` over a real socket against a seeded project.
 * Returns nothing; asserts with Pest expectations.
 */
function editorScenario(?string $binary): void
{
    $project = new CliProject($binary);
    $project->run(['keys', 'dev']);
    $project->run(['set', 'dev', 'EXISTING', 'old', '--plain']);
    $vault = $project->path('vault');
    $secret = 'e2e-secret-value-9f3a';

    $editor = new EditorSession($vault, $binary);
    $editor->login();

    // the token is one-time, the session is required, a foreign Host is refused
    expect($editor->request('GET', '/?token='.$editor->token)['status'])->toBe(403)
        ->and($editor->request('GET', '/api/matrix')['status'])->toBe(401)
        ->and($editor->request('GET', '/api/matrix', ['Host' => 'evil.example:'.$editor->port, 'Cookie' => $editor->cookie])['status'])->toBe(421);

    $matrix = $editor->get('/api/matrix');
    $data = json_decode($matrix['body'], true);

    expect($matrix['status'])->toBe(200)
        ->and($matrix['headers']['content-security-policy'])->toContain("default-src 'self'")
        ->and($data['csrf'])->toBeString();

    $csrf = $data['csrf'];
    $etags = [];

    foreach ($data['matrix']['columns'] as $column) {
        $etags[$column['file']] = $column['etag'];
    }

    expect($etags)->toHaveKey('dev.env');
    $changes = [
        ['op' => 'set', 'column' => 'dev', 'name' => 'PLAIN_ONE', 'value' => 'hello', 'mode' => 'literal'],
        ['op' => 'set', 'column' => 'dev', 'name' => 'SECRET_ONE', 'value' => $secret, 'mode' => 'secret'],
    ];

    expect($editor->post('/api/save', 'wrong', ['etags' => $etags, 'changes' => $changes])['status'])->toBe(403);

    $preview = $editor->post('/api/preview', $csrf, ['etags' => $etags, 'changes' => $changes]);
    expect($preview['status'])->toBe(200);

    $save = $editor->post('/api/save', $csrf, ['etags' => $etags, 'changes' => $changes]);
    expect($save['status'])->toBe(200)
        ->and(json_decode($save['body'], true)['saved'])->toBe(['dev.env']);

    $file = $project->read('vault/dev.env');
    expect($file)->toContain('PLAIN_ONE=hello')
        ->and($file)->toContain('SECRET_ONE=vault:')
        ->and($file)->not->toContain($secret)
        ->and($editor->transcript)->not->toContain($secret);

    expect($editor->post('/api/quit', $csrf, [])['status'])->toBe(200);

    $editor->process->wait();

    expect($editor->process->getExitCode())->toBe(0)
        ->and($editor->process->getOutput())->toContain('stopped (quit)')
        ->and($editor->process->getOutput())->not->toContain($secret);

    // what the editor wrote is what the other commands read
    expect($project->run(['show', 'dev', '--reveal'])->output)->toContain('PLAIN_ONE', $secret);
}
