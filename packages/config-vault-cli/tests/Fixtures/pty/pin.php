<?php

declare(strict_types=1);

/*
 * Stands in for a key command behind a PIN (a YubiKey-style key command for tests/Feature/Tui/RevealPtyTest.php): prompts "PIN: " on
 * /dev/tty, reads one line there WITHOUT echo, like age does for a plugin's PIN, and prints the private key from KEY_FILE on stdout
 * when the line is PIN; otherwise it says so on stderr and exits 1. It first checks that the terminal is in its normal mode (line
 * input, echo on): a prompt started while the editor still held the terminal exits 3. Usage: php pin.php KEY_FILE PIN
 */

[, $keyFile, $pin] = $argv + [null, '', ''];
$tty = fopen('/dev/tty', 'r+');

if ($tty === false) {
    fwrite(STDERR, "no /dev/tty\n");
    exit(2);
}

$settings = ' '.preg_replace('/\s+/', ' ', (string) shell_exec('stty -a < /dev/tty')).' ';

if (! preg_match('/[ ;]icanon[ ;]/', $settings) || ! preg_match('/[ ;]echo[ ;]/', $settings)) {
    fwrite(STDERR, "pin.php: the terminal is not in its normal mode\n");
    exit(3);
}

// echo off before the prompt is visible, so a PIN typed at once is not shown either
shell_exec('stty -echo < /dev/tty');
fwrite($tty, 'PIN: ');

try {
    $line = fgets($tty);
} finally {
    shell_exec('stty echo < /dev/tty');
    fwrite($tty, "\n");
}

if ($line === false || rtrim($line, "\r\n") !== $pin) {
    fwrite(STDERR, "pin.php: wrong PIN\n");
    exit(1);
}

echo trim((string) file_get_contents($keyFile)), "\n";
