<?php

declare(strict_types=1);
use Tests\CliProject;

it('lists exactly the vault commands', function () {
    $result = project()->run(['list', '--raw']);

    $names = array_map(
        static fn (string $line): string => explode(' ', $line, 2)[0],
        array_filter(explode("\n", $result->output), static fn (string $line): bool => $line !== ''),
    );

    expect($result->exitCode)->toBe(0)
        ->and($names)->toBe(['access', 'check', 'comment', 'completion', 'disable', 'edit', 'enable', 'export', 'help', 'keys', 'list', 'remove', 'set', 'show', 'sign', 'tui', 'verify', 'yubikey']);
});

it('has no vault: commands', function () {
    $result = project()->run(['vault:keys', 'dev']);

    expect($result->exitCode)->not->toBe(0)
        ->and($result->text())->toContain('no commands defined in the "vault" namespace')
        ->and($result->text())->not->toContain('Generated key pair');
});

it('rejects an unknown command with a suggestion', function () {
    $result = project()->run(['sett', 'dev', 'X']);

    expect($result->exitCode)->not->toBe(0)
        ->and($result->text())->toContain('Command "sett" is not defined')
        ->and($result->text())->toContain('set')
        ->and($result->text())->not->toContain('Too many arguments');
});

it('shows the command list without arguments', function () {
    $result = project()->run([]);

    expect($result->exitCode)->toBe(0)->and($result->output)->toContain('Available commands')->toContain('keys');
});

it('generates keys and the vault gitignore', function () {
    $project = new CliProject;

    $result = $project->run(['keys', 'dev']);

    expect($result->exitCode)->toBe(0)
        ->and($result->output)->toContain('Generated key pair for "dev"')
        ->and($project->path('vault/dev.public.key'))->toBeFile()
        ->and($project->path('vault/dev.decrypt.key'))->toBeFile()
        ->and($project->read('vault/.gitignore'))->toContain('decrypt.key');
});

it('sets plain and encrypted values (value from stdin) and shows them masked', function () {
    $project = seededProject();

    expect($project->read('vault/dev.env'))->toContain('FOO=bar');
    expect($project->read('vault/dev.env'))->not->toContain('s3cret-value');

    $result = $project->run(['show', 'dev']);

    expect($result->exitCode)->toBe(0)
        ->and($result->output)->toContain('FOO', 'bar', 'SECRET', '******')
        ->and($result->output)->not->toContain('s3cret-value');
});

it('sets a comment with set --comment, changes it with comment, and show lists it', function () {
    $project = seededProject();

    expect($project->run(['set', 'dev', 'FOO', 'baz', '--plain', '--comment=The foo'])->exitCode)->toBe(0);
    expect($project->read('vault/dev.env'))->toContain('FOO=baz # The foo');

    $shown = $project->run(['show', 'dev']);
    expect($shown->exitCode)->toBe(0)->and($shown->output)->toContain('Comment', 'The foo');

    expect($project->run(['comment', 'dev', 'SECRET', 'API token'])->exitCode)->toBe(0);
    expect($project->read('vault/dev.env'))->toContain('# API token');

    expect($project->run(['comment', 'dev', 'FOO', '--layer=dev'])->exitCode)->toBe(0);
    expect($project->read('vault/dev.env'))->not->toContain('The foo');
    expect($project->run(['comment', 'dev', 'MISSING', 'x'])->exitCode)->not->toBe(0);
});

it('reveals encrypted values with the key from vault/{env}.decrypt.key', function () {
    $result = seededProject()->run(['show', 'dev', '--reveal']);

    expect($result->exitCode)->toBe(0)->and($result->output)->toContain('s3cret-value');
});

it('exports json and dotenv to stdout', function () {
    $project = seededProject();

    $json = $project->run(['export', 'dev', '--format=json']);
    $dotenv = $project->run(['export', 'dev']);

    expect($json->exitCode)->toBe(0)
        ->and(json_decode($json->output, true))->toBe(['FOO' => 'bar', 'SECRET' => 's3cret-value'])
        ->and($dotenv->output)->toContain('FOO=', 'SECRET=');
});

