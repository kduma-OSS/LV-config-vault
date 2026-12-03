<?php

declare(strict_types=1);

namespace App\Tui;

use App\Editor\KeyUnlock;
use App\Editor\UnlockTarget;
use KDuma\LaravelConfigVault\Commands\OutputSafe;

/**
 * The unlock panel: one background job of App\Editor\KeyUnlock (the age envelope with a prompt broker) driven from the Screen's
 * pump, without leaving the screen. Every pass polls the job (status() pumps it); the panel shows the job's sanitized log, the state
 * ("Waiting for the key command…", "Touch your YubiKey…") and the question of the age plugin: a masked field for a secret (the PIN),
 * a plain one for a public answer, a two-entry choice for a confirmation. A failure shows the message, the detail lines and the PIN
 * tries left (or that the PIN is locked) and offers Retry or Back, never an automatic retry.
 *
 * The answer is sent on the pass after the frame without it was drawn (KeyUnlock::answer() may block for seconds while it writes),
 * and the field's buffer is blanked as soon as Enter is pressed. Esc / Ctrl+C cancel the job; Ctrl+T cancels it and asks the caller
 * to hand the terminal over instead (for a question the broker cannot see). run() returns one of the outcome constants; the job never
 * outlives it (cancelled in its finally, also on InputClosed).
 *
 * SecretReveal starts the job without KeyCommand's raw copy of the child's stderr to the terminal (the log shows it cleaned). As a
 * safeguard against anything else a helper writes to the terminal, whenever the log changes the panel repaints the whole screen.
 * It stays: only the stderr pass-through is known to be off, not everything a plugin or age may do with the tty.
 *
 * Mouse (only as far as the buttons need): while it is on the panel ends with a row of buttons, each handled as its key: [ Send ]
 * (Enter), [ Cancel ] (Esc: the field is blanked as by the key) and [ Use the terminal ] (Ctrl+T) while a question is out, only the
 * last two while the job works, [ Choose ] and [ Cancel ] after a failure. A click on an entry of a confirmation or of Retry / Back
 * selects it (it never chooses); every other click and the wheel do nothing.
 *
 * @internal
 */
final class UnlockView implements MouseView
{
    /** The key is memoised: go on with the reveal. */
    public const string DONE = 'done';

    /** Cancelled, or Back after a failure (failure() tells which). */
    public const string BACK = 'back';

    /** Retry chosen after a failure: the caller starts a new job. */
    public const string RETRY = 'retry';

    /** Ctrl+T: the job is cancelled, the caller runs the key on the normal screen. */
    public const string TERMINAL = 'terminal';

    private const int LOG_LINES = 6;

    private const int MAX_WIDTH = 84;

    /** After this many seconds without a question and without output, the panel suggests the terminal. */
    private const int QUIET_SECONDS = 3;

    /** @var array<string, mixed> the last status of the job */
    private array $status = ['state' => KeyUnlock::RUNNING, 'log' => [], 'elapsed' => 0, 'timeout' => 0];

    /** The field of the outstanding secret or public question. */
    private ?TextInput $field = null;

    /** Id of the question the field (or the choice) belongs to. */
    private ?int $shown = null;

    /** Id of the question answered last: not shown again while the plugin works on the answer. */
    private ?int $answered = null;

    /** @var ?array<string, mixed> the answer waiting for its frame to be drawn */
    private ?array $reply = null;

    private int $replyTo = 0;

    private bool $replyDrawn = false;

    private int $replyPasses = 0;

    /** Selected entry of a confirmation or of Retry / Back. */
    private int $choice = 0;

    private bool $sawPrompt = false;

    private bool $cancelled = false;

    /** @var ?array{message: string, detail: list<string>} */
    private ?array $failure = null;

    private bool $locked = false;

    private ?string $note = null;

    /** @var list<string> */
    private array $log = [];

    private string $signature = '';

    private readonly Buttons $buttons;

    /** @var list<array{0: int, 1: int, 2: int, 3: int}> [row, left column, width, entry index] of the entries at the last draw */
    private array $entryRows = [];

    public function __construct(
        private readonly KeyUnlock $unlock,
        private readonly string $job,
        private readonly UnlockTarget $target,
        private ?int $triesLeft = null,
    ) {
        $this->buttons = new Buttons;
    }

