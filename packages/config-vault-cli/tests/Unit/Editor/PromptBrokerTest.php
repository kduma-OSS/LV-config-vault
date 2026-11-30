<?php

declare(strict_types=1);

use App\Editor\PromptBroker;

/** @return resource */
function brokerClient(PromptBroker $broker, ?string $token = null)
{
    $env = $broker->environment();
    $client = stream_socket_client('unix://'.$env['VAULT_PROMPT_SOCKET'], $errno, $error, 2);
    fwrite($client, json_encode(['type' => 'hello', 'token' => $token ?? $env['VAULT_PROMPT_TOKEN'], 'plugin' => 'fake'])."\n");

    return $client;
}

function brokerPump(PromptBroker $broker, callable $until): void
{
    $deadline = microtime(true) + 3;

    do {
        $broker->pump();
        usleep(10_000);
    } while (! $until() && microtime(true) < $deadline);
}

it('creates a private directory and socket', function (): void {
    $broker = PromptBroker::create();
    $dir = $broker->directory();
    $env = $broker->environment(['PATH' => '/usr/bin']);

    expect(decoct(fileperms($dir) & 0777))->toBe('700')
        ->and(decoct(fileperms($dir.'/s') & 0777))->toBe('600')
        ->and(filetype($dir.'/s'))->toBe('socket')
        ->and($env['PATH'])->toStartWith($dir.'/bin:')->toEndWith(':/usr/bin')
        ->and($env['VAULT_PROMPT_SOCKET'])->toBe($dir.'/s')
        ->and($env['VAULT_PROMPT_SHIMS'])->toBe($dir.'/bin')
        ->and($env['VAULT_PROMPT_TOKEN'])->toMatch('/\A[0-9a-f]{32}\z/')
        ->and(strlen($env['VAULT_PROMPT_SOCKET']))->toBeLessThan(100)
        ->and(file_get_contents($dir.'/prompt-helper.php'))->toBe(file_get_contents(dirname(__DIR__, 3).'/resources/helper/prompt-helper.php'));

    $broker->close();

    expect(is_dir($dir))->toBeFalse();
});

it('writes a shim for every executable age plugin on the PATH', function (): void {
    $tools = sys_get_temp_dir().'/cv-tools-'.bin2hex(random_bytes(4));
    mkdir($tools);
    file_put_contents($tools.'/age-plugin-one', "#!/bin/sh\n");
    chmod($tools.'/age-plugin-one', 0755);
    file_put_contents($tools.'/age-plugin-plain', "#!/bin/sh\n"); // not executable
    file_put_contents($tools.'/other', "#!/bin/sh\n");
    chmod($tools.'/other', 0755);

    $broker = PromptBroker::create();
    $broker->environment(['PATH' => $tools]);
    $shim = $broker->directory().'/bin/age-plugin-one';

    expect(file_exists($shim))->toBeTrue()
        ->and(is_executable($shim))->toBeTrue()
        ->and(file_exists($broker->directory().'/bin/age-plugin-plain'))->toBeFalse()
        ->and(file_exists($broker->directory().'/bin/other'))->toBeFalse()
        ->and(file_get_contents($shim))->toBe("#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($broker->directory().'/prompt-helper.php').' plugin '.escapeshellarg(realpath($tools.'/age-plugin-one'))." \"\$@\"\n");

    $broker->close();
    unlink($tools.'/age-plugin-one');
    unlink($tools.'/age-plugin-plain');
    unlink($tools.'/other');
    rmdir($tools);
});

it('runs the binary itself in the shims when standalone, without a copy of the helper', function (): void {
    $tools = sys_get_temp_dir().'/cv-tools-'.bin2hex(random_bytes(4));
    mkdir($tools);
    file_put_contents($tools.'/age-plugin-one', "#!/bin/sh\n");
    chmod($tools.'/age-plugin-one', 0755);
    $binary = PHP_BINARY; // any executable file stands in for the native binary

    $broker = PromptBroker::create(standalone: $binary);
    $env = $broker->environment(['PATH' => $tools]);
    $directory = $broker->directory();

    expect(file_get_contents($directory.'/bin/age-plugin-one'))->toBe("#!/bin/sh\nexec ".escapeshellarg($binary).' --config-vault-prompt-helper plugin '.escapeshellarg(realpath($tools.'/age-plugin-one'))." \"\$@\"\n")
        ->and(file_exists($directory.'/prompt-helper.php'))->toBeFalse()
        ->and($env['VAULT_PROMPT_SHIMS'])->toBe($directory.'/bin');

    $broker->close();
    unlink($tools.'/age-plugin-one');
    rmdir($tools);

    expect(PromptBroker::create(standalone: '/nonexistent/binary'))->toBeNull();
});

