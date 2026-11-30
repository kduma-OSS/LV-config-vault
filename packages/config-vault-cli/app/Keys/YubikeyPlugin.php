<?php

declare(strict_types=1);

namespace App\Keys;

use KDuma\ConfigVault\VaultException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The `age-plugin-yubikey` binary (https://github.com/str4d/age-plugin-yubikey): lists the age identities stored on
 * the connected YubiKeys and can run the plugin's own setup wizard. Never needed at runtime, only to set up identities.txt.
 */
final readonly class YubikeyPlugin
{
    public const string BINARY = 'age-plugin-yubikey';

    public const string IDENTITY_PREFIX = 'AGE-PLUGIN-YUBIKEY-1';

    /** @var (callable(string): (string|false|null))|null */
    private mixed $envReader;

    /**
     * @param  string|null  $osFamily  override of PHP_OS_FAMILY for the locale workaround (tests)
     * @param  (callable(string): (string|false|null))|null  $envReader  override of getenv for the locale workaround (tests)
     */
    public function __construct(private int $timeout = 60, private ?string $osFamily = null, ?callable $envReader = null)
    {
        $this->envReader = $envReader;
    }

    /** Path of the binary, null when it is not installed. */
    public static function find(): ?string
    {
        return (new ExecutableFinder)->find(self::BINARY);
    }

    /**
     * Runs `age-plugin-yubikey --identity` (optionally narrowed to a serial number and slot).
     * No token connected is no error: the result is empty.
     *
     * @return list<YubikeyIdentity>
     *
     * @throws VaultException when the plugin is missing, fails or takes too long
     */
    public function identities(?int $serial = null, ?int $slot = null): array
    {
        $binary = self::find() ?? throw new VaultException('age-plugin-yubikey is not installed (https://github.com/str4d/age-plugin-yubikey).');
        $command = [$binary, '--identity'];

        if ($serial !== null) {
            array_push($command, '--serial', (string) $serial);
        }

        if ($slot !== null) {
            array_push($command, '--slot', (string) $slot);
        }

        $process = new Process($command, null, Age::processEnvironment($this->envReader, $this->osFamily));
        $process->setTimeout($this->timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new VaultException(sprintf('age-plugin-yubikey did not answer within %d seconds.', $this->timeout));
        }

        if (! $process->isSuccessful()) {
            throw new VaultException('age-plugin-yubikey failed'.self::detail($process->getErrorOutput()).'.');
        }

        return self::parse($process->getOutput());
    }

    /**
     * Whether the plugin can be run interactively here (it needs a terminal for its prompts).
     */
    public static function canRunInteractively(): bool
    {
        return Process::isTtySupported();
    }

    /**
     * Runs the plugin's own setup wizard (`age-plugin-yubikey` without arguments) on the user's terminal.
     *
     * @return bool whether the plugin exited successfully
     *
     * @throws VaultException when the plugin is missing or there is no terminal to run it on
     */
    public function interactiveSetup(): bool
    {
        $binary = self::find() ?? throw new VaultException('age-plugin-yubikey is not installed (https://github.com/str4d/age-plugin-yubikey).');

        if (! self::canRunInteractively()) {
            throw new VaultException('There is no terminal to run the age-plugin-yubikey setup wizard on. Run `age-plugin-yubikey` yourself in a terminal, then retry.');
        }

        $process = new Process([$binary], null, Age::processEnvironment($this->envReader, $this->osFamily));
        $process->setTimeout(null);
        $process->setTty(true);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * Parses the output of `age-plugin-yubikey --identity`: blocks of "# Key: value" comments followed by the
     * AGE-PLUGIN-YUBIKEY-1... line. Blank lines, unknown comments and anything else are ignored; a block without a
     * serial and slot (not written by the plugin) is skipped.
     *
     * @return list<YubikeyIdentity>
     */
    public static function parse(string $output): array
    {
        $identities = [];
        $meta = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                $meta = []; // a blank line ends a block: a header without identity must not leak into the next one

                continue;
            }

            if (str_starts_with($line, '#')) {
                if (preg_match('/^#\s*Serial:\s*(\d+)\s*,\s*Slot:\s*(\d+)\s*$/i', $line, $m) === 1) {
                    $meta = []; // every Serial line opens a new header block
                    $meta['serial'] = (int) $m[1];
                    $meta['slot'] = (int) $m[2];
                } elseif (preg_match('/^#\s*(Name|Created|PIN policy|Touch policy|Recipient|Legacy recipient):\s*(.+)$/i', $line, $m) === 1) {
                    $meta[strtolower($m[1])] = trim($m[2]);
                }

                continue;
            }

            if (! str_starts_with($line, self::IDENTITY_PREFIX) || preg_match('/\s/', $line) === 1) {
                continue;
            }

            if (isset($meta['serial'], $meta['slot'])) {
                $identities[] = new YubikeyIdentity(
                    serial: $meta['serial'],
                    slot: $meta['slot'],
                    identity: $line,
                    recipient: $meta['recipient'] ?? null,
                    name: $meta['name'] ?? null,
                    created: $meta['created'] ?? null,
                    pinPolicy: self::policy($meta['pin policy'] ?? null),
                    touchPolicy: self::policy($meta['touch policy'] ?? null),
                    legacyRecipient: $meta['legacy recipient'] ?? null,
                );
            }

            $meta = [];
        }

        return $identities;
    }

    /** "Once   (A PIN is required once per session)" becomes "Once". */
    private static function policy(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $word = preg_split('/\s+/', trim($value), 2)[0] ?? '';

        return $word !== '' ? $word : null;
    }

    /** ": first line of stderr" without control characters and with a bounded length, empty when there is nothing to say. */
    private static function detail(string $stderr): string
    {
        $text = (string) preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $stderr); // colours the plugin may add
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        if ($text === '') {
            return '';
        }

        return ': '.(strlen($text) > 300 ? substr($text, 0, 300).'…' : $text);
    }
}
