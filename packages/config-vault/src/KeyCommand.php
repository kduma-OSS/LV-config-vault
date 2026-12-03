<?php

declare(strict_types=1);

namespace KDuma\ConfigVault;

use Symfony\Component\Process\Process;

/**
 * One started key command (VAULT_DECRYPTION_KEY_COMMAND_{ENV}). The deadline is enforced here, not by Symfony, so the clock can be paused
 * (while a person is asked for something in the browser). stderr is forwarded live to the terminal and also kept (bounded) for diagnostics;
 * what is exposed is sanitized and redacted: stdout (the key) and anything that looks like key material never leaves this class.
 */
final class KeyCommand
{
    /** Raw stderr kept (redaction happens on all of it, before the result is cut to MAX_SHOWN). */
    private const MAX_BUFFER = 16384;

    private const MAX_SHOWN = 4096;

    /** The vault key: base64 of 32 bytes (43 characters, standard alphabet, padding optional). */
    private const KEY_PATTERN = '/(?<![A-Za-z0-9+\/])[A-Za-z0-9+\/]{43}=?(?![A-Za-z0-9+\/=])/';

    private const MAX_LINES = 20;

    private string $stderr = '';

    /** @var list<string> */
    private array $secrets = [];

    /** @var list<string> lines added with note() */
    private array $notes = [];

    private bool $truncated = false;

    private bool $timedOut = false;

    /** A partial last line that might be the start of key material, not yet shown (see passThrough()). */
    private string $held = '';

    private float $heldSince = 0.0;

    /** After a held run was shown because nothing arrived for a while: the key alphabet run that starts the next chunk may be its continuation and is masked. */
    private bool $continuing = false;

    /** A held run of at least this many characters is masked, not shown, when the wait ends mid-line (it may be the start of a key). */
    private const MASK_RUN = 12;

    /** @var ?\Closure(string): void where the redacted live stderr goes (null: nowhere) */
    private ?\Closure $sink = null;

    /** A run of key alphabet characters at the end of the live output is held back at most this long (a prompt such as "Touch key" must show). */
    private const HOLD_SECONDS = 0.25;

    /** Longest trailing run that is held: an age secret key is 74 characters, the vault key 44. */
    private const MAX_HELD_RUN = 80;

    private readonly float $started;

    private float $pausedTotal = 0.0;

    private ?float $pausedAt = null;

    private function __construct(
        private readonly Process $process,
        private readonly string $source,
        private readonly int $timeout,
        private readonly \Closure $failure,
    ) {
        $this->started = microtime(true);
    }

    /**
     * @param  string|list<string>  $command  a shell command line, or an argv array (no shell)
     * @param  string  $source  label of where the key comes from (the variable name, "{env}.decrypt.key.age"), see source()
     * @param  array<string, string|false>  $extraEnv  added to the environment of the command (false unsets a variable)
     * @param  ?\Closure(?int, ?string): VaultException  $failure  builds the exception for (exit code, reason); default: keyCommandFailed()
     * @param  ?\Closure(string): void  $stderrSink  receives the live (redacted) stderr when $passStderr; default: the STDERR stream
     */
    public static function start(string $env, string|array $command, string $source, string $cwd, int $timeout, array $extraEnv = [], bool $passStderr = true, ?\Closure $failure = null, ?\Closure $stderrSink = null): self
    {
        $process = is_array($command)
            ? new Process($command, $cwd, $extraEnv !== [] ? $extraEnv : null)
            : Process::fromShellCommandline($command, $cwd, $extraEnv !== [] ? $extraEnv : null);
        $process->setTimeout(null);
        $failure ??= static fn (?int $exitCode, ?string $reason): VaultException => VaultException::keyCommandFailed($env, $source, $exitCode, $reason);
        $self = new self($process, $source, $timeout, $failure);

        if ($passStderr) {
            $self->sink = $stderrSink ?? (defined('STDERR') ? static function (string $text): void {
                fwrite(STDERR, $text);
            } : null);
        }

        $process->start(static function (string $type, string $buffer) use ($self): void {
            if ($type !== Process::ERR) {
                return;
            }

            $self->passThrough($buffer);

            $self->collect($buffer);
        });

        return $self;
    }

