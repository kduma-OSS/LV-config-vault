<?php

declare(strict_types=1);

/*
 * Stands in for a key command behind a PIN (a YubiKey-style key command for tests/Feature/Tui/RevealPtyTest.php): prompts "PIN: " on
 * /dev/tty, reads one line there and prints the private key from KEY_FILE on stdout when the line is PIN; otherwise it says so on
 * stderr and exits 1. Usage: php pin.php KEY_FILE PIN
 */

[, $keyFile, $pin] = $argv + [null, '', ''];
$tty = fopen('/dev/tty', 'r+');

if ($tty === false) {
    fwrite(STDERR, "no /dev/tty\n");
    exit(2);
}

fwrite($tty, 'PIN: ');
$line = fgets($tty);

if ($line === false || rtrim($line, "\r\n") !== $pin) {
    fwrite(STDERR, "pin.php: wrong PIN\n");
    exit(1);
}

echo trim((string) file_get_contents($keyFile)), "\n";
