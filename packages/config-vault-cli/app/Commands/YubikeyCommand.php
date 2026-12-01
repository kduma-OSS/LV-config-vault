<?php

declare(strict_types=1);

namespace App\Commands;

use App\Keys\Age;
use App\Keys\AgeIdentities;
use App\Keys\AgeIdentity;
use App\Keys\KeyTarget;
use App\Keys\UserConfig;
use App\Keys\YubikeyIdentity;
use App\Keys\YubikeyPlugin;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\LaravelConfigVault\Commands\OutputSafe;
use Laravel\Prompts\Prompt;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;

class YubikeyCommand extends AuthoringCommand
{
    private const array ACTIONS = ['setup', 'status'];

    #[\Override]
    protected $signature = 'yubikey {action=setup : setup or status} {--serial= : Only the YubiKey with this serial number} {--slot= : Only this slot (1-20)}';

    #[\Override]
    protected $description = 'Save your YubiKey (age-plugin-yubikey) or age identity for reading vault keys; show what is set up';

    #[\Override]
    protected function perform(): int
    {
        $action = (string) $this->argument('action');

        return match ($action) {
            'setup' => $this->setup(),
            'status' => $this->status(),
            default => $this->unknownAction($action),
        };
    }

    private function unknownAction(string $action): int
    {
        $this->components->error(sprintf('Unknown action "%s". Valid actions: %s.', OutputSafe::message($action), implode(', ', self::ACTIONS)));

        return self::FAILURE;
    }

    private function setup(): int
    {
        if (Age::find() === null) {
            throw new VaultException('The "age" binary is not installed: https://github.com/FiloSottile/age#installation');
        }

        if (YubikeyPlugin::find() === null) {
            throw new VaultException('age-plugin-yubikey is not installed: https://github.com/str4d/age-plugin-yubikey#installation (it also needs the YubiKey smart card service, e.g. pcscd on Linux).');
        }

        $serial = $this->intOption('serial', 1, null);
        $slot = $this->intOption('slot', 1, 20);
        $narrowed = $serial !== null || $slot !== null;
        $plugin = new YubikeyPlugin;
        $identities = new AgeIdentities(UserConfig::ignoringDotenv(app()->environmentFilePath()));

        $found = $plugin->identities($serial, $slot);
        $interactive = $this->input->isInteractive();

        if ($found === []) {
            if (! $interactive) {
                throw new VaultException($this->noIdentityMessage($narrowed, false));
            }

            $this->components->warn($this->noIdentityMessage($narrowed, true));

            if (! $this->askToRunWizard()) {
                $this->components->info('Nothing was saved.');

                return self::FAILURE;
            }

            $this->runWizard($plugin);
            $found = $plugin->identities($serial, $slot);

            if ($found === []) {
                throw new VaultException('Still no age identity found on a connected YubiKey. Nothing was saved.');
            }
        }

        $stored = array_map(static fn (AgeIdentity $entry): string => $entry->identity, $identities->entries());

        if ($interactive && array_filter($found, static fn (YubikeyIdentity $i): bool => ! in_array($i->identity, $stored, true)) !== []) {
            $selected = $this->askSelection($found, $stored);
        } elseif ($interactive || count($found) === 1) {
            // nothing new to choose from when interactive: report "already saved" and succeed, like the non-interactive run
            $selected = $found;
        } else {
            throw new VaultException(sprintf("Several age identities were found; pass --serial and --slot to pick one:\n%s", implode("\n", array_map(fn (YubikeyIdentity $i): string => '  '.$this->describe($i), $found))));
        }

        if ($selected === []) {
            $this->components->warn('Nothing selected, nothing was saved.');

            return self::FAILURE;
        }

        foreach ($selected as $identity) {
            $added = $identities->add($identity->identity, $identity->label(), $identity->recipient);
            $this->components->info(sprintf('%s: %s.', $identity->label(), $added ? 'saved' : 'already saved, left as it is'));
        }

        $this->newLine();
        $this->line('Identity file: '.OutputSafe::message((string) $identities->path()));

        $recipients = array_values(array_unique(array_filter(array_map(static fn (YubikeyIdentity $i): ?string => $i->recipient, $selected))));

        if ($recipients !== []) {
            $this->line('Send this recipient'.(count($recipients) > 1 ? 's' : '').' to the vault admin (a public value, safe to share):');

            foreach ($recipients as $recipient) {
                $this->line('  '.OutputSafe::message($recipient));
            }

            $this->newLine();
            $this->line('The admin grants access per environment with:');

            $granted = [];

            foreach ($selected as $identity) {
                if ($identity->recipient !== null && ! in_array($identity->recipient, $granted, true)) {
                    $granted[] = $identity->recipient;
                    $this->line(sprintf('  config-vault access add <env> %s %s', OutputSafe::message($identity->label()), OutputSafe::message($identity->recipient)));
                }
            }

            $this->line('(environments without vault/{env}.recipients.json: config-vault keys <env> --rewrap --wrap-age=<every recipient>)');
        }

        return self::SUCCESS;
    }

