<?php

declare(strict_types=1);

use Tests\Tui\Pty;
use Tests\Tui\TuiVault;

/*
 * The editor (tests/Fixtures/pty/edit.php: TuiEditor on PosixTty) in a real pseudo-terminal: change a value, save it for real, quit,
 * with the terminal settings measured before and after from outside PHP (around.sh).
 */

beforeEach(function (): void {
    if (($reason = Pty::unavailable()) !== null) {
        $this->markTestSkipped($reason);
    }
});

afterEach(fn () => TuiVault::cleanup());

it('edits and saves a value in a real terminal and quits with the terminal restored', function (): void {
    $dir = TuiVault::seed();
    $out = tempnam(sys_get_temp_dir(), 'pty-');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/pty';
    $pty = Pty::start(['sh', $fixtures.'/around.sh', $out, PHP_BINARY, $fixtures.'/edit.php', $dir], 100, 24);
    $step = static function (string $bytes, string $marker) use ($pty): void {
        $pty->send($bytes);
        $pty->waitFor($marker);
    };

    try {
        // markers are single words: a frame repositions the cursor at every blank, so words do not follow each other in the output
        $pty->waitFor('MAIL_HOST');
        $step('j', 'MAIL_HOST'); // the second variable
        $step('l', 'staging:'); // the info line under the grid names the cursor cell
        $step("\r", 'Change');
        $step("\r", 'Value');
        $step("\x15smtp.pty.test\r", 'smtp.pty.test');
        $step('s', 'Review');
        $step("\r", 'Save');
        // one key per write outside a field: a read that mixes Down and Enter is dropped (the counter of the question shows Yes)
        $step("\e[B", '2/2');
        $step("\r", 'Saved:');
        $pty->send('q');

        expect($pty->wait(20))->toBe(0)
            ->and($pty->output())->toContain('Bye.')->and($pty->output())->not->toContain(TuiVault::SEED_SECRET)
            ->and((string) file_get_contents($dir.'/staging.env'))->toContain('MAIL_HOST=smtp.pty.test')
            ->and($pty->mouseLeftOff())->toBeTrue()
            ->and(trim((string) file_get_contents($out.'.code')))->toBe('0')
            ->and(trim((string) file_get_contents($out.'.after')))->toBe(trim((string) file_get_contents($out.'.before')));
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
});
