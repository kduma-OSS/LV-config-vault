<?php

declare(strict_types=1);

namespace Tests\Tui;

use App\Editor\PromptBroker;

/**
 * A fake `age` and a fake PIN-asking age plugin on PATH for the unlock panel tests (tests/Unit/Tui/UnlockPanelTest.php), in a
 * temporary directory: tools/age runs tests/Fixtures/age/fake-age.php (counting its runs), tools/age-plugin-fake runs fake-plugin.php
 * (writing its pid), xdg/config-vault/identities.txt holds the plugin identity that selects the behaviour. One at a time: start()
 * in beforeEach, stop() in afterEach (PATH is restored, the directory removed).
 */
final class FakeAge
{
    private static ?self $current = null;

    /** @var \ArrayObject<int, ?PromptBroker> every broker brokers() made */
    public readonly \ArrayObject $brokers;

    private function __construct(
        public readonly string $root,
        private readonly string $originalPath,
    ) {
        $this->brokers = new \ArrayObject;
    }

    public static function start(): self
    {
        $root = sys_get_temp_dir().'/vault-panel-'.bin2hex(random_bytes(4));
        mkdir($root.'/tools', 0777, true);
        mkdir($root.'/xdg/config-vault', 0777, true);

        return self::$current = new self($root, (string) getenv('PATH'));
    }

    public static function current(): self
    {
        return self::$current ?? throw new \LogicException('FakeAge::start() was not called.');
    }

    public static function stop(): void
    {
        $age = self::$current;
        self::$current = null;

        if ($age === null) {
            return;
        }

        putenv('PATH='.$age->originalPath);

        foreach (['tools', 'xdg/config-vault', 'xdg', ''] as $directory) {
            array_map(unlink(...), array_filter(glob($age->root.'/'.$directory.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
            @rmdir($age->root.'/'.$directory);
        }
    }

    /** Writes the tools for a plugin with $identity that hands out $key after the right PIN, and puts them first on PATH. */
    public function install(string $identity, #[\SensitiveParameter] string $key, float $sleep): void
    {
        $fixtures = dirname(__DIR__).'/Fixtures/age';
        $php = escapeshellarg(PHP_BINARY).' -n';
        $tools = $this->root.'/tools';
        file_put_contents($tools.'/age-plugin-fake', "#!/bin/sh\necho \$\$ > ".escapeshellarg($this->root.'/plugin.pid').'; FAKE_PLUGIN_KEY='.escapeshellarg($key).' FAKE_PLUGIN_SLEEP='.$sleep.' exec '.$php.' '.escapeshellarg($fixtures.'/fake-plugin.php')." \"\$@\"\n");
        file_put_contents($tools.'/age', "#!/bin/sh\necho run >> ".escapeshellarg($this->root.'/age-runs')."\nexec ".$php.' '.escapeshellarg($fixtures.'/fake-age.php')." \"\$@\"\n");
        chmod($tools.'/age-plugin-fake', 0755);
        chmod($tools.'/age', 0755);
        putenv('PATH='.$tools.':'.$this->originalPath);
        file_put_contents($this->root.'/xdg/config-vault/identities.txt', $identity."\n");
    }

    /** XDG_CONFIG_HOME for the identities file. */
    public function xdg(): string
    {
        return $this->root.'/xdg';
    }

    /** @return \Closure(): ?PromptBroker PromptBroker::create(), every broker collected in $brokers */
    public function brokers(): \Closure
    {
        return function (): ?PromptBroker {
            $broker = PromptBroker::create();
            $this->brokers->append($broker);

            return $broker;
        };
    }

    /** The directory of the $i-th broker. */
    public function brokerDirectory(int $i = 0): string
    {
        return ($this->brokers[$i] ?? throw new \LogicException('No broker '.$i))->directory();
    }

    /** How often the fake age ran. */
    public function runs(): int
    {
        $file = $this->root.'/age-runs';

        return is_file($file) ? count(file($file) ?: []) : 0;
    }

    /** Whether the plugin of the last job still runs; waits up to 5 s for it to go. */
    public function pluginAlive(): bool
    {
        $pid = (int) @file_get_contents($this->root.'/plugin.pid');
        $deadline = microtime(true) + 5;

        do {
            exec('kill -0 '.$pid.' 2>/dev/null', $output, $code);

            if ($code !== 0) {
                return false;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        return $pid > 0;
    }
}
