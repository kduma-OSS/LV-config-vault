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

    /**
     * Mouse reporting (SGR: clicks and the wheel, no motion) on or off. Kept across suspend() (off while suspended, back on after)
     * and may be called before start(); leaving the TUI mode always turns it off in the terminal.
     */
    public function mouse(bool $on): void;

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

    /** Whether Ctrl+C inside suspend() reaches $onInterrupt; false: it ends PHP (no pcntl), so the UI and its queue are gone. */
    public function interruptible(): bool;

    /**
     * Inside suspend(): puts the terminal settings saved by start() back right away (a killed child can leave echo off), instead
     * of only when suspend() returns. Does nothing elsewhere.
     */
    public function cooked(): void;

    /**
     * Inside suspend(): waits until a line is entered on the normal screen ("Press Enter to ..."). Lines typed before the call are
     * thrown away before the optional prompt is printed. Returns as well when the input is closed (closed() turns true) or Ctrl+C arrives (with interruptible()).
     */
    public function readLine(?string $prompt = null): void;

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