    /**
     * Shows the panel until the job is done, cancelled or handed over, or a failure is answered with Retry or Back.
     *
     * @return self::DONE|self::BACK|self::RETRY|self::TERMINAL
     *
     * @throws InputClosed
     */
    public function run(Screen $screen): string
    {
        $detach = $screen->onTick($this->poll(...));

        try {
            $this->poll($screen);
            $outcome = $screen->run($this);

            return in_array($outcome, [self::DONE, self::RETRY, self::TERMINAL], true) ? $outcome : self::BACK;
        } finally {
            $detach();
            $this->field?->wipe();
            $this->field = null;
            $this->dropReply();
            // a finished job is not touched; a running one is stopped (Back, Ctrl+T, InputClosed, any exception)
            $this->unlock->cancel($this->job);
            // what the child wrote to the terminal must not stay under the next frame
            $screen->tty()->invalidate();
        }
    }

    /** @return ?array{message: string, detail: list<string>} the failure the panel ended with; null when it ended otherwise */
    public function failure(): ?array
    {
        return $this->cancelled ? null : $this->failure;
    }

    /** Esc or Ctrl+C cancelled the job. */
    public function cancelled(): bool
    {
        return $this->cancelled;
    }

    /** The PIN tries left as last reported (kept for the next job of the same reveal). */
    public function triesLeft(): ?int
    {
        return $this->triesLeft;
    }

    public function draw(Frame $frame, int $rows): void
    {
        $width = min(self::MAX_WIDTH, $frame->width - 2);
        $inner = max(4, $width - 4);
        $content = $this->content($inner, max(1, $rows - 2), $frame->mouse);
        [$top, $left, $boxWidth, $height] = Box::draw($frame, $rows, $width, count($content) + 2, 'Unlocking '.$this->target->label());
        $this->buttons->clear();
        $this->entryRows = [];
        // too tall for the terminal: the top (the log first) gives way, the question, the choices and the buttons stay
        $skip = max(0, count($content) - $height);
        $entry = count(array_filter(array_slice($content, 0, $skip), static fn (array $row): bool => $row[0] === 'entry'));

        foreach (array_slice($content, $skip) as $i => $row) {
            if ($row[0] === 'field') {
                $this->field?->drawField($frame, $top + $i, $left, $boxWidth);
            } elseif ($row[0] === 'entry') {
                $frame->put($top + $i, $left, ($row[3] ? '› ' : '  ').Text::cell($row[1], $boxWidth - 2), $row[3] ? Style::REVERSE : Style::PLAIN);
                $this->entryRows[] = [$top + $i, $left, $boxWidth, $entry++];
            } elseif ($row[0] === 'buttons') {
                $this->buttons->row($frame, $top + $i, $left, $boxWidth, $this->buttonKeys());
            } else {
                $frame->put($top + $i, $left, Text::clip($row[1], $boxWidth), $row[2]);
            }
        }

        if ($this->reply !== null) {
            $this->replyDrawn = true;
        }
    }

    public function handle(Key $key, Screen $screen): ?Done
    {
        if ($this->state() === KeyUnlock::FAILED) {
            return $this->handleFailure($key);
        }

        if ($key->is(Key::ESC, Key::ctrl('c'))) {
            $this->field?->wipe();
            $this->dropReply();
            $this->unlock->cancel($this->job);
            $this->unlock->discard($this->job);
            $this->cancelled = true;

            return new Done(self::BACK);
        }

        if ($key->is(Key::ctrl('t'))) {
            $this->field?->wipe();
            $this->dropReply();

            return new Done(self::TERMINAL);
        }

        $prompt = $this->prompt();

        if ($prompt === null || $this->reply !== null) {
            return null;
        }

        if ($prompt['kind'] === 'confirm') {
            match (true) {
                $key->is(Key::UP, Key::LEFT) => $this->choice = 0,
                $key->is(Key::DOWN, Key::RIGHT, Key::TAB) => $this->choice = 1,
                default => null,
            };

            if ($key->is(Key::ENTER)) {
                $this->queueReply($prompt['id'], ['confirm' => $this->choice === 0]);
            }

            return null;
        }

        $done = $this->field?->handle($key, $screen);

        if ($done !== null) {
            $this->field = null;
            $this->queueReply($prompt['id'], ['value' => (string) $done->value]);
            unset($done);
        }

        return null;
    }

    public function mouse(Mouse $event, Screen $screen): ?Done
    {
        $button = $this->buttons->hit($event);

        if ($button !== null) {
            return $this->handle($button, $screen);
        }

        $prompt = $this->reply === null ? $this->prompt() : null;
        $choosing = $this->state() === KeyUnlock::FAILED || $prompt !== null && $prompt['kind'] === 'confirm';

        if (! $event->click() || ! $choosing) {
            return null;
        }

        foreach ($this->entryRows as [$row, $left, $width, $index]) {
            if ($event->in($row, $left, $width, 1)) {
                $this->choice = $index;
            }
        }

        return null;
    }