it('exports to a file outside the web root', function () {
    $project = seededProject();

    mkdir($project->path('out'));
    $result = $project->run(['export', 'dev', '--output=out/dev.env']);

    expect($result->exitCode)->toBe(0)->and($project->read('out/dev.env'))->toContain('s3cret-value');
});

it('refuses to export into the public directory of the project', function () {
    $project = seededProject();
    mkdir($project->path('public'));

    $result = $project->run(['export', 'dev', '--output=public/x']);

    expect($result->exitCode)->not->toBe(0)
        ->and($result->text())->toContain('Refusing to write decrypted secrets')
        ->and($project->path('public/x'))->not->toBeFile();
});

it('refuses to export into storage/app/public of the project', function () {
    $project = seededProject();
    mkdir($project->path('storage/app/public'), 0700, true);

    $result = $project->run(['export', 'dev', '--output=storage/app/public/x']);

    expect($result->exitCode)->not->toBe(0)->and($project->path('storage/app/public/x'))->not->toBeFile();
});

it('removes a value', function () {
    $project = seededProject();

    $result = $project->run(['remove', 'dev', 'FOO']);

    expect($result->exitCode)->toBe(0)
        ->and($project->read('vault/dev.env'))->not->toContain('FOO=');
});

it('checks the vault, with and without decrypting', function () {
    $project = seededProject();

    expect($project->run(['check'])->output)->toContain('The vault is consistent')
        ->and($project->run(['check', 'dev', '--decrypt'])->output)->toContain('Decrypted 2 entries of "dev"');
});

it('reports a broken vault with a failing exit code', function () {
    $project = seededProject();
    $project->write('vault/dev.env', "not a valid line\n");

    expect($project->run(['check'])->exitCode)->not->toBe(0);
});

it('fails readably on an unknown environment', function () {
    $project = seededProject();

    $result = $project->run(['show', 'nope']);

    expect($result->exitCode)->not->toBe(0)->and($result->text())->not->toContain('Stack trace');
});

it('prints the version', function () {
    $result = project()->run(['--version']);

    expect($result->exitCode)->toBe(0)->and($result->output)->toContain('config-vault');
});

it('fails on an empty --wrap-age and writes no key files', function () {
    $project = new CliProject;

    $result = $project->run(['keys', 'dev', '--wrap-age=']);

    expect($result->exitCode)->not->toBe(0)
        ->and($result->output)->toContain('--wrap-age needs an age recipient')
        ->and($project->path('vault/dev.public.key'))->not->toBeFile()
        ->and($project->path('vault/dev.decrypt.key'))->not->toBeFile();
});

it('re-wraps the private key from source and refuses without recipients', function () {
    $project = new CliProject;
    $bin = $project->path('bin');
    mkdir($bin);
    file_put_contents($bin.'/age', "#!/bin/sh\ncat >/dev/null\necho '-----BEGIN AGE ENCRYPTED FILE-----'\n");
    chmod($bin.'/age', 0755);
    $path = $bin.':'.getenv('PATH');

    expect($project->run(['keys', 'test'])->exitCode)->toBe(0);

    $refused = $project->run(['keys', 'test', '--rewrap'], ['PATH' => $path]);
    expect($refused->exitCode)->not->toBe(0)->and($refused->text())->toContain('--rewrap needs at least one');

    $result = $project->run(['keys', 'test', '--rewrap', '--wrap-age=age1abc'], ['PATH' => $path]);

    expect($result->exitCode)->toBe(0)
        ->and($result->output)->toContain('Re-wrapped the private key of "test" for 1 recipient(s)')
        ->and($result->output)->not->toContain(trim($project->read('vault/test.decrypt.key')))
        ->and($project->read('vault/test.decrypt.key.age'))->toContain('BEGIN AGE ENCRYPTED FILE')
        ->and($result->output)->toContain('still exists in plain text');
});