it('queues an authenticated prompt and delivers the answer', function (): void {
    $broker = PromptBroker::create();
    $client = brokerClient($broker);
    fwrite($client, json_encode(['type' => 'message', 'text' => 'hi'])."\n");
    fwrite($client, json_encode(['type' => 'prompt', 'kind' => 'secret', 'text' => 'Enter PIN'])."\n");
    brokerPump($broker, fn () => $broker->prompt() !== null);

    $prompt = $broker->prompt();

    expect($prompt)->toBe(['id' => $prompt['id'], 'kind' => 'secret', 'source' => 'fake', 'text' => 'Enter PIN'])
        ->and($broker->events())->toBe([['type' => 'message', 'text' => 'hi', 'source' => 'fake']])
        ->and($broker->answer($prompt['id'] + 1, ['value' => 'x']))->toBeFalse()
        ->and($broker->prompt())->not->toBeNull()
        ->and($broker->answer($prompt['id'], ['value' => 'secret pin']))->toBeTrue()
        ->and($broker->prompt())->toBeNull()
        ->and(fgets($client))->toBe('{"value":"secret pin"}'."\n")
        ->and($broker->answer($prompt['id'], ['fail' => true]))->toBeFalse(); // already answered

    $broker->close();
});

it('rejects a wrong token and anything before the hello', function (): void {
    $broker = PromptBroker::create();
    $wrong = brokerClient($broker, 'nope');
    fwrite($wrong, json_encode(['type' => 'prompt', 'kind' => 'secret', 'text' => 'x'])."\n");
    $early = stream_socket_client('unix://'.$broker->directory().'/s');
    fwrite($early, json_encode(['type' => 'prompt', 'kind' => 'secret', 'text' => 'x'])."\n");
    brokerPump($broker, fn () => true);
    brokerPump($broker, fn () => true);

    expect($broker->prompt())->toBeNull();

    stream_set_blocking($wrong, true);
    stream_set_timeout($wrong, 1);

    expect(fgets($wrong))->toBeFalse()->and(feof($wrong))->toBeTrue();

    $broker->close();
});

it('tracks the waiting state and forgets a prompt whose helper went away', function (): void {
    $broker = PromptBroker::create();
    $client = brokerClient($broker);
    fwrite($client, json_encode(['type' => 'waiting'])."\n");
    brokerPump($broker, fn () => $broker->waiting());

    expect($broker->waiting())->toBeTrue();

    fwrite($client, json_encode(['type' => 'active'])."\n");
    brokerPump($broker, fn () => ! $broker->waiting());

    expect($broker->waiting())->toBeFalse();

    fwrite($client, json_encode(['type' => 'prompt', 'kind' => 'confirm', 'text' => 'Insert', 'yes' => 'Ready', 'no' => 'Skip'])."\n");
    brokerPump($broker, fn () => $broker->prompt() !== null);

    expect($broker->prompt())->toMatchArray(['kind' => 'confirm', 'yes' => 'Ready', 'no' => 'Skip']);

    fclose($client);
    brokerPump($broker, fn () => $broker->prompt() === null);

    expect($broker->prompt())->toBeNull();
    $broker->close();
});

it('is disabled where it cannot work', function (): void {
    expect(PromptBroker::create('Windows'))->toBeNull()
        ->and(PromptBroker::create('Linux', ''))->toBeNull()
        ->and(PromptBroker::create('Linux', '/nonexistent/php'))->toBeNull()
        ->and(PromptBroker::supported('Linux'))->toBeTrue();
});

it('falls back to /tmp when the temporary directory is too long', function (): void {
    $long = sys_get_temp_dir().'/'.str_repeat('a', 70);
    mkdir($long);
    $broker = PromptBroker::create(temp: $long);

    expect($broker->directory())->toStartWith('/tmp/cv-');

    $broker->close();
    rmdir($long);
});

it('removes its directory when closed twice or destroyed', function (): void {
    $broker = PromptBroker::create();
    $dir = $broker->directory();
    $broker->environment();
    $broker->close();
    $broker->close();

    expect(is_dir($dir))->toBeFalse();

    $other = PromptBroker::create();
    $dir = $other->directory();
    unset($other);

    expect(is_dir($dir))->toBeFalse();
});

it('keeps the name of a symlinked plugin: only its directory is resolved', function (): void {
    $root = sys_get_temp_dir().'/cv-multi-'.bin2hex(random_bytes(4));
    mkdir($root.'/real', 0777, true);
    mkdir($root.'/bin');
    file_put_contents($root.'/real/multicall', "#!/bin/sh\necho \"invoked as \$(basename \"\$0\")\"\n");
    chmod($root.'/real/multicall', 0755);
    symlink($root.'/real/multicall', $root.'/bin/age-plugin-multi');
    symlink($root.'/real', $root.'/linked'); // a symlinked directory is resolved

    $broker = PromptBroker::create();
    $broker->environment(['PATH' => $root.'/bin:'.$root.'/linked']);
    $shim = $broker->directory().'/bin/age-plugin-multi';

    expect(file_get_contents($shim))->toContain(escapeshellarg(realpath($root.'/bin').'/age-plugin-multi'))->not->toContain('multicall');

    $process = proc_open([$shim], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => '/usr/bin:/bin']);
    $output = stream_get_contents($pipes[1]);
    proc_close($process);

    expect(trim($output))->toBe('invoked as age-plugin-multi');

    $broker->close();
    unlink($root.'/linked');
    unlink($root.'/bin/age-plugin-multi');
    unlink($root.'/real/multicall');
    rmdir($root.'/real');
    rmdir($root.'/bin');
    rmdir($root);
});
