<?php

declare(strict_types=1);

/*
 * Boots a Testbench application whose base path is $argv[1] (the vault is $argv[1]/vault) and runs `vault:edit`
 * in this process, so a test can talk to the real server through a socket.
 */

use Illuminate\Contracts\Console\Kernel;
use KDuma\LaravelConfigVault\Commands\EditCommand;
use KDuma\LaravelConfigVault\ConfigVaultServiceProvider;
use Orchestra\Testbench\Foundation\Application;
use Symfony\Component\Console\Output\StreamOutput;

require dirname(__DIR__, 4).'/vendor/autoload.php';

$app = Application::create(
    basePath: $argv[1],
    options: ['load_environment_variables' => false, 'extra' => ['providers' => [ConfigVaultServiceProvider::class], 'dont-discover' => ['*']]],
);

/** With VAULT_TEST_OPEN_LOG set, the browser is not started; what the opener would get is recorded instead. */
final class RecordingEditCommand extends EditCommand
{
    #[Override]
    protected function startOpener(string $file): void
    {
        file_put_contents((string) getenv('VAULT_TEST_OPEN_LOG'), json_encode([
            'argument' => $file,
            'file_mode' => fileperms($file) & 0777,
            'directory_mode' => fileperms(dirname($file)) & 0777,
            'contents' => file_get_contents($file),
        ], JSON_THROW_ON_ERROR));
    }
}

$output = new StreamOutput(fopen('php://stdout', 'w'));
$app->make(Kernel::class)->bootstrap();

if (getenv('VAULT_TEST_OPEN_LOG') !== false) {
    $app->make(Kernel::class)->registerCommand(new RecordingEditCommand);
}

exit($app->make(Kernel::class)->call('vault:edit', array_slice($argv, 2) === [] ? [] : array_reduce(
    array_slice($argv, 2),
    static function (array $carry, string $option): array {
        [$name, $value] = array_pad(explode('=', $option, 2), 2, true);
        $carry[$name] = $value;

        return $carry;
    },
    [],
), $output));