    public function mouseHints(): string
    {
        return $this->hints();
    }

    public function hints(): string
    {
        if ($this->state() === KeyUnlock::FAILED) {
            return count($this->entries()) > 1 ? '↑↓ move  Enter choose  Esc back' : 'Enter back  Esc back';
        }

        $prompt = $this->reply === null ? $this->prompt() : null;

        return match (true) {
            $prompt !== null && $prompt['kind'] === 'confirm' => '↑↓ move  Enter choose  Esc cancel  Ctrl+T use the terminal',
            $prompt !== null => 'Enter send  Esc cancel  Ctrl+T use the terminal',
            default => 'Esc cancel  Ctrl+T use the terminal',
        };
    }

    public function takesText(): bool
    {
        return $this->field !== null && $this->reply === null && $this->state() === KeyUnlock::RUNNING;
    }

    /** One pass of the pump: sends a pending answer, polls the job and follows its state. */
    private function poll(Screen $screen): void
    {
        if ($this->reply !== null && ($this->replyDrawn || ++$this->replyPasses > 2)) {
            $this->send();
        }

        $previous = $this->state();
        $status = $this->unlock->status($this->job);

        if ($status === null) {
            // cannot happen while this panel owns the job; ends like a failure, without a retry loop
            $this->failure = ['message' => sprintf('Vault: the key job for %s is no longer known.', $this->target->displayName()), 'detail' => []];
            $screen->finish(self::BACK);

            return;
        }

        $this->status = $status;
        $state = $this->state();

        if ($state === KeyUnlock::DONE) {
            // Esc typed just before the job ended may still sit in the decoder (a lone ESC waits to be a key) or in the queue: the
            // pump ticks before it handles keys, so the key gets its pass first and cancel wins
            if (! $screen->inputPending()) {
                $screen->finish(self::DONE);
            }

            return;
        }

        if ($state === KeyUnlock::CANCELLED) {
            $this->cancelled = true;
            $screen->finish(self::BACK);

            return;
        }

        $log = array_values(array_map(static fn (mixed $line): string => OutputSafe::clean((string) $line, '?', false), is_array($status['log'] ?? null) ? $status['log'] : []));

        if ($log !== $this->log) {
            // safeguard (see the class comment): repaint everything, not only what changed
            $this->log = $log;
            $screen->tty()->invalidate();
        }

        $this->scanTries([...$log, (string) ($status['prompt']['text'] ?? '')]);

        if ($state === KeyUnlock::FAILED && $previous !== KeyUnlock::FAILED) {
            $this->failed();
        } elseif ($state === KeyUnlock::RUNNING) {
            $this->follow();
        }

        $signature = serialize([$state, $status['prompt']['id'] ?? null, $status['status'] ?? null, $log, (int) ($status['elapsed'] ?? 0), $this->note]);

        if ($signature !== $this->signature) {
            $this->signature = $signature;
            $screen->redraw();
        }
    }

    /** A new question gets a fresh field (or choice); the same question keeps what is being typed. */
    private function follow(): void
    {
        $prompt = $this->prompt();

        if ($prompt === null) {
            if ($this->field !== null) {
                $this->field->wipe(); // the question went away (failed after its own limit)
                $this->field = null;
            }

            $this->shown = null;

            return;
        }

        $this->sawPrompt = true;

        if ($this->shown === $prompt['id']) {
            return;
        }

        $this->field?->wipe();
        $this->field = null;
        $this->shown = $prompt['id'];
        $this->choice = 0;

        if ($prompt['kind'] !== 'confirm') {
            $secret = $prompt['kind'] === 'secret';
            $this->field = new TextInput(
                '',
                validate: $secret ? static fn (string $value): ?string => $value === '' ? 'Type the PIN, or press Esc to cancel.' : null : null,
                masked: $secret,
            );
        }
    }

    private function failed(): void
    {
        $this->field?->wipe();
        $this->field = null;
        $this->dropReply();
        $error = is_array($this->status['error'] ?? null) ? $this->status['error'] : [];
        $detail = array_values(array_map(strval(...), is_array($error['detail'] ?? null) ? $error['detail'] : []));
        $this->failure = [
            'message' => is_string($error['message'] ?? null) ? $error['message'] : sprintf('Vault: the key for %s could not be read.', $this->target->displayName()),
            // as the browser editor: the detail lines, or the log when there are none
            'detail' => $detail !== [] ? $detail : $this->log,
        ];

        if (is_int($error['triesLeft'] ?? null)) {
            $this->triesLeft = $error['triesLeft'];
        }

        $this->locked = ($error['locked'] ?? false) === true;
        $this->choice = count($this->entries()) - 1; // Back
    }