    /**
     * Live stderr, redacted before it is shown: a helper that prints the seed or a key in a diagnostic must not put it
     * in the terminal or a CI log. Complete lines are shown at once (redacted). In a partial last line everything up to
     * the trailing run of key alphabet characters ([A-Za-z0-9+/=-], at most 80) is shown at once, so "Enter PIN: " appears
     * immediately; that run is held back because a key may be split across chunks, and shown (redacted) with the rest of
     * its line, or, when nothing more arrives for HOLD_SECONDS (see running()), as "[redacted]" if it is MASK_RUN characters or longer
     * (shorter ones, a prompt like "Touch key", are shown); the key alphabet run that starts the next chunk is then masked as well,
     * so the two halves of a stalled key never appear in the log. At the end of the command what is held is shown (redacted).
     */
    private function passThrough(string $chunk): void
    {
        if ($this->sink === null) {
            return;
        }

        if ($this->continuing) {
            $chunk = $this->maskContinuation($chunk);

            if ($chunk === '') {
                return;
            }
        }

        $text = $this->held.$chunk;
        $hold = '';

        if (preg_match('/(?<![A-Za-z0-9+\/=-])[A-Za-z0-9+\/=-]{1,'.self::MAX_HELD_RUN.'}\z/', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $hold = $m[0][0];
            $text = substr($text, 0, $m[0][1]);
        }

        if ($hold !== '') {
            $this->heldSince = microtime(true);
        }

        $this->held = $hold;

        if ($text !== '') {
            ($this->sink)($this->redactLive($text));
        }
    }

    /** Shows what passThrough() still holds (the command ended or the hold time is over). */
    private function flushHeld(bool $onlyStale): void
    {
        if ($this->sink === null || $this->held === '' || ($onlyStale && microtime(true) - $this->heldSince < self::HOLD_SECONDS)) {
            return;
        }

        $text = $this->held;
        $this->held = '';

        if ($onlyStale) {
            // The end of the wait is not the end of a token: the rest of a key may arrive later and would be filtered on its
            // own. A run that could be the start of a key is replaced by a mask, and the continuation is masked too.
            $text = strlen($text) >= self::MASK_RUN ? '[redacted]' : $text;
            $this->continuing = true;
        }

        ($this->sink)($this->redactLive($text));
    }

    /** Drops (masks) the leading key alphabet run of a chunk that continues a run shown before; returns the rest. */
    private function maskContinuation(string $chunk): string
    {
        $run = strspn($chunk, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=-');

        if ($run > 0 && $this->sink !== null) {
            ($this->sink)('[redacted]');
        }

        if ($run < strlen($chunk)) {
            $this->continuing = false;
        }

        return substr($chunk, $run);
    }

    private function redactLive(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        foreach ($this->secrets as $secret) {
            $text = self::redactToken($text, $secret);
        }

        return (string) preg_replace(['/AGE-SECRET-KEY-1[0-9A-Z]+/', self::KEY_PATTERN], '[redacted]', $text);
    }

    private function collect(string $chunk): void
    {
        $this->stderr .= $chunk;

        if (strlen($this->stderr) > self::MAX_BUFFER) {
            $this->stderr = substr($this->stderr, -self::MAX_BUFFER);
            $this->truncated = true;
        }
    }

    /**
     * Adds a line to the diagnostics, in order with the stderr output (a message of a plugin, which `age` does not pass on). Shown once even
     * when the client prints the same line to stderr as well.
     */
    public function note(string $line): void
    {
        $line = $this->clean($line);

        if ($line === '') {
            return;
        }

        $this->notes[] = $line;
        $this->collect(($this->stderr === '' || str_ends_with($this->stderr, "\n") ? '' : "\n").$line."\n");
    }

    /** Polls the process; past the deadline it is stopped and counts as timed out. */
    public function running(): bool
    {
        if (! $this->process->isRunning()) {
            $this->flushHeld(false);

            return false;
        }

        $this->flushHeld(true);

        if ($this->timeout > 0 && $this->timeLeft() <= 0) { // timeout 0 = no deadline (like Symfony's setTimeout(0))
            $this->timedOut = true;
            $this->stop();

            return false;
        }

        return true;
    }

    public function pauseClock(): void
    {
        $this->pausedAt ??= microtime(true);
    }

    public function resumeClock(): void
    {
        if ($this->pausedAt !== null) {
            $this->pausedTotal += microtime(true) - $this->pausedAt;
            $this->pausedAt = null;
        }
    }

    /** Blocks until the command is finished (or timed out). */
    public function wait(): void
    {
        while ($this->running()) {
            usleep(20_000);
        }
    }

    public function stop(): void
    {
        $pids = $this->descendants();
        $this->signal($pids, 'TERM');
        $this->process->stop(2);
        $this->signal($pids, 'KILL'); // a pipeline's children outlive the shell that was stopped
    }

    /**
     * Pids of all descendants of the command (portable: ps, no pcntl), collected before the root is stopped because orphans are re-parented.
     *
     * @return list<int>
     */
    private function descendants(): array
    {
        $root = $this->process->getPid();

        // no ps and kill on Windows; stopping the process already ends the tree there (taskkill /T)
        if (PHP_OS_FAMILY === 'Windows' || $root === null || ! $this->process->isRunning()) {
            return [];
        }

        $ps = new Process(['ps', '-A', '-o', 'pid=,ppid=']);

        try {
            $ps->run();
        } catch (\Throwable) {
            return [];
        }

        $children = [];

        foreach (explode("\n", $ps->getOutput()) as $line) {
            if (preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $m) === 1) {
                $children[(int) $m[2]][] = (int) $m[1];
            }
        }

        $found = [];
        $queue = [$root];

        while ($queue !== []) {
            foreach ($children[array_shift($queue)] ?? [] as $pid) {
                if (! in_array($pid, $found, true)) {
                    $found[] = $pid;
                    $queue[] = $pid;
                }
            }
        }

        return $found;
    }

    /** @param  list<int>  $pids */
    private function signal(array $pids, string $signal): void
    {
        if ($pids === []) {
            return;
        }

        try {
            (new Process(['kill', '-'.$signal, ...array_map('strval', $pids)]))->run();
        } catch (\Throwable) {
            // already gone
        }
    }

    /** Seconds of running time that count against the deadline. */
    public function elapsed(): int
    {
        return (int) floor($this->activeTime());
    }

    /** Where the key comes from: the variable name, or "{env}.decrypt.key.age". */
    public function source(): string
    {
        return $this->source;
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    /** Strings (PINs) to hide from stderrLines(). */
    public function redact(#[\SensitiveParameter] string $secret): void
    {
        if (strlen($secret) >= 4) { // shorter strings would be replaced everywhere
            $this->secrets[] = $secret;
        }
    }

    /**
     * Text of a plugin (a message, an error, a prompt) made safe to show: control sequences removed, registered secrets replaced.
     */
    public function clean(string $text): string
    {
        $text = self::scrub($text);

        foreach ($this->secrets as $secret) {
            $text = self::redactToken($text, $secret);
        }

        return trim($text);
    }

    /** Replaces $secret only where it is a whole token, so "123456" does not eat a part of "12345678". */
    private static function redactToken(string $text, string $secret): string
    {
        return (string) preg_replace('/(?<![A-Za-z0-9])'.preg_quote($secret, '/').'(?![A-Za-z0-9])/u', '[redacted]', $text);
    }

    private static function scrub(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/\e\[[0-?]*[ -\/]*[@-~]|\e\][^\a\e]*(?:\a|\e\\\\)|\e[@-Z\\\\-_]/u', '', $text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return (string) preg_replace('/[^\P{C}\n\t]/u', '', $text);
    }

    /** @return list<string> the last lines of stderr: control sequences removed, secrets replaced by "[redacted]" */
    public function stderrLines(): array
    {
        $text = self::scrub($this->stderr);

        $secrets = $this->secrets;
        $output = trim($this->process->getOutput());

        if (strlen($output) >= 4) { // shorter output would be replaced everywhere ("0" in "code 0 of 10")
            $secrets[] = $output;
        }

        if ($output !== '') {
            foreach (preg_split('/\s+/', $output, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                if (strlen($token) >= 16) {
                    $secrets[] = $token;
                }
            }
        }

        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        if (strlen($output) >= 4) {
            $text = str_replace($output, '[redacted]', $text); // the whole stdout is long and key-like: plain replacement
        }

        foreach ($secrets as $secret) {
            $text = self::redactToken($text, $secret);
        }

        $text = (string) preg_replace(['/AGE-SECRET-KEY-1[0-9A-Z]+/', self::KEY_PATTERN], '[redacted]', $text);

        // Cut only now that everything is redacted; a cut may leave a partial first line, which is dropped.
        $cut = $this->truncated;

        if (strlen($text) > self::MAX_SHOWN) {
            $text = substr($text, -self::MAX_SHOWN);
            $cut = true;
        }

        if ($cut) {
            $newline = strpos($text, "\n");
            $text = $newline === false ? '' : substr($text, $newline + 1);
        }

        $lines = [];
        $noted = [];

        foreach (explode("\n", $text) as $line) {
            $line = rtrim(str_replace("\t", ' ', $line));

            if (trim($line) === '') {
                continue;
            }

            if ($this->isNoted($line)) {
                if (isset($noted[$line])) {
                    continue; // the client passed the message on to stderr, too
                }

                $noted[$line] = true;
            }

            $lines[] = $line;
        }

        return array_slice($lines, -self::MAX_LINES);
    }

    private function isNoted(string $line): bool
    {
        foreach ($this->notes as $note) {
            if (in_array($line, array_map(static fn (string $l): string => rtrim($l), explode("\n", $note)), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The trimmed stdout of a finished command.
     *
     * @param  bool  $withDetail  attach stderrLines() to the exception (for a UI; the message stays the same)
     *
     * @throws VaultException
     */
    public function output(bool $withDetail = false): string
    {
        $this->flushHeld(false);
        $detail = $withDetail ? $this->stderrLines() : null;

        if ($this->timedOut) {
            throw $this->failed(null, 'timed out after '.$this->timeout.'s', $detail);
        }

        if (! $this->process->isSuccessful()) {
            throw $this->failed($this->process->getExitCode(), null, $detail);
        }

        $output = trim($this->process->getOutput());

        if ($output === '') {
            throw $this->failed(0, 'empty output', $detail);
        }

        return $output;
    }

    /** @param  ?list<string>  $detail */
    private function failed(?int $exitCode, ?string $reason, ?array $detail): VaultException
    {
        $e = ($this->failure)($exitCode, $reason);

        return $detail !== null ? $e->withDetail($detail) : $e;
    }

    private function activeTime(): float
    {
        $now = $this->pausedAt ?? microtime(true);

        return max(0.0, $now - $this->started - $this->pausedTotal);
    }

    private function timeLeft(): float
    {
        return $this->timeout - $this->activeTime();
    }
}
