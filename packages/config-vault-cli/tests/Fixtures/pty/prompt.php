<?php

declare(strict_types=1);

/*
 * Stands in for a key command that asks for a PIN: started by Symfony Process (stdout captured, no tty mode), it prompts on /dev/tty,
 * reads one line there and prints what it read, with the terminal flags it saw, as JSON on stdout.
 */

$tty = fopen('/dev/tty', 'r+');

if ($tty === false) {
    fwrite(STDERR, "no /dev/tty\n");
    exit(2);
}

$flags = (string) shell_exec('stty -a < /dev/tty');
fwrite($tty, 'PIN: ');
$line = fgets($tty);

echo json_encode([
    'line' => rtrim((string) $line, "\r\n"),
    'echo' => preg_match('/(^|\s)echo(\s|$)/m', $flags) === 1,
    'icanon' => preg_match('/(^|\s)icanon(\s|$)/m', $flags) === 1,
]);
