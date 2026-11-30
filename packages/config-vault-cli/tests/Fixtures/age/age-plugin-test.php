<?php

declare(strict_types=1);

/*
 * An age plugin written from the age plugin specification (C2SP/age-plugin) and NOT sharing any code with the editor's prompt helper, so a
 * test that runs the real `age` binary through the helper checks the helper against two independent implementations.
 *
 *   recipient-v1  (encryption): wraps the file key for recipient type "test" (the "wrapped" key is the file key plus padding)
 *   identity-v1   (decryption): behaviour from the environment:
 *     PLUGIN_MSG      text of a msg sent first
 *     PLUGIN_CONFIRM  text of a confirm (yes = go on, no = fail) sent next
 *     PLUGIN_PIN      the right PIN (default 123456); asked with request-secret
 *     PLUGIN_RETRY    ask again, with "Wrong, again: ", after a wrong PIN instead of failing with "Invalid PIN (2 tries remaining ...)"
 *     PLUGIN_DUMP     file to write what the plugin was started with (environment) to
 */

const LINE = 64;

function nextLine(): ?string
{
    $line = fgets(STDIN);

    return $line === false ? null : rtrim($line, "\n");
}

/** @return array{list<string>, string}|null */
function readStanza(): ?array
{
    $header = nextLine();

    if ($header === null) {
        return null;
    }

    if (! str_starts_with($header, '-> ')) {
        fwrite(STDERR, "malformed header\n");
        exit(9);
    }

    $encoded = '';

    do {
        $line = nextLine();

        if ($line === null || str_contains($line, '=') || strlen($line) > LINE) {
            fwrite(STDERR, "malformed body\n");
            exit(9);
        }

        $encoded .= $line;
    } while (strlen($line) === LINE);

    $body = base64_decode($encoded, true);

    return [explode(' ', substr($header, 3)), $body === false ? '' : $body];
}

/** @param  list<string>  $arguments */
function writeStanza(array $arguments, string $body = ''): void
{
    $encoded = rtrim(base64_encode($body), '=');
    $text = '-> '.implode(' ', $arguments)."\n";

    foreach ($encoded === '' ? [] : str_split($encoded, LINE) as $line) {
        $text .= $line."\n";
    }

    if (strlen($encoded) % LINE === 0) {
        $text .= "\n";
    }

    fwrite(STDOUT, $text);
    fflush(STDOUT);
}

/** @return array{list<string>, string} */
function exchange(array $arguments, string $body = ''): array
{
    writeStanza($arguments, $body);

    return readStanza() ?? [['fail'], ''];
}

/** Reads the client's first phase, up to "-> done". @return list<array{list<string>, string}> */
function phaseOne(): array
{
    $stanzas = [];

    while (($stanza = readStanza()) !== null) {
        if ($stanza[0][0] === 'done') {
            break;
        }

        $stanzas[] = $stanza;
    }

    return $stanzas;
}

$mode = $argv[1] ?? '';

if ($mode === '--age-plugin=recipient-v1') {
    $fileKey = null;

    foreach (phaseOne() as [$arguments, $body]) {
        if ($arguments[0] === 'wrap-file-key') {
            $fileKey = $body;
        }
    }

    exchange(['recipient-stanza', '0', 'test'], (string) $fileKey.str_repeat("\x01", 32));
    writeStanza(['done']);
    exit(0);
}

if ($mode !== '--age-plugin=identity-v1') {
    exit(2);
}

if (($dump = getenv('PLUGIN_DUMP')) !== false && $dump !== '') {
    file_put_contents($dump, json_encode(['socket' => getenv('VAULT_PROMPT_SOCKET'), 'token' => getenv('VAULT_PROMPT_TOKEN'), 'path' => getenv('PATH')]));
}

$wrapped = [];

foreach (phaseOne() as [$arguments, $body]) {
    if ($arguments[0] === 'recipient-stanza' && ($arguments[2] ?? '') === 'test') {
        $wrapped[] = [$arguments[1], $body];
    }
}

if (($msg = getenv('PLUGIN_MSG')) !== false && $msg !== '') {
    exchange(['msg'], $msg);
}

if (($confirm = getenv('PLUGIN_CONFIRM')) !== false && $confirm !== '') {
    [$answer] = exchange(['confirm', rtrim(base64_encode('Inserted'), '='), rtrim(base64_encode('Skip'), '=')], $confirm);

    if ($answer !== ['ok', 'yes']) {
        exchange(['error', 'internal'], 'No device');
        writeStanza(['done']);
        exit(0);
    }
}

$pin = getenv('PLUGIN_PIN') ?: '123456';
$question = 'Enter the test PIN';

while (true) {
    [$answer, $value] = exchange(['request-secret'], $question);

    if ($answer[0] !== 'ok') {
        exchange(['error', 'internal'], 'PIN entry cancelled');
        writeStanza(['done']);
        exit(0);
    }

    if ($value === $pin) {
        break;
    }

    if (getenv('PLUGIN_RETRY') !== false) {
        $question = 'Wrong, again: Enter the test PIN';

        continue;
    }

    exchange(['error', 'internal'], 'Invalid PIN (2 tries remaining before it is blocked)');
    writeStanza(['done']);
    exit(0);
}

if ($wrapped !== []) {
    exchange(['file-key', $wrapped[0][0]], substr($wrapped[0][1], 0, 16));
}

writeStanza(['done']);
