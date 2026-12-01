<?php

declare(strict_types=1);

use Tests\Tui\Browser;
use Tests\Tui\Pty;
use Tests\Tui\Sgr;
use Tests\Tui\TuiVault;

/*
 * The matrix browser (tests/Fixtures/pty/browse.php: Screen + MatrixView on PosixTty) in a real pseudo-terminal; around.sh
 * measures `stty -g` before and after it from outside PHP.
 */

beforeEach(function (): void {
    if (($reason = Pty::unavailable()) !== null) {
        $this->markTestSkipped($reason);
    }
});

afterEach(fn () => TuiVault::cleanup());

it('browses a vault in a real terminal, follows a resize and quits with the terminal restored', function (): void {
    $dir = TuiVault::sample();
    $out = tempnam(sys_get_temp_dir(), 'pty-');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/pty';
    $pty = Pty::start(['sh', $fixtures.'/around.sh', $out, PHP_BINARY, $fixtures.'/browse.php', $dir], 100, 24);

    try {
        // the cursor row's name is drawn bold and underlined
        $selected = "\e[0;1;4mAPP_DEBUG";
        $pty->waitFor('MAIL_HOST');
        $pty->send("\e[B");
        $pty->waitFor($selected);
        // a new size repaints the whole screen, with the same row selected
        $pty->resize(60, 16);
        $pty->waitFor("\e[2J");
        $pty->waitFor($selected);
        $pty->send('q');

        expect($pty->wait(20))->toBe(0)
            ->and($pty->output())->toContain('Bye.')->and($pty->output())->not->toContain(TuiVault::SECRET)
            ->and($pty->mouseEnabled())->toBeFalse()->and($pty->mouseLeftOff())->toBeTrue()
            ->and(trim((string) file_get_contents($out.'.code')))->toBe('0')
            ->and(trim((string) file_get_contents($out.'.after')))->toBe(trim((string) file_get_contents($out.'.before')));
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
});

it('selects a cell clicked with the mouse in a real terminal and leaves mouse reporting off', function (): void {
    $dir = TuiVault::sample();
    // where the cell is: the same screen drawn in-process at the same size
    $local = Browser::open($dir, 100, 24, mouse: true);
    $local->run();
    $x = Sgr::find($local->tty->screen(), '│ staging ')[0] + 3;
    $y = Sgr::find($local->tty->screen(), 'MAIL_HOST ')[1];
    $out = tempnam(sys_get_temp_dir(), 'pty-');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/pty';
    $pty = Pty::start(['sh', $fixtures.'/around.sh', $out, PHP_BINARY, $fixtures.'/browse.php', $dir, '--mouse'], 100, 24);

    try {
        $pty->waitFor("\e[?1000h\e[?1006h");
        $pty->waitFor('MAIL_PORT');
        $pty->send(Sgr::click($x, $y));
        // the row name of the cursor is drawn bold and underlined; the info line names the column (frames skip blanks: single words)
        $pty->waitFor("\e[0;1;4mMAIL_HOST");
        $pty->waitFor('staging:');
        // the wheel moves the cursor (three rows, stopping at the last one)
        $pty->send(Sgr::wheel('down', 30, 5));
        $pty->waitFor("\e[0;1;4mMAIL_PORT");
        $pty->send('q');

        expect($pty->wait(20))->toBe(0)
            ->and($pty->mouseLeftOff())->toBeTrue()
            ->and(trim((string) file_get_contents($out.'.after')))->toBe(trim((string) file_get_contents($out.'.before')));
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
});

it('quits on a real click on the footer button "q quit" with the terminal restored', function (): void {
    $dir = TuiVault::sample();
    // where the button is: the same screen drawn in-process at the same size
    $local = Browser::open($dir, 100, 24, mouse: true);
    $local->run();
    [$x, $y] = Sgr::find($local->tty->screen(), 'q quit');
    $out = tempnam(sys_get_temp_dir(), 'pty-');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/pty';
    $pty = Pty::start(['sh', $fixtures.'/around.sh', $out, PHP_BINARY, $fixtures.'/browse.php', $dir, '--mouse'], 100, 24);

    try {
        $pty->waitFor("\e[?1000h\e[?1006h");
        $pty->waitFor('MAIL_PORT');
        $pty->waitFor('quit');
        $pty->send(Sgr::click($x + 2, $y));

        expect($pty->wait(20))->toBe(0)
            ->and($pty->output())->toContain('Bye.')
            ->and($pty->mouseLeftOff())->toBeTrue()
            ->and(trim((string) file_get_contents($out.'.code')))->toBe('0')
            ->and(trim((string) file_get_contents($out.'.after')))->toBe(trim((string) file_get_contents($out.'.before')));
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
});
