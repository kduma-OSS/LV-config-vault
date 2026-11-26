<?php

declare(strict_types=1);

use Tests\CliProject;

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
