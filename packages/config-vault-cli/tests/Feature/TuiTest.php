<?php

declare(strict_types=1);

it('has a tui command that refuses to run without a terminal', function () {
    $project = seededProject();

    $result = $project->run(['tui']);

    expect($result->exitCode)->toBe(1)
        ->and($result->text())->toContain('The terminal UI needs an interactive terminal (TTY).')
        ->and($result->text())->not->toContain('s3cret-value');
});
