<?php

declare(strict_types=1);

/*
 * A stand-in for age-plugin-yubikey (identity-v1). The identity string selects the behaviour:
 *   MSG      starts with a msg
 *   CONFIRM  asks to insert the device first (yes = go on, no/fail = skip the device and fail)
 *   REASK    asks for the PIN once more (with "Second question. " in front) after a failed first question instead of giving up
 *   SLOW     after the right PIN (123456) it stays silent for FAKE_PLUGIN_SLEEP seconds (a device waiting for a touch)
 *   LOCKED   a wrong PIN was the last try: "0 tries remaining" instead of 2
 * It asks for the PIN (re-asking with "PIN was too short." below 6 characters); the right PIN yields file-key 0 carrying FAKE_PLUGIN_KEY,
 * any other makes it send "error internal" like the real plugin.
 */

require_once dirname(__DIR__, 3).'/resources/helper/prompt-helper.php';

use App\PromptHelper\LineReader;

use function App\PromptHelper\encodeStanza;
use function App\PromptHelper\readStanza;

if (($argv[1] ?? '') !== '--age-plugin=identity-v1') {
    fwrite(STDERR, "usage: fake-plugin --age-plugin=identity-v1\n");
    exit(2);
}

$in = new LineReader(STDIN);
$identity = '';

while (is_array($stanza = readStanza($in)) && $stanza['args'][0] !== 'done') {
    if ($stanza['args'][0] === 'add-identity') {
        $identity = $stanza['args'][1] ?? '';
    }
}

$send = static function (array $arguments, string $body = '') use ($in): ?array {
    fwrite(STDOUT, encodeStanza($arguments, $body));
    fflush(STDOUT);

    if ($arguments[0] === 'done') {
        return null;
    }

    $response = readStanza($in);

    return is_array($response) ? $response : ['args' => ['fail'], 'body' => ''];
};

$fail = static function (string $text) use ($send): never {
    $send(['error', 'internal'], $text);
    $send(['done']);
    exit(0);
};

if (($dump = getenv('FAKE_PLUGIN_DUMP')) !== false && $dump !== '') { // what the plugin was started with
    file_put_contents($dump, json_encode(['socket' => getenv('VAULT_PROMPT_SOCKET'), 'token' => getenv('VAULT_PROMPT_TOKEN'), 'path' => getenv('PATH'), 'argv0' => $argv[0]]));
}

if (str_contains($identity, 'MSG')) {
    $send(['msg'], 'Using the fake YubiKey');
}

if (str_contains($identity, 'CONFIRM')) {
    $answer = $send(['confirm', base64_encode('YubiKey is plugged in'), base64_encode('Skip this YubiKey')], 'Please insert YubiKey with serial 12345678');

    if (($answer['args'] ?? []) !== ['ok', 'yes']) {
        $fail('No YubiKey available');
    }
}

$prefix = '';

while (true) {
    $answer = $send(['request-secret'], $prefix.'Enter PIN for YubiKey with serial 12345678');

    if ($answer['args'][0] !== 'ok' && str_contains($identity, 'REASK') && $prefix === '') {
        $prefix = 'Second question. ';

        continue;
    }

    if ($answer['args'][0] !== 'ok') {
        $fail('PIN entry cancelled');
    }

    if (strlen($answer['body']) < 6) {
        $prefix = 'PIN was too short. ';

        continue;
    }

    break;
}

if ($answer['body'] !== '123456') {
    $fail(sprintf('Invalid PIN (%d tries remaining before it is blocked)', str_contains($identity, 'LOCKED') ? 0 : 2));
}

if (str_contains($identity, 'SLOW')) {
    usleep((int) ((float) (getenv('FAKE_PLUGIN_SLEEP') ?: '2.5') * 1_000_000));
}

$send(['file-key', '0'], (string) getenv('FAKE_PLUGIN_KEY'));
$send(['done']);
exit(0);
