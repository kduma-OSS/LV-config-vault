<?php

declare(strict_types=1);

use Tests\Tui\Pty;

/*
 * PosixTty in a real pseudo-terminal (tests/Tui/Pty.php). tests/Fixtures/pty/around.sh measures `stty -g` from outside PHP, before
 * and after the fixture tests/Fixtures/pty/tty.php runs a scenario; the fixture reports what it saw as JSON lines.
 */

/**
 * @param  array<string, string>  $env
 * @return array{pty: Pty, out: string}
 */
function ttyScenario(string $scenario, array $env = [], int $columns = 80, int $rows = 24): array
{
    $out = tempnam(sys_get_temp_dir(), 'pty-');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/pty';
    $pty = Pty::start(['sh', $fixtures.'/around.sh', $out, PHP_BINARY, $fixtures.'/tty.php', $scenario], $columns, $rows, $env + ['PTY_REPORT' => $out.'.report']);

    return ['pty' => $pty, 'out' => $out];
}

/** @return array<string, mixed> the fixture's report, the exit code and the stty strings around it */
function ttyResult(Pty $pty, string $out): array
{
    expect($pty->wait(30))->toBe(0);

    $result = [];

    foreach (is_file($out.'.report') ? file($out.'.report', FILE_IGNORE_NEW_LINES) : [] as $line) {
        $result += json_decode($line, true);
    }

    $result['before'] = trim((string) file_get_contents($out.'.before'));
    $result['after'] = trim((string) file_get_contents($out.'.after'));
    $result['code'] = (int) trim((string) file_get_contents($out.'.code'));

    foreach (glob($out.'*') ?: [] as $file) {
        unlink($file);
    }

    return $result;
}

beforeEach(function (): void {
    if (($reason = Pty::unavailable()) !== null) {
        $this->markTestSkipped($reason);
    }
});

it('leaves the terminal settings byte-identical after start and stop', function (array $env): void {
    ['pty' => $pty, 'out' => $out] = ttyScenario('start-stop', $env);
    $pty->waitFor('<<READY>>');
    $output = $pty->output();
    $result = ttyResult($pty, $out);

    expect($result['code'])->toBe(0)
        ->and($result['before'])->not->toBe('')
        ->and($result['after'])->toBe($result['before'])
        // alternate screen entered and left, cursor hidden and shown again
        ->and($output)->toContain("\e[?1049h")->toContain("\e[?1049l")->toContain("\e[?25h")->toContain('hello');
})->with([
    'pcntl' => [[]],
    'no pcntl' => [['PTY_NO_PCNTL' => '1']],
]);

it('restores the terminal through the shutdown function when the script exits while started', function (string $scenario, int $code): void {
    ['pty' => $pty, 'out' => $out] = ttyScenario($scenario);
    $pty->waitFor('<<READY>>');
    $result = ttyResult($pty, $out);

    expect($result['code'])->toBe($code)
        ->and($result['after'])->toBe($result['before']);
})->with([
    'exit(1)' => ['exit', 1],
    'uncaught exception' => ['throw', 255],
]);

it('suspends to cooked mode for a child that prompts on /dev/tty, then returns to the TUI mode', function (array $env): void {
    ['pty' => $pty, 'out' => $out] = ttyScenario('suspend', $env);
    $pty->waitFor('<<READY>>');
    $pty->send('a');
    $pty->waitFor('PIN: ');
    $pty->send("1234\r");
    $pty->waitFor('<<BACK>>');
    $pty->send('x');
    $output = $pty->output();
    $result = ttyResult($pty, $out);

    expect($result['code'])->toBe(0)
        // raw before the suspend: one key, no Enter needed
        ->and($result['keyBefore'])->toBe(bin2hex('a'))
        // the child read the line from /dev/tty with echo on in canonical mode; its stdout came back
        ->and($result['child'][0])->toBe(0)
        ->and($result['child'][1])->toBe(['line' => '1234', 'echo' => true, 'icanon' => true])
        ->and($output)->toContain('PIN: 1234')
        // the TUI mode is back: a single key arrives as a raw byte, no echo, output post-processing still on
        ->and($result['mode'])->toBe(['echo' => false, 'icanon' => false, 'isig' => false, 'opost' => true])
        ->and($result['keyAfter'])->toBe(bin2hex('x'));
})->with([
    'pcntl' => [[]],
    'no pcntl' => [['PTY_NO_PCNTL' => '1']],
]);

it('drops keys typed ahead before a suspended child reads the terminal', function (array $env): void {
    ['pty' => $pty, 'out' => $out] = ttyScenario('suspend-ahead', $env);
    $pty->waitFor('<<READY>>');
    $pty->send('ahead'); // half a line, queued while the fixture is not reading (it sleeps one second)
    $pty->waitFor('<<INSIDE>>');
    $pty->send("answer\r");
    $result = ttyResult($pty, $out);

    // the child reads its own line, not "aheadanswer"
    expect($result['code'])->toBe(0)->and(rtrim($result['line']))->toBe('answer');
})->with([
    'pcntl' => [[]],
    'no pcntl' => [['PTY_NO_PCNTL' => '1']],
]);

it('re-applies the saved settings after a child that turned echo off was killed', function (): void {
    ['pty' => $pty, 'out' => $out] = ttyScenario('killed');
    $pty->waitFor('<<READY>>');
    $result = ttyResult($pty, $out);

    expect($result['code'])->toBe(0)
        ->and($result['child'])->toBe('signal 9')
        // -opost set by the killed child is gone: the saved settings were applied again before the TUI mode
        ->and($result['mode'])->toBe(['echo' => false, 'icanon' => false, 'isig' => false, 'opost' => true])
        // the next suspend sees echo on
        ->and($result['cooked'])->toBe(['echo' => true, 'icanon' => true, 'isig' => true, 'opost' => true])
        ->and($result['after'])->toBe($result['before']);
});

