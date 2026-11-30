<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Laravel\Prompts\Prompt;
use LaravelZero\Framework\Testing\TestCase as BaseTestCase;

/**
 * Boots the real CLI application (bootstrap/app.php) in the test process, for the Integration tests that drive commands
 * with $this->artisan(). The vault is bound to a throw-away directory; the tests swap it per test (vaultTestSetup()).
 */
abstract class TestCase extends BaseTestCase
{
    /** @var list<string> */
    private static array $directories = [];

    public function createApplication(): Application
    {
        // bootstrap/app.php registers an Artisan::starting() callback; the list is static and would accumulate per application
        Artisan::forgetBootstrappers();

        $directory = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()).'/vault-app-'.bin2hex(random_bytes(4));
        mkdir($directory, 0777, true);
        touch($directory.'/.env'); // an environment file that exists: the loader would otherwise raise a (suppressed) warning
        self::$directories[] = $directory;

        // bootstrap/app.php reads --vault-dir from argv: neither Pest's argv nor the .env of the CLI checkout may leak in
        $argv = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = ['config-vault', '--vault-dir='.$directory.'/vault'];

        try {
            $app = require __DIR__.'/../bootstrap/app.php';
        } finally {
            if ($argv === null) {
                unset($_SERVER['argv']);
            } else {
                $_SERVER['argv'] = $argv;
            }
        }

        $app->make(Kernel::class)->bootstrap();

        // config/app.php says production; Laravel Prompts and the console fallbacks depend on the environment
        $app['env'] = 'testing';

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Prompt keeps its settings in statics: a command that ran through configurePrompts() leaves the console fallbacks on
        // (running unit tests), which would swallow the Prompt::fake() keys of a test that uses the real prompts.
        if (! property_exists(Prompt::class, 'shouldFallback')) {
            self::fail('Laravel Prompts changed: Prompt::$shouldFallback not found, update Tests\\TestCase');
        }

        (new \ReflectionProperty(Prompt::class, 'shouldFallback'))->setValue(null, false); // fallbackWhen() can only switch it on
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach (array_splice(self::$directories, 0) as $directory) {
            (new Filesystem)->deleteDirectory($directory);
        }
    }
}
