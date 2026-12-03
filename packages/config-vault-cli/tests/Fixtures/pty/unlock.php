<?php

declare(strict_types=1);

/*
 * The full-screen editor with reveal on a real terminal where the staging key is only in an age envelope, read by the REAL `age`
 * binary with the identity of tests/Fixtures/age/age-plugin-test.php (an age plugin that asks for the PIN 123456), for
 * tests/Feature/Tui/UnlockPtyTest.php and for trying it by hand: php tests/Fixtures/pty/unlock.php (needs `age` on PATH).
 * App\Tui\SecretReveal uses its default prompt broker, so the PIN is asked in the editor's unlock panel. The throw-away vault, the
 * plugin wrapper and the identities file are removed on exit. Exit 0 on quit, 1 when the input closed, 2 when the setup failed.
 */

use App\Editor\CellRevealer;
use App\Editor\ChangeSet;
use App\Editor\KeyTtl;
use App\Editor\SavePlan;
use App\Editor\SaveResult;
use App\Editor\SaveWatch;
use App\Keys\AgeEnvelope;
use App\Keys\AgeIdentities;
use App\Keys\UserConfig;
use App\Tui\PosixTty;
use App\Tui\Screen;
use App\Tui\SecretReveal;
use App\Tui\TuiEditor;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use Tests\Fixtures\Age\Bech32;
use Tests\Tui\TuiVault;

require dirname(__DIR__, 3).'/vendor/autoload.php';
require_once dirname(__DIR__).'/age/Bech32.php';

$dir = TuiVault::sample();
(new Vault($dir))->ensureGitignore();
$home = $dir.'-home';
mkdir($home.'/bin', 0700, true);
mkdir($home.'/xdg/config-vault', 0700, true);
register_shutdown_function(static function () use ($home): void {
    foreach (['bin/age-plugin-test', 'xdg/config-vault/identities.txt'] as $file) {
        @unlink($home.'/'.$file);
    }

    foreach (['bin', 'xdg/config-vault', 'xdg', ''] as $directory) {
        @rmdir($home.'/'.$directory);
    }

    TuiVault::cleanup();
});

file_put_contents($home.'/bin/age-plugin-test', "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' -n '.escapeshellarg(dirname(__DIR__).'/age/age-plugin-test.php')." \"\$@\"\n");
chmod($home.'/bin/age-plugin-test', 0755);
putenv('PATH='.$home.'/bin:'.getenv('PATH'));

// the staging key, encrypted with the real age for a made-up recipient of the test plugin
$data = random_bytes(32);
$age = proc_open(['age', '-r', Bech32::encode('age1test', $data), '-o', $dir.'/staging.decrypt.key.age'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fwrite($pipes[0], TuiVault::pair($dir)->secretKey()."\n");
fclose($pipes[0]);
$errors = stream_get_contents($pipes[2]);

if (proc_close($age) !== 0) {
    fwrite(STDERR, 'age -r failed: '.$errors);
    exit(2);
}

file_put_contents($home.'/xdg/config-vault/identities.txt', strtoupper(Bech32::encode('age-plugin-test-', $data))."\n");

$keys = new KeyResolver($dir, static fn (string $name): ?string => null);
$keys->useEnvelope(new AgeEnvelope($dir, new AgeIdentities(new UserConfig(static fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $home.'/xdg' : null))));
$tty = new PosixTty;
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