it('reports the new window size after a resize', function (array $env): void {
    ['pty' => $pty, 'out' => $out] = ttyScenario('resize', $env, 90, 30);
    $pty->waitFor('<<READY>>');
    $pty->resize(120, 40);
    $result = ttyResult($pty, $out);

    expect($result['first'])->toBe([90, 30])
        ->and($result['second'])->toBe([120, 40])
        ->and($result['after'])->toBe($result['before']);
})->with([
    'pcntl' => [[]],
    'no pcntl' => [['PTY_NO_PCNTL' => '1']],
]);

it('surfaces an external SIGINT as the Ctrl+C byte', function (): void {
    if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('needs pcntl and posix');
    }

    ['pty' => $pty, 'out' => $out] = ttyScenario('sigint');
    $pty->waitFor('<<READY>>');
    $result = ttyResult($pty, $out);

    expect($result['byte'])->toBe('03')
        ->and($result['after'])->toBe($result['before']);
});

it('still writes the leave sequence after SIGTERM or SIGHUP, and restores the settings', function (string $scenario): void {
    if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('needs pcntl and posix');
    }

    ['pty' => $pty, 'out' => $out] = ttyScenario($scenario);
    $pty->waitFor('<<READY>>');
    $result = ttyResult($pty, $out);
    $leave = substr($pty->output(), (int) strpos($pty->output(), '<<READY>>'));

    expect($result['closed'])->toBeTrue()
        ->and($leave)->toContain("\e[?1049l")->toContain("\e[?25h")->toContain("\e[?2004l")->toContain("\e[?7h")
        ->and($result['after'])->toBe($result['before']);
})->with(['SIGTERM' => ['sigterm'], 'SIGHUP' => ['sighup']]);

const MOUSE_ON = "\e[?1000h\e[?1006h";

const MOUSE_OFF = "\e[?1006l\e[?1000l";

it('turns mouse reporting off in the one leave sequence on every way out', function (string $scenario, int $code): void {
    if (in_array($scenario, ['sigterm', 'sighup'], true) && (! function_exists('pcntl_signal') || ! function_exists('posix_kill'))) {
        $this->markTestSkipped('needs pcntl and posix');
    }

    ['pty' => $pty, 'out' => $out] = ttyScenario($scenario, ['PTY_MOUSE' => '1']);
    $before = $pty->waitFor('<<READY>>');
    $result = ttyResult($pty, $out);
    $leave = substr($pty->output(), strlen($before));

    expect($result['code'])->toBe($code)
        ->and($before)->toContain(MOUSE_ON)
        ->and($leave)->toContain(MOUSE_OFF)->and($leave)->not->toContain(MOUSE_ON)
        // reporting goes off before the normal screen is back
        ->and(strpos($leave, MOUSE_OFF))->toBeLessThan(strpos($leave, "\e[?1049l"))
        ->and($result['after'])->toBe($result['before']);
})->with([
    'stop' => ['start-stop', 0],
    'exit(1)' => ['exit', 1],
    'uncaught exception' => ['throw', 255],
    'SIGTERM' => ['sigterm', 0],
    'SIGHUP' => ['sighup', 0],
]);

it('turns mouse reporting off while suspended and on again after, and switches it at run time', function (array $env): void {
    ['pty' => $pty, 'out' => $out] = ttyScenario('suspend-quiet', ['PTY_MOUSE' => '1'] + $env);
    $ready = $pty->waitFor('<<READY>>');
    $inside = substr($pty->waitFor('<<INSIDE>>'), strlen($ready));
    $back = substr($pty->waitFor('<<BACK>>'), strlen($ready) + strlen($inside));
    $result = ttyResult($pty, $out);
    $rest = substr($pty->output(), (int) strpos($pty->output(), '<<BACK>>'));

    expect($ready)->toContain(MOUSE_ON)
        ->and($inside)->toContain(MOUSE_OFF)->and($inside)->not->toContain(MOUSE_ON)
        ->and($back)->toContain(MOUSE_ON)
        ->and(substr($rest, 0, (int) strpos($rest, '<<OFF>>')))->toContain(MOUSE_OFF)
        ->and(substr($rest, (int) strpos($rest, '<<OFF>>'), (int) strpos($rest, '<<ON>>') - (int) strpos($rest, '<<OFF>>')))->toContain(MOUSE_ON)
        ->and(substr($rest, (int) strpos($rest, '<<ON>>')))->toContain(MOUSE_OFF)
        ->and($result['after'])->toBe($result['before']);
})->with([
    'pcntl' => [[]],
    'no pcntl' => [['PTY_NO_PCNTL' => '1']],
]);

it('never writes the mouse enable sequence while mouse reporting is off, and still disables it on the way out', function (string $scenario): void {
    ['pty' => $pty, 'out' => $out] = ttyScenario($scenario);
    $pty->waitFor('<<READY>>');
    $result = ttyResult($pty, $out);

    expect($pty->output())->not->toContain("\e[?1000h")->and($pty->output())->not->toContain("\e[?1006h")
        ->and($pty->output())->toContain(MOUSE_OFF)
        ->and($result['after'])->toBe($result['before']);
})->with(['start-stop', 'exit']);
