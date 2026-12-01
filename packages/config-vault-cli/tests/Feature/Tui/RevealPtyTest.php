<?php

declare(strict_types=1);

use Tests\Tui\Pty;
use Tests\Tui\TuiVault;

/*
 * Revealing a secret in a real pseudo-terminal (tests/Fixtures/pty/reveal.php: TuiEditor + SecretReveal on PosixTty). The staging key
 * comes only from a key command (tests/Fixtures/pty/pin.php) that asks for the PIN 1234 on /dev/tty, so the editor has to hand the
 * terminal over and take it back. around.sh measures `stty -g` from outside PHP before and after.
 */

beforeEach(function (): void {
    if (($reason = Pty::unavailable()) !== null) {
        $this->markTestSkipped($reason);
    }
});

/**
 * Starts the fixture and opens the reveal of API_TOKEN in staging; returns when the key command asks for the PIN.
 *
 * @param  array<string, string>  $env
 * @return array{0: Pty, 1: string} the pty and the around.sh output prefix
 */
function revealPty(array $env = []): array
{
    $out = (string) tempnam(sys_get_temp_dir(), 'pty-');
    $fixtures = dirname(__DIR__, 2).'/Fixtures/pty';
    $pty = Pty::start(['sh', $fixtures.'/around.sh', $out, PHP_BINARY, $fixtures.'/reveal.php'], 100, 24, $env);

    // markers are single words: a frame repositions the cursor at every blank, so words do not follow each other in the output
    $pty->waitFor('API_TOKEN');
    $pty->send('jjjj'); // APP_NAME, APP_DEBUG, EMPTY, LONG, API_TOKEN
    $pty->waitFor('API_TOKEN');
    $pty->send('ll'); // default, production, staging
    $pty->waitFor('staging:'); // the info line under the grid names the cursor cell
    $pty->send("\r");
    $pty->waitFor('Reveal');
    $pty->send("\e[B\e[B\e[B"); // Set a plain value, Replace the secret, Remove from this layer, Reveal the secret
    $pty->waitFor(' 4/'); // the counter of the panel: Enter must come in a read of its own
    $pty->send("\r");
    $pty->waitFor('Resolving');
    $pty->waitFor('PIN:');

    return [$pty, $out];
}

/** Quits from the matrix and checks the exit code and the terminal settings around the run. */
function revealPtyQuit(Pty $pty, string $out): string
{
    try {
        $pty->send('q');
        $code = $pty->wait(20);
        $output = $pty->output();

        expect($code)->toBe(0)
            ->and($output)->toContain('Bye.')
            ->and($pty->mouseLeftOff())->toBeTrue()
            ->and(trim((string) file_get_contents($out.'.code')))->toBe('0')
            ->and(trim((string) file_get_contents($out.'.after')))->toBe(trim((string) file_get_contents($out.'.before')));

        return $output;
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
}

it('hands the terminal to a key command that asks for a PIN, then shows the secret and hides it again', function (array $env, string $abort): void {
    [$pty, $out] = revealPty($env);
    $before = $pty->output();
    $pty->send("1234\r");
    $pty->waitFor(TuiVault::SECRET); // pin.php exits 3 unless it found the terminal in its normal mode
    $pty->send("\r");
    $pty->waitFor('hidden');
    $output = revealPtyQuit($pty, $out);

    expect($before)->toContain('Resolving the private key for staging… the terminal or YubiKey may ask for a PIN or touch.')
        ->and($before)->toContain('This can take up to 2 minutes'.$abort)
        ->and(preg_match('/PIN: ([^\r\n]*)[\r\n]/', $output, $typed))->toBe(1)
        ->and($typed[1])->toBe('') // the key command reads the PIN without echo, as age does: nothing typed shows up after the prompt
        ->and(substr_count($output, TuiVault::SECRET))->toBe(1);
})->with([
    'with pcntl' => [[], '; press Ctrl+C to cancel.'],
    'without pcntl' => [['PTY_NO_PCNTL' => '1'], '. Ctrl+C closes the editor and discards the pending changes.'],
]);

it('keeps a wrong-PIN failure on the normal screen until Enter, then goes back to the editor', function (array $env): void {
    [$pty, $out] = revealPty($env);
    $pty->send("0000\r");
    $pty->waitFor('wrong'); // the key command's own stderr, readable on the normal screen
    $failure = $pty->waitFor('Press');
    $pty->send("\r");
    $pty->waitFor('Retry');
    $pty->send("\r"); // Back is the default
    $pty->waitFor('failed');
    $output = revealPtyQuit($pty, $out);

    expect($failure)->toContain("pin.php: wrong PIN\r\n")
        ->and($failure)->toContain('Vault: VAULT_DECRYPTION_KEY_COMMAND_STAGING for environment "staging" failed (exit code 1).')
        ->and($output)->toContain('Press Enter to return to the editor.')
        ->and($output)->not->toContain(TuiVault::SECRET);
})->with([
    'with pcntl' => [[]],
    'without pcntl' => [['PTY_NO_PCNTL' => '1']],
]);

it('reports a key command that runs into its time limit', function (): void {
    [$pty, $out] = revealPty(['PTY_TIMEOUT' => '2']);
    $failure = $pty->waitFor('Press', 15);
    $pty->send("\r");
    $pty->waitFor('Retry');
    $pty->send("\r");
    $pty->waitFor('failed');
    revealPtyQuit($pty, $out);

    expect($failure)->toContain('This can take up to 2 seconds; press Ctrl+C to cancel.')
        ->and($failure)->toContain('failed: timed out after 2s.');
});

it('cancels the key command with Ctrl+C at the PIN prompt and keeps the editor', function (): void {
    [$pty, $out] = revealPty();
    $pty->send("\x03");
    $failure = $pty->waitFor('Press');
    $pty->send("\r");
    $pty->waitFor('Retry');
    $pty->send("\r");
    $pty->waitFor('cancelled');
    revealPtyQuit($pty, $out);

    expect($failure)->toContain('Vault: resolving the private key for environment "staging" was cancelled with Ctrl+C.');
});
