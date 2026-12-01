<?php

declare(strict_types=1);

/*
 * Drives App\Tui\PosixTty inside a real pty (see tests/Tui/Pty.php and tests/Feature/Tui/PosixTtyPtyTest.php).
 * Usage: php tty.php SCENARIO; results go to the JSON-lines file in PTY_REPORT, markers "<<NAME>>" to the terminal.
 * PTY_NO_PCNTL=1 forces the path without pcntl; PTY_MOUSE=1 switches mouse reporting on before start().
 */

use App\Tui\Frame;
use App\Tui\PosixTty;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$scenario = $argv[1] ?? '';
$tty = new PosixTty(getenv('PTY_NO_PCNTL') !== '1');

if (getenv('PTY_MOUSE') === '1') {
    $tty->mouse(true);
}

$note = static function (string $key, mixed $value): void {
    file_put_contents((string) getenv('PTY_REPORT'), json_encode([$key => $value])."\n", FILE_APPEND);
};
$marker = static function (string $name): void {
    fwrite(STDOUT, "<<{$name}>>");
};
// the flags of the terminal as `stty -a` (run with the terminal as stdin) reports them
$flags = static function (string $command = 'stty -a'): array {
    $all = (string) shell_exec($command);
    $result = [];

    foreach (['echo', 'icanon', 'isig', 'opost'] as $flag) {
        $result[$flag] = preg_match('/(^|\s)'.$flag.'(\s|$)/m', $all) === 1;
    }

    return $result;
};
$readFor = static function (float $seconds) use ($tty): string {
    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline) {
        $bytes = $tty->read(0.1);

        if ($bytes !== null) {
            return $bytes;
        }
    }

    return '';
};
$frame = new Frame(20, 3);
$frame->put(0, 0, 'hello');

switch ($scenario) {
    case 'start-stop':
        $tty->start();
        $tty->draw($frame);
        $marker('READY');
        $tty->stop();
        $tty->stop();
        break;

    case 'exit':
        $tty->start();
        $tty->draw($frame);
        $marker('READY');
        exit(1);

    case 'throw':
        $tty->start();
        $tty->draw($frame);
        $marker('READY');
        throw new RuntimeException('boom');
    case 'suspend':
        $tty->start();
        $tty->draw($frame);
        $marker('READY');
        $note('keyBefore', bin2hex($readFor(5)));
        $child = $tty->suspend(static function (): array {
            $process = Process::fromShellCommandline('"$PHP" "$PROMPT"', null, ['PHP' => PHP_BINARY, 'PROMPT' => __DIR__.'/prompt.php']);
            $process->setTimeout(20);
            $process->run();

            return [$process->getExitCode(), json_decode($process->getOutput(), true), $process->getErrorOutput()];
        });
        $note('child', $child);
        $note('mode', $flags());
        $tty->draw($frame);
        $marker('BACK');
        $note('keyAfter', bin2hex($readFor(5)));
        $tty->stop();
        break;

    case 'suspend-ahead':
        $tty->start();
        $marker('READY');
        // not reading: what the test types now stays queued, half a line in the raw mode, until suspend() is called
        usleep(1_000_000);
        $note('line', $tty->suspend(static function () use ($marker): string {
            $marker('INSIDE');
            $tty = fopen('/dev/tty', 'r');

            return (string) fgets($tty); // the cooked mode: a line, from whatever the child sees on the terminal
        }));
        $tty->stop();
        break;

    case 'suspend-quiet':
        $tty->start();
        $marker('READY');
        $tty->suspend(static function () use ($marker): void {
            $marker('INSIDE');
        });
        $marker('BACK');
        $tty->mouse(false);
        $marker('OFF');
        $tty->mouse(true);
        $marker('ON');
        $tty->stop();
        break;

    case 'killed':
        $tty->start();
        $marker('READY');
        $note('child', $tty->suspend(static function (): string {
            $process = Process::fromShellCommandline('stty -echo -opost < /dev/tty; kill -9 $$');

            try {
                $process->run();
            } catch (ProcessSignaledException $e) {
                return 'signal '.$e->getSignal();
            }

            return 'exit '.$process->getExitCode();
        }));
        $note('mode', $flags());
        $note('cooked', $tty->suspend(static fn (): array => $flags('stty -a < /dev/tty')));
        $tty->stop();
        break;

    case 'resize':
        $tty->start();
        $first = $tty->size();
        $note('first', $first);
        $marker('READY');
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline && $tty->size() === $first) {
            $tty->read(0.1);
        }
        $note('second', $tty->size());
        $tty->stop();
        break;

    case 'sigint':
        $tty->start();
        $marker('READY');
        posix_kill(getmypid(), SIGINT);
        $note('byte', bin2hex((string) $tty->read(2.0)));
        $tty->stop();
        break;

    case 'sigterm':
    case 'sighup':
        $tty->start();
        $tty->draw($frame);
        $marker('READY');
        posix_kill(getmypid(), $scenario === 'sigterm' ? SIGTERM : SIGHUP);
        $tty->read(0.1);
        $note('closed', $tty->closed());
        $tty->stop();
        break;

    default:
        fwrite(STDERR, "unknown scenario\n");
        exit(2);
}