    private function handleFailure(Key $key): ?Done
    {
        $entries = array_keys($this->entries());

        if ($key->is(Key::ESC, Key::ctrl('c'))) {
            return new Done(self::BACK);
        }

        match (true) {
            $key->is(Key::UP) => $this->choice = max(0, $this->choice - 1),
            $key->is(Key::DOWN) => $this->choice = min(count($entries) - 1, $this->choice + 1),
            default => null,
        };

        return $key->is(Key::ENTER) ? new Done($entries[$this->choice] ?? self::BACK) : null;
    }

    /** @return array<string, string> */
    private function entries(): array
    {
        return $this->locked ? [self::BACK => 'Back'] : [self::RETRY => 'Retry', self::BACK => 'Back'];
    }

    /** @param  array<string, mixed>  $reply */
    private function queueReply(int $prompt, #[\SensitiveParameter] array $reply): void
    {
        $this->reply = $reply;
        $this->replyTo = $prompt;
        $this->replyDrawn = false;
        $this->replyPasses = 0;
        $this->answered = $prompt;
        $this->note = null;
    }

    private function send(): void
    {
        $reply = $this->reply ?? [];
        $this->reply = null;

        try {
            $sent = $this->unlock->answer($this->job, $this->replyTo, $reply);
        } finally {
            if (isset($reply['value']) && is_string($reply['value'])) {
                self::wipe($reply['value']);
            }

            unset($reply);
        }

        if ($sent !== true) {
            // stale (another question is out) or not delivered: the current question is shown again
            $this->answered = null;
            $this->shown = null;
            $this->note = 'The answer could not be sent; answer again.';
        }
    }

    private function dropReply(): void
    {
        if (isset($this->reply['value']) && is_string($this->reply['value'])) {
            self::wipe($this->reply['value']);
        }

        $this->reply = null;
    }

    /**
     * The outstanding question, unless it was answered already.
     *
     * @return ?array{id: int, kind: string, text: string, yes: string, no: string}
     */
    private function prompt(): ?array
    {
        $prompt = $this->status['prompt'] ?? null;

        if ($this->state() !== KeyUnlock::RUNNING || ! is_array($prompt) || ! is_int($prompt['id'] ?? null) || $prompt['id'] === $this->answered) {
            return null;
        }

        return [
            'id' => $prompt['id'],
            'kind' => in_array($prompt['kind'] ?? null, ['secret', 'public', 'confirm'], true) ? $prompt['kind'] : 'secret',
            'text' => (string) ($prompt['text'] ?? ''),
            'yes' => is_string($prompt['yes'] ?? null) && $prompt['yes'] !== '' ? $prompt['yes'] : 'Yes',
            'no' => is_string($prompt['no'] ?? null) && $prompt['no'] !== '' ? $prompt['no'] : 'No',
        ];
    }

    /** @param  list<string>  $lines */
    private function scanTries(array $lines): void
    {
        foreach ($lines as $line) {
            if (preg_match('/(\d+) tr(?:y|ies) remaining/', $line, $m)) {
                $this->triesLeft = (int) $m[1];
            }
        }
    }

    private function state(): string
    {
        return (string) ($this->status['state'] ?? KeyUnlock::RUNNING);
    }

    /**
     * The buttons for the state the panel is in (label => Key name).
     *
     * @return array<string, string>
     */
    private function buttonKeys(): array
    {
        if ($this->state() === KeyUnlock::FAILED) {
            return ['Choose' => Key::ENTER, 'Cancel' => Key::ESC];
        }

        $send = $this->reply === null && $this->prompt() !== null ? ['Send' => Key::ENTER] : [];

        return [...$send, 'Cancel' => Key::ESC, 'Use the terminal' => Key::ctrl('t')];
    }

    /**
     * The rows of the panel as [kind, text, style, selected]: kind 'text', 'field' (two rows: the field and its hint or error), 'entry'
     * or 'buttons' (the last row, while the mouse is on).
     *
     * @return list<array{string, string, int, bool}>
     */
    private function content(int $width, int $rows, bool $mouse = false): array
    {
        $body = $this->body($width, $mouse ? $rows - 2 : $rows);

        return $mouse ? [...$body, ['text', '', Style::PLAIN, false], ['buttons', '', Style::PLAIN, false]] : $body;
    }

    /**
     * The rows of content() without the buttons.
     *
     * @return list<array{string, string, int, bool}>
     */
    private function body(int $width, int $rows): array
    {
        if ($this->state() === KeyUnlock::FAILED && $this->failure !== null) {
            $body = self::wrapped($this->failure['message'], $width, Style::RED | Style::BOLD);

            foreach ($this->failure['detail'] as $line) {
                array_push($body, ...self::wrapped($line, $width));
            }

            $body[] = ['text', '', Style::PLAIN, false];

            if (($warning = $this->warning()) !== null) {
                array_push($body, ...self::wrapped($warning, $width, Style::YELLOW | Style::BOLD));
                $body[] = ['text', '', Style::PLAIN, false];
            }

            foreach (array_values($this->entries()) as $i => $label) {
                $body[] = ['entry', $label, Style::PLAIN, $i === $this->choice];
            }

            return $body;
        }

        $body = [];
        $prompt = $this->reply === null ? $this->prompt() : null;

        // while the next PIN is typed (after a failed one, or when the plugin tells and asks again)
        if ($prompt !== null && ($warning = $this->warning()) !== null) {
            $body = self::wrapped($warning, $width, Style::YELLOW | Style::BOLD);
        }

        if ($this->reply !== null) {
            $body[] = ['text', 'Sending…', Style::BOLD, false];
        } elseif ($prompt !== null) {
            array_push($body, ...self::wrapped($prompt['text'] !== '' ? $prompt['text'] : 'The key command asks for an answer.', $width, Style::BOLD));

            if ($prompt['kind'] === 'confirm') {
                $body[] = ['entry', $prompt['yes'], Style::PLAIN, $this->choice === 0];
                $body[] = ['entry', $prompt['no'], Style::PLAIN, $this->choice === 1];
            } else {
                $body[] = ['field', '', Style::PLAIN, false];
                $body[] = ['text', '', Style::PLAIN, false];
            }

            if ($this->note !== null) {
                $body[] = ['text', $this->note, Style::RED, false];
            }

            $body[] = ['text', 'The time limit is paused while the question waits.', Style::DIM, false];
        } elseif (($this->status['status'] ?? null) === 'waiting-device') {
            $body[] = ['text', 'Touch your YubiKey…', Style::YELLOW | Style::BOLD, false];
            $body[] = ['text', 'The key command is waiting for the device.', Style::DIM, false];
        } else {
            $body[] = ['text', 'Waiting for the key command… '.$this->clock(), Style::PLAIN, false];

            if (! $this->sawPrompt && $this->log === [] && (int) ($this->status['elapsed'] ?? 0) >= self::QUIET_SECONDS) {
                array_push($body, ...self::wrapped('Nothing asked here? If a prompt waits elsewhere, press Ctrl+T to answer it in the terminal.', $width, Style::DIM));
            }
        }

        // the log goes on top, as many of its last lines as fit
        $room = min(self::LOG_LINES, $rows - count($body) - 1);

        if ($room < 1 || $this->log === []) {
            return $body;
        }

        $log = [];

        foreach (array_slice($this->log, -$room) as $line) {
            $log[] = ['text', $line, Style::DIM, false];
        }

        return [...$log, ['text', '', Style::PLAIN, false], ...$body];
    }

    /**
     * @return list<array{string, string, int, bool}> $line cleaned and wrapped to $width columns, as text rows
     */
    private static function wrapped(string $line, int $width, int $style = Style::PLAIN): array
    {
        $rows = [];

        foreach (explode("\n", wordwrap(OutputSafe::clean($line, '?', false), $width, "\n", true)) as $part) {
            $rows[] = ['text', $part, $style, false];
        }

        return $rows;
    }

    private function warning(): ?string
    {
        return match (true) {
            $this->locked => 'The PIN is locked. Unblock the device (PUK) before trying again.',
            $this->triesLeft === null => null,
            $this->triesLeft <= 1 => sprintf('Warning: %d PIN %s left. Another wrong PIN will block the device.', $this->triesLeft, $this->triesLeft === 1 ? 'try' : 'tries'),
            default => $this->triesLeft.' PIN tries remaining.',
        };
    }

    private function clock(): string
    {
        $elapsed = (int) ($this->status['elapsed'] ?? 0);
        $timeout = (int) ($this->status['timeout'] ?? 0);

        return $timeout > 0 ? sprintf('(%d s of %d s)', $elapsed, $timeout) : sprintf('(%d s, no time limit)', $elapsed);
    }

    private static function wipe(?string &$text): void
    {
        if ($text !== null && $text !== '' && function_exists('sodium_memzero')) {
            sodium_memzero($text);
        }
    }
}
