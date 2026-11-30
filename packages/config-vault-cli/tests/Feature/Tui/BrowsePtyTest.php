<?php

declare(strict_types=1);

use Tests\Tui\Pty;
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
            ->and(trim((string) file_get_contents($out.'.code')))->toBe('0')
            ->and(trim((string) file_get_contents($out.'.after')))->toBe(trim((string) file_get_contents($out.'.before')));
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
});
