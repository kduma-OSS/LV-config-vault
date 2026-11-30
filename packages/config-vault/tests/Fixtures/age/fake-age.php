<?php

declare(strict_types=1);

/*
 * A stand-in for Go age: `fake-age.php -d -i <identity file> <file>`. It starts `age-plugin-fake --age-plugin=identity-v1` through a PATH
 * lookup (like Go's exec.LookPath), runs phase 1 and answers phase 2 the way Go age does without a terminal: request-secret, request-public
 * and confirm fail, msg is shown on stderr, error is remembered. The stderr of the plugin is discarded (Go age does the same). On file-key it prints the file key (decoded body) to stdout.
 */

require_once dirname(__DIR__, 3).'/resources/helper/prompt-helper.php';

use KDuma\ConfigVault\PromptHelper\LineReader;

use function KDuma\ConfigVault\PromptHelper\encodeStanza;
use function KDuma\ConfigVault\PromptHelper\readStanza;
use function KDuma\ConfigVault\PromptHelper\waitExit;
use function KDuma\ConfigVault\PromptHelper\writeAll;

$identityFile = null;

for ($i = 1; $i < count($argv); $i++) {
    if ($argv[$i] === '-i') {
        $identityFile = $argv[++$i] ?? null;
    }
}

$identity = trim((string) @file_get_contents((string) $identityFile));

if ($identity === '') {
    fwrite(STDERR, "age: error: failed to read identities\n");
    exit(1);
}

$binary = null;

foreach (explode(':', (string) getenv('PATH')) as $dir) {
    if ($dir !== '' && is_file($dir.'/age-plugin-fake') && is_executable($dir.'/age-plugin-fake')) {
        $binary = $dir.'/age-plugin-fake';

        break;
    }
}

if ($binary === null) {
    fwrite(STDERR, "age: error: required plugin age-plugin-fake not found in $PATH\n");
    exit(1);
}

$process = proc_open([$binary, '--age-plugin=identity-v1'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes); // like Go age, which discards the stderr of a plugin
$out = new LineReader($pipes[1]);

writeAll($pipes[0], encodeStanza(['add-identity', $identity]));
writeAll($pipes[0], encodeStanza(['recipient-stanza', '0', 'fake'], 'wrapped'));
writeAll($pipes[0], encodeStanza(['done']));

$error = null;

while (is_array($stanza = readStanza($out))) {
    $command = $stanza['args'][0];

    switch ($command) {
        case 'request-secret':
        case 'request-public':
        case 'confirm':
            writeAll($pipes[0], encodeStanza(['fail']));
            break;
        case 'msg':
            fwrite(STDERR, 'age: fake plugin: '.$stanza['body']."\n");
            writeAll($pipes[0], encodeStanza(['ok']));
            break;
        case 'error':
            $error = $stanza['body'];
            writeAll($pipes[0], encodeStanza(['ok']));
            break;
        case 'file-key':
            fwrite(STDOUT, $stanza['body']);
            writeAll($pipes[0], encodeStanza(['ok']));
            break;
        case 'done':
            break 2;
        default:
            writeAll($pipes[0], encodeStanza(['unsupported']));
    }
}

fclose($pipes[0]);
waitExit($process);

if ($error !== null) {
    fwrite(STDERR, 'age: error: fake plugin: '.$error."\n");
    exit(1);
}
