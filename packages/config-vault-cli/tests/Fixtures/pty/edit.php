<?php

declare(strict_types=1);

/*
 * The full-screen editor (App\Tui\TuiEditor on PosixTty) on a real terminal, before the tui command is switched over to it:
 * php tests/Fixtures/pty/edit.php VAULT_DIR (or --sample: a throw-away copy of the sample vault, removed on exit). Saving really
 * writes the vault files. No reveal (see reveal.php). Exit 0 on quit, 1 when the input closed; the end messages are printed after the
 * alternate screen is left, as the command will do.
 */

use App\Editor\ChangeSet;
use App\Editor\SavePlan;
use App\Editor\SaveResult;
use App\Editor\SaveWatch;
use App\Tui\PosixTty;
use App\Tui\Screen;
use App\Tui\TuiEditor;
use KDuma\ConfigVault\Vault;
use Tests\Tui\TuiVault;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$dir = $argv[1] ?? '';

if ($dir === '--sample') {
    $dir = TuiVault::sample();
    (new Vault($dir))->ensureGitignore();
    register_shutdown_function(TuiVault::cleanup(...));
}

if (! is_dir($dir)) {
    fwrite(STDERR, "Usage: php edit.php VAULT_DIR | --sample\n");
    exit(2);
}

$tty = new PosixTty;
$editor = new TuiEditor(
    new Screen($tty),
    new Vault($dir),
    static fn (SavePlan $plan, array $etags, ChangeSet $set, ?SaveWatch $watch = null): SaveResult => $plan->save($etags, $set, $watch),
);
$tty->start();

try {
    $code = $editor->run();
} finally {
    $tty->stop();
}

foreach ($editor->messages() as $message) {
    echo strtoupper($message['level']).': '.$message['text']."\n";
}

echo $code === 0 ? "Bye.\n" : '';
exit($code);
