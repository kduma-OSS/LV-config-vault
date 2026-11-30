<?php

declare(strict_types=1);

/*
 * Runs the entry script of the CLI (config-vault) in this process with the command line it was given; with
 * VAULT_TEST_OPEN_LOG set, `edit` is replaced by Tests\Fixtures\RecordingEditCommand, which does not start a browser.
 * A test talks to the real server through a socket (see tests/EditorSession.php).
 */

use App\Support\VaultLocation;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\StreamOutput;
use Tests\Fixtures\RecordingEditCommand;

$root = dirname(__DIR__, 2);

require $root.'/vendor/autoload.php';

// the project is where the user is: the parent of the vault
$location = VaultLocation::fromArgv($_SERVER['argv'], '/');
chdir($location->projectDirectory);

$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if (getenv('VAULT_TEST_OPEN_LOG') !== false) {
    $kernel->registerCommand(new RecordingEditCommand);
}

exit($kernel->handle(new ArgvInput(VaultLocation::normalizeArgv($_SERVER['argv'])), new StreamOutput(fopen('php://stdout', 'w'))));
