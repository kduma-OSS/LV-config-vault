<?php

declare(strict_types=1);

/*
 * The full-screen editor with signing (App\Tui\TuiEditor + App\Tui\SignAction + a shared App\Tui\KeyAccess on PosixTty) on a real
 * terminal, for tests/Feature/Tui/SignPtyTest.php and for trying it by hand: php tests/Fixtures/pty/sign.php. It makes a throw-away
 * vault (removed on exit) whose staging environment is signed before the editor opens; the signing key is only available through
 * VAULT_SIGNING_KEY_COMMAND = pin.php, which asks for the PIN 1234 on /dev/tty. After the editor it prints "SIGSTATE: <status>" for
 * staging, checked against the trusted key. PTY_NO_PCNTL=1 forces the path without pcntl. Exit 0 on quit, 1 when the input closed.
 */

use App\Editor\ChangeSet;
use App\Editor\SavePlan;
use App\Editor\SaveResult;
use App\Editor\SaveWatch;
use App\Editor\SigningSession;
use App\Editor\UnlockTarget;
use App\Keys\SigningKeyResolver;
use App\Tui\KeyAccess;
use App\Tui\PosixTty;
use App\Tui\Screen;
use App\Tui\SignAction;
use App\Tui\TuiEditor;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;
use Tests\Tui\TuiVault;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$dir = TuiVault::seed();
register_shutdown_function(TuiVault::cleanup(...));
$key = SigningKey::generate();
$trusted = TrustedKeys::fromString($key->publicKey());
file_put_contents($dir.'/pty-signing.seed', $key->seed());
file_put_contents($dir.'/.gitignore', (string) file_get_contents($dir.'/.gitignore')."pty-signing.seed\nsigning.key\n");

$vault = new Vault($dir);
$first = new SigningSession($vault, $trusted, new SigningKeyResolver($dir, null, static fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY' ? $key->seed() : null));
$first->sign(['staging'], ['staging' => (string) $first->states()['staging']['sha256']], confirmReview: true);

$command = implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __DIR__.'/pin.php', $dir.'/pty-signing.seed', '1234']));
$keys = new SigningKeyResolver($dir, null, static fn (string $name): ?string => $name === 'VAULT_SIGNING_KEY_COMMAND' ? $command : null, 120);
$session = new SigningSession($vault, $trusted, $keys);

$tty = new PosixTty(getenv('PTY_NO_PCNTL') !== '1');
$screen = new Screen($tty);
$access = new KeyAccess($screen, static fn (UnlockTarget $target): string => 'Unlocking the signing key… the terminal or YubiKey may ask for a PIN or touch.');
$editor = new TuiEditor(
    $screen,
    $vault,
    static fn (SavePlan $plan, array $etags, ChangeSet $set, ?SaveWatch $watch = null): SaveResult => $plan->save($etags, $set, $watch),
    null,
    new SignAction($session, $access, $keys),
);
$tty->start();

try {
    $code = $editor->run();
} finally {
    $tty->stop();
    $access->shutdown();
}

foreach ($editor->messages() as $message) {
    echo strtoupper($message['level']).': '.$message['text']."\n";
}

echo 'SIGSTATE: '.$session->states()['staging']['status']."\n";
echo $code === 0 ? "Bye.\n" : '';
exit($code);
