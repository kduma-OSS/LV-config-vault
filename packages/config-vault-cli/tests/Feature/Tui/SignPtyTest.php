<?php

declare(strict_types=1);

use Tests\Tui\Pty;

/*
 * Signing in a real pseudo-terminal (tests/Fixtures/pty/sign.php: TuiEditor + SignAction + KeyAccess on PosixTty). The signing key
 * comes only from a key command (tests/Fixtures/pty/pin.php) that asks for the PIN 1234 on /dev/tty, so the editor has to hand the
 * terminal over and take it back. around.sh measures `stty -g` from outside PHP before and after.
 */

beforeEach(function (): void {
    if (($reason = Pty::unavailable()) !== null) {
        $this->markTestSkipped($reason);
    }
});

it('offers to sign after a save, asks the PIN on the normal screen, signs and leaves the terminal as it was', function (array $env): void {
    $out = (string) tempnam(sys_get_temp_dir(), 'pty-');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/pty';
    $pty = Pty::start(['sh', $fixtures.'/around.sh', $out, PHP_BINARY, $fixtures.'/sign.php'], 100, 24, $env);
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
        $step("\e[B", '2/2'); // one key per write outside a field
        $step("\r", 'Sign'); // "staging is now unsigned. Sign now? [Y/n]", Yes is the default
        $pty->send("\r");
        $pty->waitFor('Unlocking');
        $pty->waitFor('PIN:');
        $before = $pty->output();
        $pty->send("1234\r");
        $pty->waitFor('Signed'); // pin.php exits 3 unless it found the terminal in its normal mode
        $pty->send('q');

        $code = $pty->wait(20);
        $output = $pty->output();
        expect($code)->toBe(0)
            ->and($before)->toContain('Unlocking the signing key… the terminal or YubiKey may ask for a PIN or touch.')
            ->and($output)->toContain('Signed')->and($output)->toContain('vault/staging.sig')
            ->and($output)->toContain("SIGSTATE: valid\r\n")
            ->and($output)->toContain('Bye.')
            ->and(preg_match('/PIN: ([^\r\n]*)[\r\n]/', $output, $typed))->toBe(1)
            ->and($typed[1])->toBe('')
            ->and($pty->mouseLeftOff())->toBeTrue()
            ->and(trim((string) file_get_contents($out.'.code')))->toBe('0')
            ->and(trim((string) file_get_contents($out.'.after')))->toBe(trim((string) file_get_contents($out.'.before')));
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
})->with([
    'with pcntl' => [[]],
    'without pcntl' => [['PTY_NO_PCNTL' => '1']],
]);
