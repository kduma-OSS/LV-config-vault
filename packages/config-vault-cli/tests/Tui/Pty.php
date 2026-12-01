<?php

declare(strict_types=1);

namespace Tests\Tui;

/**
 * Runs a command in a real pseudo-terminal that is its controlling terminal (a grandchild can open /dev/tty), with a window size,
 * from a test process that has no terminal itself. The driver is tests/Fixtures/pty/run.py on python3's pty module: the same on Linux
 * and macOS, unlike util-linux and BSD `script`, and it can resize the window. Tests skip with Pty::unavailable() as the reason.
 */
final class Pty
{
    private const string DRIVER = __DIR__.'/../Fixtures/pty/run.py';

    private string $output = '';

    /** Where the next waitFor() starts searching, so the same marker can be awaited twice. */
    private int $cursor = 0;

    private ?int $exitCode = null;

    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     */
    private function __construct(
        private $process,
        private array $pipes,
    ) {}

    /** Null when the driver can run here, otherwise why not (the skip message). */
    public static function unavailable(): ?string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return 'pty tests need a POSIX system.';
        }

        exec('python3 -I -c "import pty, termios, fcntl" 2>/dev/null', $out, $code);

        return $code === 0 ? null : 'pty tests need python3 with the pty module (tests/Fixtures/pty/run.py).';
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env  added to the environment of this process
     */
    public static function start(array $command, int $columns = 80, int $rows = 24, array $env = [], ?string $cwd = null): self
    {
        $process = proc_open(
            ['python3', '-I', self::DRIVER, (string) $columns, (string) $rows, ...$command],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $env + getenv(),
        );

        if (! is_resource($process)) {
            throw new \RuntimeException('Cannot start the pty driver.');
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return new self($process, $pipes);
    }

    /** Waits until $marker appears in the output after the previous marker; returns the output up to and including it. */
    public function waitFor(string $marker, float $timeout = 10.0): string
    {
        $deadline = microtime(true) + $timeout;

        while (($at = $this->find($marker)) === null) {
            // checked before reading: once the command exited and the pipe is empty, the marker can no longer come
            $exited = ! $this->running();

            if (! $this->pump(0.05) && $exited || microtime(true) > $deadline) {
                throw new \RuntimeException(sprintf("Timed out waiting for %s in the pty output:\n%s\n%s", json_encode($marker), $this->printable(), stream_get_contents($this->pipes[2])));
            }
        }

        $this->cursor = $at + strlen($marker);

        return substr($this->output, 0, $this->cursor);
    }

    /** Types bytes into the terminal. */
    public function send(string $bytes): void
    {
        $this->command('send '.bin2hex($bytes));
    }

    /** Changes the window size; the foreground process group gets SIGWINCH. */
    public function resize(int $columns, int $rows): void
    {
        $this->command("resize {$columns} {$rows}");
    }

    /** Waits for the command to exit and returns its exit code (128 + signal when killed); kills it after $timeout seconds. */
    public function wait(float $timeout = 10.0): int
    {
        $deadline = microtime(true) + $timeout;

        while ($this->running()) {
            if (microtime(true) > $deadline) {
                proc_terminate($this->process, 9);

                throw new \RuntimeException("The pty command did not exit within {$timeout}s:\n".$this->printable());
            }
            $this->pump(0.05);
        }

        $this->pump(0);

        return (int) $this->exitCode;
    }

    /** Everything the command wrote to the terminal so far (escape sequences and "\r\n" included). */
    public function output(): string
    {
        $this->pump(0);

        return $this->output;
    }

    /** Whether mouse reporting was switched on at some point (the SGR enable sequence was written). */
    public function mouseEnabled(): bool
    {
        return str_contains($this->output(), "\e[?1000h");
    }

    /** Whether the output leaves mouse reporting off: the disable sequence came after the last enable sequence, if there was one. */
    public function mouseLeftOff(): bool
    {
        $output = $this->output();
        $off = strrpos($output, "\e[?1006l\e[?1000l");
        $on = strrpos($output, "\e[?1000h");

        return $off !== false && ($on === false || $off > $on);
    }

    public function __destruct()
    {
        if ($this->running()) {
            proc_terminate($this->process, 9);
        }

        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (is_resource($this->process)) {
            proc_close($this->process);
        }
    }

    private function find(string $marker): ?int
    {
        $at = strpos($this->output, $marker, $this->cursor);

        return $at === false ? null : $at;
    }

    private function command(string $line): void
    {
        fwrite($this->pipes[0], $line."\n");
        fflush($this->pipes[0]);
    }

    /** Reads what is available within $timeout seconds; true when something arrived. */
    private function pump(float $timeout): bool
    {
        $read = [$this->pipes[1]];
        $write = $except = null;

        if (@stream_select($read, $write, $except, 0, (int) ($timeout * 1e6)) < 1) {
            return false;
        }

        $chunk = (string) fread($this->pipes[1], 65536);
        $this->output .= $chunk;

        return $chunk !== '';
    }

    private function running(): bool
    {
        if ($this->exitCode !== null) {
            return false;
        }

        $status = proc_get_status($this->process);

        if ($status['running']) {
            return true;
        }

        $this->exitCode = $status['exitcode'];

        return false;
    }

    private function printable(): string
    {
        return addcslashes($this->output, "\0..\37\177");
    }
}