    private function status(): int
    {
        $identities = new AgeIdentities(UserConfig::ignoringDotenv(app()->environmentFilePath()));
        $path = $identities->path();
        $entries = $identities->entries();

        $this->components->twoColumnDetail('Identity file', $path !== null ? OutputSafe::message($path) : 'unknown (set XDG_CONFIG_HOME or HOME)');
        $this->components->twoColumnDetail('Exists', $path !== null && is_file($path) ? 'yes' : 'no');

        if ($path !== null && is_file($path) && PHP_OS_FAMILY !== 'Windows') {
            $mode = (int) (fileperms($path) & 0777);

            if (($mode & 0177) !== 0) {
                $this->components->warn(sprintf('%s has mode %04o; it holds private keys, make it 0600 (chmod 600).', OutputSafe::message($path), $mode));
            }
        }

        $this->newLine();
        $this->line('Stored identities: '.($entries === [] ? 'none' : (string) count($entries)));

        $hasPlugin = false;

        foreach ($entries as $entry) {
            [$kind, $isPlugin] = $this->kind($entry->identity);
            $hasPlugin = $hasPlugin || $isPlugin;
            $this->components->twoColumnDetail(
                OutputSafe::message($entry->name ?? '(unnamed)').' ['.$kind.']',
                $entry->recipient !== null ? OutputSafe::message($entry->recipient) : 'recipient unknown',
            );
        }

        $this->newLine();
        $age = Age::find();
        $plugin = YubikeyPlugin::find();
        $this->components->twoColumnDetail('age', $age ?? 'not installed');
        $this->components->twoColumnDetail('age-plugin-yubikey', $plugin ?? 'not installed');

        if ($age === null) {
            $this->components->warn('The "age" binary is missing: config-vault cannot read {env}.decrypt.key.age or signing.key.age (https://github.com/FiloSottile/age#installation).');
        }

        if ($hasPlugin && $plugin === null) {
            $this->components->warn('A YubiKey identity is stored but age-plugin-yubikey is not on PATH: age stops with an error instead of trying your other identities (https://github.com/str4d/age-plugin-yubikey#installation).');
        }

        $directory = $this->vault()->directory();
        $envelopes = [];

        foreach (glob($directory.'/*.decrypt.key.age') ?: [] as $file) {
            $env = substr(basename($file), 0, -strlen('.decrypt.key.age'));

            if ($env !== 'default' && Vault::isValidName($env)) {
                $envelopes[] = $env;
            }
        }

        sort($envelopes);
        $signing = KeyTarget::signing($this->vault());
        $hasSigning = is_file($signing->envelopePath());

        if ($envelopes !== [] || $hasSigning) {
            $this->newLine();

            if ($envelopes !== []) {
                $this->line('Environments with an age-wrapped key in '.OutputSafe::message($directory).': '.implode(', ', array_map(OutputSafe::message(...), $envelopes)));
            }

            if ($hasSigning) {
                $this->line('The signing key is age-wrapped in '.OutputSafe::message($directory).' (signing.key.age).');
            }

            if ($entries === []) {
                $this->components->warn('No identity is stored yet: run `config-vault yubikey setup` to read them.');
            }

            $own = [];

            foreach ($entries as $entry) {
                if ($entry->recipient !== null) {
                    $own[] = $entry->recipient;
                }
            }

            foreach ($envelopes as $env) {
                $this->line('  '.OutputSafe::message($env).': '.$this->manifestStatus(KeyTarget::env($this->vault(), $env), $own));
            }

            if ($hasSigning) {
                $this->line('  the signing key: '.$this->manifestStatus($signing, $own));
            }
        }

        return self::SUCCESS;
    }

    /**
     * Whether the recipients manifest of the key lists one of the recipients of the stored identities. Reads the
     * manifest only: never the envelope, never the token.
     *
     * @param  list<string>  $own  recipients of the locally stored identities
     */
    private function manifestStatus(KeyTarget $target, array $own): string
    {
        try {
            $manifest = $this->access()->find($target);
        } catch (VaultException) {
            return 'invalid recipients manifest (run `config-vault check`)';
        }

        if ($manifest === null) {
            return 'no recipients manifest';
        }

        $listed = [];

        foreach ($manifest->all() as $name => $recipient) {
            if (in_array($recipient, $own, true)) {
                $listed[] = '"'.OutputSafe::message($name).'"';
            }
        }

        return $listed === []
            ? 'managed, none of your identities is listed (only those with a known recipient are compared)'
            : 'managed, you are listed as '.implode(', ', $listed);
    }

