<?php

declare(strict_types=1);

/*
 * The full-screen editor with reveal (App\Tui\TuiEditor + App\Tui\SecretReveal on PosixTty) on a real terminal, for
 * tests/Feature/Tui/RevealPtyTest.php and for trying it by hand: php tests/Fixtures/pty/reveal.php. It makes a throw-away sample vault
 * (removed on exit) whose staging key is only available through VAULT_DECRYPTION_KEY_COMMAND_STAGING = pin.php, which asks for the
 * PIN 1234 on /dev/tty. PTY_TIMEOUT sets the key command's limit in seconds (default 120), PTY_NO_PCNTL=1 forces the path without
 * pcntl. Exit 0 on quit, 1 when the input closed.
 */

use App\Editor\CellRevealer;
use App\Editor\ChangeSet;
use App\Editor\KeyTtl;
use App\Editor\SavePlan;
use App\Editor\SaveResult;
use App\Editor\SaveWatch;
use App\Tui\PosixTty;
use App\Tui\Screen;
use App\Tui\SecretReveal;
use App\Tui\TuiEditor;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use Tests\Tui\TuiVault;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$dir = TuiVault::sample();
(new Vault($dir))->ensureGitignore();
register_shutdown_function(TuiVault::cleanup(...));
file_put_contents($dir.'/pty-pin.key', TuiVault::pair($dir)->secretKey());

$variables = ['VAULT_DECRYPTION_KEY_COMMAND_STAGING' => implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __DIR__.'/pin.php', $dir.'/pty-pin.key', '1234']))];
$keys = new KeyResolver($dir, static fn (string $name): ?string => $variables[$name] ?? null, (int) (getenv('PTY_TIMEOUT') ?: 120));
$tty = new PosixTty(getenv('PTY_NO_PCNTL') !== '1');
$screen = new Screen($tty);
$ttl = new KeyTtl;
$reveal = new SecretReveal(
    $screen,
    new CellRevealer(new Vault($dir), $keys, $ttl->touch(...)),
    $keys,
    $ttl,
    300,
    static fn (string $env): string => sprintf('Resolving the private key for %s… the terminal or YubiKey may ask for a PIN or touch.', $env),
);
$editor = new TuiEditor(
    $screen,
    new Vault($dir),
    static fn (SavePlan $plan, array $etags, ChangeSet $set, ?SaveWatch $watch = null): SaveResult => $plan->save($etags, $set, $watch),
    $reveal->reveal(...),
);
$tty->start();

try {
    $code = $editor->run();
} finally {
    $tty->stop();
    $reveal->shutdown();
}

foreach ($editor->messages() as $message) {
    echo strtoupper($message['level']).': '.$message['text']."\n";
}

echo $code === 0 ? "Bye.\n" : '';
exit($code);
