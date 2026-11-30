<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * Turns raw terminal bytes into keys. Input arrives in arbitrary chunks, so an incomplete escape sequence, UTF-8 character or bracketed
 * paste waits for the next feed(). A lone ESC is ambiguous (the Esc key or the start of a sequence): the caller calls flush() after a
 * short read timeout (~40 ms) to make it the Esc key. Unknown sequences are swallowed whole and invalid UTF-8 bytes dropped, so neither
 * ever turns into typed characters.
 *
 * Mouse reports: SGR (ESC [ < b ; x ; y M for a press, m for a release) become Key::MOUSE keys, whatever mode the terminal is in (the
 * Screen ignores them while the mouse is off); a malformed one, motion reports and legacy X10 reports (ESC [ M plus three raw bytes)
 * are swallowed whole. A report (or any CSI) cut short by a flush() is dropped too and its tail, arriving later, is swallowed
 * (discarding, skipping), so a report split by a slow link never types "2;5M".
 *
 * @internal
 */
final class KeyDecoder
{
    private const string PASTE_END = "\e[201~";

    /** The most a bracketed paste keeps; the rest is dropped (the end marker still ends it). */
    private const int MAX_PASTE = 1_048_576;

    /** Idle flush() calls (~40 ms apart, see Screen) after which an open paste is taken as complete: about a second of silence. */
    private const int PASTE_IDLE_FLUSHES = 25;

    /** Longest CSI accepted before the bytes are thrown away as garbage. */
    private const int MAX_SEQUENCE = 32;

    /** Most parameter bytes swallowed after an over-long CSI, however slowly they arrive; a cut-short one has at most MAX_SEQUENCE left. */
    private const int MAX_DISCARD = 1024;

    /** One valid UTF-8 character (no overlongs, surrogates or code points above U+10FFFF), without delimiters. */
    private const string UTF8 = '(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})';

    private const array CSI_FINALS = ['A' => Key::UP, 'B' => Key::DOWN, 'C' => Key::RIGHT, 'D' => Key::LEFT, 'H' => Key::HOME, 'F' => Key::END, 'Z' => Key::SHIFT_TAB];

    private const array SS3_FINALS = ['A' => Key::UP, 'B' => Key::DOWN, 'C' => Key::RIGHT, 'D' => Key::LEFT, 'H' => Key::HOME, 'F' => Key::END];

    private const array TILDE = [1 => Key::HOME, 7 => Key::HOME, 4 => Key::END, 8 => Key::END, 3 => Key::DELETE, 5 => Key::PAGE_UP, 6 => Key::PAGE_DOWN];

    private string $buffer = '';

    /** The pasted text so far while inside ESC[200~ ... ESC[201~, null outside a paste. */
    private ?string $paste = null;

    /** A CSI was cut off (over-long, or incomplete at flush()): its remaining parameter bytes and its final byte are dropped as they arrive. */
    private bool $discarding = false;

    /** Parameter bytes $discarding may still drop before it ends by itself, so typed text is not swallowed for ever. */
    private int $discardLeft = 0;

    /** Raw bytes still to drop: the rest of an X10 mouse report that flush() cut short. */
    private int $skip = 0;

    /** flush() calls since the last feed() while a paste is open. */
    private int $idleFlushes = 0;

    /** @return list<Key> */
    public function feed(string $bytes): array
    {
        $this->buffer .= $bytes;
        $this->idleFlushes = 0;

        return $this->decode(false);
    }

    /** Whether bytes are held back waiting for the rest of a sequence (a lone ESC included): a key may still come out of them. */
    public function pending(): bool
    {
        return $this->buffer !== '';
    }

    /** Whether a bracketed paste is open: the caller keeps calling flush() while it waits, so silence can end it. */
    public function pasting(): bool
    {
        return $this->paste !== null;
    }

    /**
     * Resolves what is pending after a read timeout: a lone ESC becomes the Esc key, other incomplete input is dropped; a paste keeps
     * waiting, but not for ever: a real paste arrives in one burst, so about a second of silence (PASTE_IDLE_FLUSHES calls without a
     * feed() between them) means the end marker is not coming (a terminal that ignores ?2004h, a clipboard holding the start marker),
     * and what was collected is delivered as the paste.
     *
     * @return list<Key>
     */
    public function flush(): array
    {
        if ($this->paste !== null && ++$this->idleFlushes >= self::PASTE_IDLE_FLUSHES) {
            $text = self::pasted($this->paste);
            $this->paste = null;
            $this->buffer = '';
            $this->idleFlushes = 0;

            return $text === '' ? [] : [new Key(Key::PASTE, $text)];
        }

        return $this->decode(true);
    }

    /** @return list<Key> */
    private function decode(bool $final): array
    {
        $keys = [];

        while (true) {
            if ($this->paste !== null) {
                if (! $this->collectPaste()) {
                    break;
                }

                if ($this->paste !== '') {
                    $keys[] = new Key(Key::PASTE, $this->paste);
                }
                $this->paste = null;

                continue;
            }

            if ($this->buffer === '') {
                break;
            }

            [$consumed, $key] = $this->next($final);

            if ($consumed === 0) {
                break;
            }

            $this->buffer = substr($this->buffer, $consumed);

            if ($key !== null) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /** Moves buffered bytes into the paste; true once the end marker was found. */
    private function collectPaste(): bool
    {
        $end = strpos($this->buffer, self::PASTE_END);

        if ($end === false) {
            // keep a possible start of the end marker in the buffer for the next feed
            $keep = 0;

            for ($k = min(strlen(self::PASTE_END) - 1, strlen($this->buffer)); $k > 0; $k--) {
                if (str_ends_with($this->buffer, substr(self::PASTE_END, 0, $k))) {
                    $keep = $k;

                    break;
                }
            }

            $this->paste .= substr($this->buffer, 0, min(strlen($this->buffer) - $keep, max(0, self::MAX_PASTE - strlen($this->paste))));
            $this->buffer = substr($this->buffer, strlen($this->buffer) - $keep);

            return false;
        }

        $this->paste = self::pasted($this->paste.substr($this->buffer, 0, min($end, max(0, self::MAX_PASTE - strlen($this->paste)))));
        $this->buffer = substr($this->buffer, $end + strlen(self::PASTE_END));

        return true;
    }

    /** @return array{0: int, 1: ?Key} bytes consumed (0: incomplete, wait for more) and the key, if any */
    private function next(bool $final): array
    {
        $b = $this->buffer;
        $c = ord($b[0]);

        if ($this->skip > 0) {
            $this->skip--;

            return [1, null];
        }

        if ($this->discarding) {
            $this->discarding = $c >= 0x20 && $c < 0x40 && --$this->discardLeft > 0;

            if ($c >= 0x20 && $c <= 0x7E) {
                return [1, null];
            }
        }

        return match (true) {
            $c === 0x1B => $this->escape($final),
            $c === 0x7F, $c === 0x08 => [1, new Key(Key::BACKSPACE)],
            $c === 0x0D, $c === 0x0A => [1, new Key(Key::ENTER)],
            $c === 0x09 => [1, new Key(Key::TAB)],
            $c >= 0x01 && $c <= 0x1A => [1, new Key(Key::ctrl(chr(0x60 + $c)))],
            $c < 0x20 => [1, null],
            $c < 0x80 => [1, new Key(Key::CHAR, $b[0])],
            default => $this->utf8($final),
        };
    }

    /** @return array{0: int, 1: ?Key} */
    private function utf8(bool $final): array
    {
        return $this->utf8At($this->buffer, $final);
    }

    /** @return array{0: int, 1: ?Key} */
    private function utf8At(string $b, bool $final): array
    {
        $c = ord($b[0]);
        $length = match (true) {
            $c >= 0xC2 && $c <= 0xDF => 2,
            $c >= 0xE0 && $c <= 0xEF => 3,
            $c >= 0xF0 && $c <= 0xF4 => 4,
            default => 0,
        };

        if ($length === 0) {
            return [1, null];
        }

        if (strlen($b) < $length) {
            for ($i = 1, $n = strlen($b); $i < $n; $i++) {
                if ((ord($b[$i]) & 0xC0) !== 0x80) {
                    return [1, null];
                }
            }

            return $final ? [strlen($b), null] : [0, null];
        }

        $char = substr($b, 0, $length);

        // an invalid sequence loses its lead byte; the continuation bytes after it are dropped one by one
        return preg_match('/\A'.self::UTF8.'\z/', $char) === 1 ? [$length, new Key(Key::CHAR, $char)] : [1, null];
    }

    /** @return array{0: int, 1: ?Key} */
    private function escape(bool $final): array
    {
        $b = $this->buffer;
        $n = strlen($b);

        if ($n === 1) {
            return $final ? [1, new Key(Key::ESC)] : [0, null];
        }

        $second = ord($b[1]);

        if ($b[1] === '[') {
            return $this->csi($final);
        }

        if ($b[1] === 'O') {
            if ($n < 3) {
                return $final ? [$n, null] : [0, null];
            }

            if (ord($b[2]) < 0x20) {
                return [2, null];
            }

            $name = self::SS3_FINALS[$b[2]] ?? null;

            return [3, $name === null ? null : new Key($name)];
        }

        if ($second >= 0x20 && $second < 0x7F) {
            // Alt plus a character: not a key the editor knows, and never two keys (Esc would go back)
            return [2, null];
        }

        if ($second >= 0x80) {
            // Alt plus a non-ASCII character: the whole character goes with the ESC, even when it arrives in pieces
            [$used] = $this->utf8At(substr($b, 1), $final);

            return $used === 0 ? [0, null] : [1 + $used, null];
        }

        // Esc followed by a control byte or another ESC: the Esc key, then that byte on its own
        return [1, new Key(Key::ESC)];
    }

    /** @return array{0: int, 1: ?Key} */
    private function csi(bool $final): array
    {
        $b = $this->buffer;
        $n = strlen($b);

        // legacy X10 mouse report: ESC [ M and three raw bytes (any value, 0x80 and up included) that must not become typed characters
        if ($n > 2 && $b[2] === 'M') {
            if ($n < 6) {
                if ($final) {
                    $this->skip = 6 - $n;
                }

                return $final ? [$n, null] : [0, null];
            }

            return [6, null];
        }

        // Linux console function keys: ESC [ [ A..E; the second "[" is not a final byte, the letter after it belongs to the sequence
        if ($n > 2 && $b[2] === '[') {
            if ($n === 3) {
                if ($final) {
                    $this->discarding = true;
                    $this->discardLeft = self::MAX_SEQUENCE;
                }

                return $final ? [3, null] : [0, null];
            }

            return [ord($b[3]) >= 0x20 && ord($b[3]) < 0x7F ? 4 : 3, null];
        }

        for ($i = 2; $i < $n; $i++) {
            $o = ord($b[$i]);

            if ($o >= 0x40 && $o <= 0x7E) {
                return $this->csiKey(substr($b, 2, $i - 2), $b[$i], $i + 1);
            }

            if ($i >= self::MAX_SEQUENCE) {
                // too long to be a key or a mouse report: swallowed through its final byte, however it arrives
                $this->discarding = true;
                $this->discardLeft = self::MAX_DISCARD;

                return [$i, null];
            }

            if ($o < 0x20 || $o > 0x7E) {
                // broken sequence: swallow what came so far, the offending byte is decoded on its own
                return [$i, null];
            }
        }

        // cut short by flush(): the tail is still on its way. A bare "ESC [" stays as it was (Alt+[ is a key someone types by hand,
        // and swallowing the next typed character for it would be worse than the rare split right after the bracket)
        if ($final && $n > 2) {
            $this->discarding = true;
            $this->discardLeft = self::MAX_SEQUENCE;
        }

        return $final ? [$n, null] : [0, null];
    }

    /** @return array{0: int, 1: ?Key} */
    private function csiKey(string $params, string $final, int $consumed): array
    {
        if ($params !== '' && $params[0] === '<' && ($final === 'M' || $final === 'm')) {
            return [$consumed, self::mouse(substr($params, 1), $final === 'M')];
        }

        if ($params !== '' && strpbrk($params[0], '?<>=') !== false) {
            return [$consumed, null];
        }

        if ($final === '~') {
            $first = (int) explode(';', $params)[0];

            if ($first === 200) {
                $this->paste = '';

                return [$consumed, null];
            }

            $name = self::TILDE[$first] ?? null;
        } else {
            $name = self::CSI_FINALS[$final] ?? null;
        }

        return [$consumed, $name === null ? null : new Key($name)];
    }

    /** An SGR mouse report "b;x;y" (x and y 1-based); null for a malformed one, a motion report or a wheel "release". */
    private static function mouse(string $params, bool $press): ?Key
    {
        if (preg_match('/\A(\d{1,3});(\d{1,5});(\d{1,5})\z/', $params, $m) !== 1) {
            return null;
        }

        [$code, $x, $y] = [(int) $m[1], (int) $m[2] - 1, (int) $m[3] - 1];

        if ($x < 0 || $y < 0 || $code > 255 || ($code & 32) !== 0) {
            return null;
        }

        $modifiers = $code & (Mouse::SHIFT | Mouse::ALT | Mouse::CTRL);
        $low = $code & 3;

        if (($code & 192) === 64) {
            if (! $press) {
                return null;
            }

            $kind = [Mouse::WHEEL_UP, Mouse::WHEEL_DOWN, Mouse::WHEEL_LEFT, Mouse::WHEEL_RIGHT][$low];

            return new Key(Key::MOUSE, '', new Mouse($kind, $x, $y, -1, $modifiers));
        }

        $button = ($code & 128) !== 0 ? 8 + $low : $low;

        return new Key(Key::MOUSE, '', new Mouse($press ? Mouse::PRESS : Mouse::RELEASE, $x, $y, $button, $modifiers));
    }

    /** Pasted text: valid UTF-8 only, line breaks as "\n" (terminals send "\r"). */
    private static function pasted(string $text): string
    {
        preg_match_all('/'.self::UTF8.'/', $text, $matches);

        return str_replace(["\r\n", "\r"], "\n", implode('', $matches[0]));
    }
}
