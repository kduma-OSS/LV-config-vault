<?php

declare(strict_types=1);

it('serves the editor over a real socket and saves changes', function () {
    editorScenario(null);
});

it('reveals one secret with --reveal', function () {
    revealScenario(null);
});

it('refuses to start without a vault and validates its options', function () {
    $project = project();

    $none = $project->run(['edit']);
    $idle = $project->run(['edit', '--idle=0']);
    $port = $project->run(['edit', '--port=70000']);

    expect($none->exitCode)->not->toBe(0)
        ->and($none->text())->toContain('No vault in')
        ->and($idle->exitCode)->not->toBe(0)
        ->and($idle->text())->toContain('--idle')
        ->and($port->exitCode)->not->toBe(0)
        ->and($port->text())->toContain('--port');
});
