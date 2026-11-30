<?php

declare(strict_types=1);

namespace App\Tui;

/**
 * The terminal as the full-screen UI sees it. PosixTty is the real one; tests use Tests\Tui\FakeTty.
 *
 * @internal
 */
interface Tty
{
    /** Saves the terminal settings, enters the TUI mode (no echo, no line editing, no signals from keys) and the alternate screen. */
    public function start(): void;

    /** Leaves the alternate screen and restores the settings saved by start(); safe to call twice. */
    public function stop(): void;

    /**
     * Runs $fn on the normal screen with the terminal as it was before start() (a child process may prompt on /dev/tty), then
     * restores the TUI mode, throws away keys typed meanwhile and repaints everything on the next draw().
     * While suspended, Ctrl+C calls $onInterrupt (when signals are available) instead of ending PHP.
     *
     * @template T
     *
     * @param  \Closure(): T  $fn
     * @param  ?\Closure(): void  $onInterrupt
     * @return T
     */
    public function suspend(\Closure $fn, ?\Closure $onInterrupt = null): mixed;

    /** @return array{0: int, 1: int} [columns, rows]; [80, 24] when unknown */
    public function size(): array;

    /**
     * Raw input bytes, or null when nothing arrived within $timeout seconds, a signal interrupted the wait or the input is closed.
     * An external SIGINT in the TUI mode arrives as "\x03", like Ctrl+C typed on the keyboard.
     */
    public function read(float $timeout): ?string;

    /** Writes what changed since the previous draw(). */
    public function draw(Frame $frame): void;

    /** Forgets the previous frame: the next draw() repaints everything (and no revealed value lingers in the diff buffer). */
    public function invalidate(): void;

    /** Plain output on the normal screen: inside suspend() or after stop(). */
    public function print(string $text): void;

    /** The input is gone (end of file, a failed write) or SIGTERM / SIGHUP arrived: the UI should exit. */
    public function closed(): bool;
}