    /** @return array{string, bool} human kind and whether it needs a plugin binary */
    private function kind(string $identity): array
    {
        if (str_starts_with($identity, YubikeyPlugin::IDENTITY_PREFIX)) {
            return ['YubiKey', true];
        }

        if (str_starts_with($identity, 'AGE-SECRET-KEY-1')) {
            return ['age X25519', false];
        }

        if (preg_match('/^AGE-PLUGIN-([A-Z0-9]+)-1/', $identity, $m) === 1) {
            return ['plugin '.strtolower($m[1]), true];
        }

        return ['other', false];
    }

    private function intOption(string $name, int $min, ?int $max): ?int
    {
        $value = $this->option($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || preg_match('/^\d+$/', $value) !== 1 || (int) $value < $min || ($max !== null && (int) $value > $max)) {
            throw new VaultException(sprintf('--%s must be a number%s.', $name, $max !== null ? sprintf(' from %d to %d', $min, $max) : ''));
        }

        return (int) $value;
    }

    private function noIdentityMessage(bool $narrowed, bool $canOffer): string
    {
        $what = $narrowed ? 'No age identity matches --serial/--slot on the connected YubiKeys' : 'No age identity found on a connected YubiKey (is it plugged in? is the smart card service running?)';

        return $canOffer
            ? $what.'.'
            : $what.'. Create one by running `age-plugin-yubikey` in a terminal (its setup wizard), then run this command again.';
    }

    private function describe(YubikeyIdentity $identity): string
    {
        return OutputSafe::clean(sprintf(
            'YubiKey %d slot %d: %s (PIN %s, touch %s): --serial=%d --slot=%d',
            $identity->serial,
            $identity->slot,
            $identity->name ?? 'unnamed',
            $identity->pinPolicy ?? '?',
            $identity->touchPolicy ?? '?',
            $identity->serial,
            $identity->slot,
        ));
    }

    /**
     * @param  list<YubikeyIdentity>  $found
     * @param  list<string>  $stored  identity lines already in identities.txt
     * @return list<YubikeyIdentity> the chosen ones; empty on an empty choice or Ctrl+C
     */
    private function askSelection(array $found, array $stored): array
    {
        $options = [];
        $defaults = [];

        foreach ($found as $index => $identity) {
            $saved = in_array($identity->identity, $stored, true);
            $label = OutputSafe::clean(sprintf(
                'YubiKey %d, slot %d: %s (PIN %s, touch %s)%s',
                $identity->serial,
                $identity->slot,
                $identity->name ?? 'unnamed',
                $identity->pinPolicy ?? '?',
                $identity->touchPolicy ?? '?',
                $saved ? ' [already saved]' : '',
            ));
            $options['k'.$index] = $label;

            if (! $saved) {
                $defaults[] = 'k'.$index;
            }
        }

        try {
            $chosen = $this->prompt(fn (): array => $this->chooseIdentities($options, $defaults));
        } catch (TuiCancelled) {
            $this->components->warn('Cancelled, nothing was saved.');

            return [];
        }

        return array_values(array_map(static fn (string $key): YubikeyIdentity => $found[(int) substr($key, 1)], array_values($chosen)));
    }

    /**
     * @param  array<string, string>  $options
     * @param  list<string>  $defaults
     * @return list<string> chosen keys
     */
    protected function chooseIdentities(array $options, array $defaults): array
    {
        return array_map(strval(...), multiselect('Which identities should be saved for reading vault keys?', $options, $defaults, hint: 'Space selects, Enter confirms, Ctrl+C cancels.'));
    }

    protected function askToRunWizard(): bool
    {
        try {
            return $this->prompt(static fn (): bool => confirm('Run the age-plugin-yubikey setup wizard now (it can generate an identity on the token)?', true));
        } catch (TuiCancelled) {
            return false;
        }
    }

    /** Runs the plugin's wizard on the user's terminal; a seam for tests. */
    protected function runWizard(YubikeyPlugin $plugin): void
    {
        $plugin->interactiveSetup();
    }

    /**
     * Ctrl+C in a prompt throws TuiCancelled instead of ending the process.
     *
     * @template T
     *
     * @param  \Closure(): T  $ask
     * @return T
     */
    private function prompt(\Closure $ask): mixed
    {
        Prompt::cancelUsing(static fn () => throw new TuiCancelled);

        try {
            return $ask();
        } finally {
            Prompt::cancelUsing(null);
        }
    }
}
