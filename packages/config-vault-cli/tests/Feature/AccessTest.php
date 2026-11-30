<?php

declare(strict_types=1);

use Tests\CliProject;

/**
 * A project with a key pair and a fake "age" that leaves the recipients it was called with in the envelope.
 *
 * @return array{0: CliProject, 1: array<string, string>}
 */
function accessProject(): array
{
    $project = new CliProject;
    $bin = $project->path('bin');
    mkdir($bin);
    file_put_contents($bin.'/age', "#!/bin/sh\ncat >/dev/null\necho '-----BEGIN AGE ENCRYPTED FILE-----'\necho \"\$@\"\n");
    chmod($bin.'/age', 0755);

    expect($project->run(['keys', 'test'])->exitCode)->toBe(0);

    return [$project, ['PATH' => $bin.':'.getenv('PATH')]];
}

it('manages named recipients: init, add, list, remove', function () {
    [$project, $env] = accessProject();
    $publicBefore = $project->read('vault/test.public.key');

    $refused = $project->run(['access', 'init', 'test', 'alice=age1aaa'], $env);
    expect($refused->exitCode)->not->toBe(0)
        ->and($refused->text())->toContain('alice  age1aaa')->toContain('pass --force')
        ->and($project->path('vault/test.recipients.json'))->not->toBeFile();

    $init = $project->run(['access', 'init', 'test', 'alice=age1aaa', '--force'], $env);
    expect($init->exitCode)->toBe(0)->and($init->text())->toContain('"test" is now managed');

    $add = $project->run(['access', 'add', 'test', 'bob', 'age1bbb', '--force'], $env);
    expect($add->exitCode)->toBe(0)
        ->and($add->text())->toContain('alice  age1aaa')->toContain('bob    age1bbb')
        ->and($project->read('vault/test.decrypt.key.age'))->toContain('-r age1aaa -r age1bbb');

    $list = $project->run(['access', 'list', 'test'], $env);
    expect($list->exitCode)->toBe(0)->and($list->text())->toContain('bob    age1bbb')
        ->and($list->text())->not->toContain('hash mismatch');

    $remove = $project->run(['access', 'remove', 'test', 'bob', '--force'], $env);
    expect($remove->exitCode)->toBe(0)
        ->and($remove->text())->toContain('does not revoke')
        ->and($project->read('vault/test.decrypt.key.age'))->not->toContain('age1bbb')
        ->and($project->read('vault/test.public.key'))->toBe($publicBefore)
        ->and($project->run(['check'], $env)->exitCode)->toBe(0);
});

it('reports a hash mismatch in list and check, and refuses to sync it with --force or --no-interaction', function () {
    [$project, $env] = accessProject();
    $project->run(['access', 'init', 'test', 'alice=age1aaa', '--force'], $env);
    $project->write('vault/test.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\nhand edited\n");

    expect($project->run(['access', 'list', 'test'], $env)->text())->toContain('hash mismatch');

    $check = $project->run(['check'], $env);
    expect($check->exitCode)->not->toBe(0)->and($check->text())->toContain('hash mismatch');

    // repairing needs an interactive, explicit confirmation naming the problem: neither --force nor --no-interaction applies
    $before = $project->read('vault/test.decrypt.key.age');
    $sync = $project->run(['access', 'sync', 'test', '--force'], $env);

    expect($sync->exitCode)->not->toBe(0)->and($sync->text())->toContain('do not apply')
        ->and($project->run(['access', 'sync', 'test'], $env)->exitCode)->not->toBe(0)
        ->and($project->read('vault/test.decrypt.key.age'))->toBe($before)
        ->and($project->run(['check'], $env)->exitCode)->not->toBe(0);
});
