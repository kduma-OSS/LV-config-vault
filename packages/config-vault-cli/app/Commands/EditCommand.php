<?php

declare(strict_types=1);

namespace App\Commands;

use App\Editor\Editor;
use App\Editor\EditorOptions;
use App\Editor\SigningSession;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;
use KDuma\LaravelConfigVault\Commands\VaultCommand;
use Symfony\Component\Process\Process;

class EditCommand extends VaultCommand
{
    #[\Override]
    protected $signature = 'edit {--open : Open the editor in the browser} {--idle=15 : Minutes without requests before the editor stops} {--port=0 : Port on 127.0.0.1 (0 = random)} {--reveal : Allow revealing single secrets (needs the private key)} {--no-sign : Do not offer signing the manifests after editing} {--key-ttl=5 : Minutes the private key stays in memory after the last reveal}';

    #[\Override]
    protected $description = 'Edit the config vault in a local web editor (127.0.0.1 only)';

    /** Kept for the lifetime of the command: Symfony's Process stops the process when the object is destroyed. */
    private ?Process $opener = null;

    #[\Override]
    protected function perform(): int
    {
        $idle = filter_var($this->option('idle'), FILTER_VALIDATE_INT);
        $port = filter_var($this->option('port'), FILTER_VALIDATE_INT);
        $keyTtl = filter_var($this->option('key-ttl'), FILTER_VALIDATE_INT);

        if ($idle === false || $idle < 1 || $idle > 1440) {
            $this->components->error('--idle must be a whole number of minutes between 1 and 1440.');

            return self::FAILURE;
        }

        if ($port === false || $port < 0 || $port > 65535) {
            $this->components->error('--port must be a whole number between 0 and 65535.');

            return self::FAILURE;
        }

        if ($keyTtl === false || $keyTtl < 1 || $keyTtl > 1440) {
            $this->components->error('--key-ttl must be a whole number of minutes between 1 and 1440.');

            return self::FAILURE;
        }

        $vault = $this->vault();

        if (! $vault->exists()) {
            $this->components->error(sprintf('No vault in %s; create keys first.', OutputSafe::message($vault->directory())));

            return self::FAILURE;
        }

        $reveal = (bool) $this->option('reveal');

        if ($reveal) {
            $this->components->warn('Reveal is enabled: secrets can be shown one at a time in the browser.');
        }

        $signing = null;

        if (! $this->option('no-sign')) {
            try {
                $signing = SigningSession::fromContainer($vault);
            } catch (VaultException $e) {
                $this->components->warn('Signing is off: '.OutputSafe::message($e->getMessage()));
            }
        }

        $open = (bool) $this->option('open');
        $first = true;
        $launcher = null;

        try {
            return Editor::run($vault, new EditorOptions(port: $port, idleSeconds: $idle * 60, reveal: $reveal, keyTtlSeconds: $keyTtl * 60), function (string $line) use ($open, &$first, &$launcher): void {
                $this->line($line);

                if ($first && $open) {
                    $launcher = $this->openBrowser(preg_replace('/^.*?(http:\/\/\S+).*$/', '$1', $line) ?? $line);
                }

                $first = false;
            }, $reveal ? $this->resolver() : null, $signing);
        } finally {
            if ($launcher !== null) {
                $this->removeLauncher($launcher);
            }
        }
    }

    /**
     * Opens the URL through a local launcher file, so that the one-time token is never part of a process argument
     * (visible to other users in the process list). Returns the launcher file, or null when nothing was started.
     */
    protected function openBrowser(string $url): ?string
    {
        $directory = sys_get_temp_dir().'/vault-edit-'.bin2hex(random_bytes(8));
        $file = $directory.'/open.html';

        if (! @mkdir($directory, 0700) || @file_put_contents($file, self::launcherHtml($url)) === false || ! @chmod($file, 0600)) {
            $this->removeLauncher($file);
            $this->components->warn('Could not prepare the browser launcher; open the URL above manually.');

            return null;
        }

        $this->startOpener($file);

        return $file;
    }

    public static function launcherHtml(string $url): string
    {
        return '<!doctype html><meta charset="utf-8"><meta name="referrer" content="no-referrer"><meta http-equiv="refresh" content="0;url='
            .htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"><title>Vault editor</title>';
    }

    /** Starts the system opener on the file without waiting for it; problems only produce a hint. */
    protected function startOpener(string $file): void
    {
        $command = match (PHP_OS_FAMILY) {
            'Darwin' => ['open', $file],
            'Windows' => ['cmd', '/c', 'start', '', $file],
            default => ['xdg-open', $file],
        };

        try {
            $this->opener = new Process($command);
            $this->opener->disableOutput(); // nobody reads the pipes: a chatty opener would block after ~64 KB
            $this->opener->start();
        } catch (\Throwable) {
            $this->components->warn('Could not open the browser; open the URL above manually.');
        }
    }

    private function removeLauncher(string $file): void
    {
        @unlink($file);
        @rmdir(dirname($file));
    }
}
