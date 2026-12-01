<?php

declare(strict_types=1);

use Tests\Tui\Pty;
use Tests\Tui\TuiVault;

/*
 * The PIN asked inside the editor on a real pseudo-terminal (tests/Fixtures/pty/unlock.php): the staging key is only in an age
 * envelope, read by the real `age` binary through the editor's prompt broker with an independent test plugin
 * (tests/Fixtures/age/age-plugin-test.php, PIN 123456). around.sh measures `stty -g` from outside PHP before and after.
 */

beforeEach(function (): void {
    if (($reason = Pty::unavailable()) !== null) {
        $this->markTestSkipped($reason);
    }

    if (trim((string) shell_exec('command -v age 2>/dev/null')) === '') {
        $this->markTestSkipped('the age binary is not installed (https://github.com/FiloSottile/age); the unlock panel is tested with a fake age in tests/Unit/Tui/UnlockPanelTest.php');
    }
});

it('asks the PIN of the age envelope in the editor\'s masked field, shows the secret, hides it and restores the terminal', function (): void {
    $out = (string) tempnam(sys_get_temp_dir(), 'pty-');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/pty';
    $pty = Pty::start(['sh', $fixtures.'/around.sh', $out, PHP_BINARY, $fixtures.'/unlock.php'], 100, 24);

    try {
        // markers are single words: a frame repositions the cursor at every blank
        $pty->waitFor('API_TOKEN', 20);
        $pty->send('jjjj'); // APP_NAME, APP_DEBUG, EMPTY, LONG, API_TOKEN
        $pty->waitFor('API_TOKEN');
        $pty->send('ll'); // default, production, staging
        $pty->waitFor('staging:');
        $pty->send("\r");
        $pty->waitFor('Reveal');
        // one key repeated in one read moves; Enter comes in a read of its own once the counter shows Reveal (the fourth entry)
        $pty->send("\e[B\e[B\e[B");
        $pty->waitFor(' 4/');
        $pty->send("\r");
        $pty->waitFor('Unlocking');
        $prompt = $pty->waitFor('PIN', 20); // "Enter the test PIN" from the plugin, through age and the broker
        $pty->send('123456'); // a text field takes the burst
        $pty->waitFor('•'); // one mask per character, each positioned on its own (non-ASCII glyphs are)
        $pty->send("\r");
        $pty->waitFor(TuiVault::SECRET, 20);
        $pty->send("\r");
        $pty->waitFor('hidden');
        $pty->send('q');
        $code = $pty->wait(20);
        $output = $pty->output();

        expect($code)->toBe(0)
            ->and($prompt)->not->toContain('Resolving') // no hand-over: the hint of the normal screen never shows
            ->and($output)->toContain('Bye.')
            ->and($output)->not->toContain('123456')
            ->and(substr_count($output, TuiVault::SECRET))->toBe(1)
            ->and(trim((string) file_get_contents($out.'.code')))->toBe('0')
            ->and(trim((string) file_get_contents($out.'.after')))->toBe(trim((string) file_get_contents($out.'.before')));
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
});

it('keeps the raw stderr of age off the terminal while the panel is open, and shows it cleaned in the panel', function (): void {
    $out = (string) tempnam(sys_get_temp_dir(), 'pty-');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/pty';
    $pty = Pty::start(['sh', $fixtures.'/around.sh', $out, PHP_BINARY, $fixtures.'/unlock.php'], 100, 24);

    try {
        $pty->waitFor('API_TOKEN', 20);
        $pty->send('jjjj');
        $pty->waitFor('API_TOKEN');
        $pty->send('ll');
        $pty->waitFor('staging:');
        $pty->send("\r");
        $pty->waitFor('Reveal');

        // one key repeated in one read moves; Enter comes in a read of its own once the counter shows Reveal (the fourth entry)
        $pty->send("\e[B\e[B\e[B");
        $pty->waitFor(' 4/');
        $pty->send("\r");
        $pty->waitFor('Unlocking');
        $pty->waitFor('PIN', 20);
        $pty->send('000000'); // a wrong PIN: age fails and writes its error report to stderr
        $pty->waitFor('•');
        $pty->send("\r");
        $pty->waitFor('Retry', 20);
        $pty->send("\r"); // Back
        $pty->waitFor('quit'); // the footer of the matrix again
        $pty->send('q');
        $code = $pty->wait(20);
        $output = $pty->output();

        // a frame puts a cursor movement at every blank, so a sentence with its blanks is only there when age's stderr was copied raw
        expect($code)->toBe(0)
            ->and($output)->toContain('unexpected')
            ->and($output)->not->toContain('age: report unexpected');
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
});
