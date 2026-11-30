<?php

declare(strict_types=1);

/*
 * The read-only matrix browser (App\Tui\Screen + MatrixView) on a real terminal, for tests/Feature/Tui/BrowsePtyTest.php and for
 * looking at the UI by hand: php tests/Fixtures/pty/browse.php VAULT_DIR (or --sample: a throw-away sample vault) [--mouse]. q or Ctrl+C quits;
 * the editing keys only report the action they would start. Exit 0 on quit, 1 when the input closed.
 */

use App\Matrix\VaultMatrix;
use App\Tui\InputClosed;
use App\Tui\MatrixModel;
use App\Tui\MatrixView;
use App\Tui\PosixTty;
use App\Tui\Screen;
use KDuma\ConfigVault\Vault;
use Tests\Tui\TuiVault;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$dir = $argv[1] ?? '';

if ($dir === '--sample') {
    $dir = TuiVault::sample();
    register_shutdown_function(TuiVault::cleanup(...));
}

if (! is_dir($dir)) {
    fwrite(STDERR, "Usage: php browse.php VAULT_DIR | --sample\n");
    exit(2);
}

$tty = new PosixTty;
$screen = new Screen($tty);
$model = new MatrixModel(VaultMatrix::build(new Vault($dir)));
$matrix = new MatrixView($model);
$screen->setBase($matrix, $model->footer(...));
$screen->setMouse(in_array('--mouse', $argv, true));
$code = 0;
$tty->start();

try {
    while (! in_array($action = $screen->run($matrix), [MatrixView::QUIT, MatrixView::INTERRUPT], true)) {
        $screen->status(sprintf('"%s" is not available in this read-only preview.', $action), Screen::WARNING);
    }
} catch (InputClosed) {
    $code = 1;
} finally {
    $tty->stop();
}

echo $code === 0 ? "Bye.\n" : "Input closed.\n";
exit($code);
