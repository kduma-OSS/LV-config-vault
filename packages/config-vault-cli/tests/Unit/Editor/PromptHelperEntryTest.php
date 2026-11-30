<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('runs the prompt helper through the entry script (no php -n helper.php in a native binary)', function (): void {
    $fixture = dirname(__DIR__, 2).'/Fixtures/age/exit-seven.sh';
    $env = ['VAULT_PROMPT_SOCKET' => false, 'VAULT_PROMPT_TOKEN' => false, 'VAULT_PROMPT_SHIMS' => false];
    $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/config-vault', '--config-vault-prompt-helper', 'plugin', $fixture, 'a', 'b'], null, $env);
    $process->run();

    expect($process->getExitCode())->toBe(7)
        ->and($process->getOutput())->toBe("args:a b\n")
        ->and($process->getErrorOutput())->toBe('');
})->skip(PHP_OS_FAMILY === 'Windows');
