<?php

declare(strict_types=1);

use App\Commands\TuiCancelled;
use App\Keys\RecipientsEditor;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Vault;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use Tests\Integration\VaultTestYubikeyCommand;

require_once __DIR__.'/VaultCommandTestCase.php';
require_once __DIR__.'/VaultTestYubikeyCommand.php';

const YK_ID_1 = 'AGE-PLUGIN-YUBIKEY-1QQQQQQQQQQQQQQQQQ1';
const YK_ID_2 = 'AGE-PLUGIN-YUBIKEY-1PPPPPPPPPPPPPPPPP2';
const YK_REC_1 = 'age1yubikey1qaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const YK_REC_2 = 'age1yubikey1qbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

function ykBlock(int $serial, int $slot, string $identity, string $recipient): string
{
    return "#       Serial: {$serial}, Slot: {$slot}\n#         Name: age identity {$serial}{$slot}\n#      Created: Mon, 01 Jan 2024 00:00:00 +0000\n#   PIN policy: Once   (A PIN is required once per session, if set)\n# Touch policy: Always (A physical touch is required for every decryption)\n#    Recipient: {$recipient}\n{$identity}\n\n";
}

/** The fake age-plugin-yubikey: prints id-*.txt (filtered by --serial/--slot), fails when "fail" exists, no arguments = wizard. */
function ykPlugin(): string
{
    $bin = vaultTestDir().'-bin';

    if (! is_dir($bin)) {
        mkdir($bin, 0777, true);
        putenv('PATH='.$bin.':'.getenv('PATH'));
    }

    file_put_contents($bin.'/age-plugin-yubikey', <<<SH
#!/bin/sh
echo "\$@" >> {$bin}/plugin-calls
[ -f {$bin}/fail ] && { echo "Error: no PC/SC service" >&2; exit 1; }
serial="*"; slot="*"
while [ \$# -gt 0 ]; do
  case "\$1" in --serial) serial="\$2"; shift;; --slot) slot="\$2"; shift;; esac
  shift
done
for f in {$bin}/id-\$serial-\$slot.txt; do [ -f "\$f" ] && cat "\$f"; done
echo "Generated identities for slots. If you intended to select a slot, use --slot." >&2
exit 0
SH);
    chmod($bin.'/age-plugin-yubikey', 0755);

    if (! is_file($bin.'/age')) {
        file_put_contents($bin.'/age', "#!/bin/sh\nexit 0\n");
        chmod($bin.'/age', 0755);
    }

    return $bin;
}

function ykToken(int $serial, int $slot, string $identity, string $recipient): void
{
    file_put_contents(ykPlugin()."/id-{$serial}-{$slot}.txt", ykBlock($serial, $slot, $identity, $recipient));
}

function ykIdentitiesPath(): string
{
    return $GLOBALS['vault_test_isolation']['config'].'/config-vault/identities.txt';
}

/** PATH without anything that provides age, for the "missing binary" cases (only the standard tools are kept). */
function ykPathWithout(string ...$names): void
{
    $bin = vaultTestDir().'-bin';
    mkdir($bin, 0777, true);

    foreach (['sh', 'cat', 'echo'] as $tool) {
        $real = trim((string) shell_exec('command -v '.$tool));

        if ($real !== '' && ! is_file($bin.'/'.$tool)) {
            symlink($real, $bin.'/'.$tool);
        }
    }

    putenv('PATH='.$bin);

    foreach ($names as $name) {
        file_put_contents($bin.'/'.$name, "#!/bin/sh\nexit 0\n");
        chmod($bin.'/'.$name, 0755);
    }
}

beforeEach(function (): void {
    vaultTestSetup();
    VaultTestYubikeyCommand::$wizard = null;
    VaultTestYubikeyCommand::$choose = null;
    VaultTestYubikeyCommand::$wizardRuns = 0;
    app(Kernel::class)->registerCommand(new VaultTestYubikeyCommand);
});
afterEach(function (): void {
    VaultTestYubikeyCommand::$wizard = null;
    VaultTestYubikeyCommand::$choose = null;
    vaultTestTeardown();
});

it('registers yubikey', function (): void {
    expect(array_keys(Artisan::all()))->toContain('yubikey');
});

it('saves the only identity without asking in non-interactive mode and prints the recipient', function (): void {
    ykToken(111, 1, YK_ID_1, YK_REC_1);

    $this->artisan('yubikey', ['--no-interaction' => true])
        ->expectsOutputToContain('yubikey-111-slot1: saved.')
        ->expectsOutputToContain('Identity file: '.ykIdentitiesPath())
        ->expectsOutputToContain('config-vault access add <env> yubikey-111-slot1 '.YK_REC_1)
        ->expectsOutputToContain('(environments without vault/{env}.recipients.json: config-vault keys <env> --rewrap --wrap-age=<every recipient>)')
        ->assertSuccessful();

    expect(file_get_contents(ykIdentitiesPath()))->toBe("# name: yubikey-111-slot1\n# recipient: ".YK_REC_1."\n".YK_ID_1."\n");
    expect(fileperms(ykIdentitiesPath()) & 0777)->toBe(0600);
});

it('keeps the first identity when a second token is added and treats a duplicate as a no-op', function (): void {
    ykToken(111, 1, YK_ID_1, YK_REC_1);
    $this->artisan('yubikey', ['--no-interaction' => true])->assertSuccessful();

    unlink(ykPlugin().'/id-111-1.txt');
    ykToken(222, 2, YK_ID_2, YK_REC_2);
    $this->artisan('yubikey', ['--no-interaction' => true])->expectsOutputToContain(YK_REC_2)->assertSuccessful();

    $content = file_get_contents(ykIdentitiesPath());
    expect($content)->toContain(YK_ID_1)->toContain(YK_ID_2)->and(substr_count($content, YK_ID_2))->toBe(1);

    $before = $content;
    $this->artisan('yubikey', ['--no-interaction' => true])
        ->expectsOutputToContain('yubikey-222-slot2: already saved, left as it is.')
        ->expectsOutputToContain(YK_REC_2)
        ->assertSuccessful();
    expect(file_get_contents(ykIdentitiesPath()))->toBe($before);
});

it('offers every detected identity, marks saved ones and saves the chosen', function (): void {
    ykToken(111, 1, YK_ID_1, YK_REC_1);
    ykToken(222, 2, YK_ID_2, YK_REC_2);
    $this->artisan('yubikey', ['--no-interaction' => true, '--serial' => '111'])->assertSuccessful();

    $seen = null;
    VaultTestYubikeyCommand::$choose = function (array $options, array $defaults) use (&$seen): array {
        $seen = [$options, $defaults];

        return array_keys($options);
    };

    $this->artisan('yubikey')
        ->expectsOutputToContain('yubikey-111-slot1: already saved, left as it is.')
        ->expectsOutputToContain('yubikey-222-slot2: saved.')
        ->assertSuccessful();

    expect(array_values($seen[0]))->toHaveCount(2)
        ->and($seen[0]['k0'])->toContain('[already saved]')
        ->and($seen[0]['k1'])->not->toContain('already saved')
        ->and($seen[1])->toBe(['k1']);
    expect(substr_count(file_get_contents(ykIdentitiesPath()), YK_ID_1))->toBe(1);
});

it('pre-selects the unsaved identities in the real multiselect', function (): void {
    ykToken(111, 1, YK_ID_1, YK_REC_1);
    ykToken(222, 2, YK_ID_2, YK_REC_2);
    Prompt::fake([Key::ENTER]);

    expect(Artisan::call('yubikey'))->toBe(0);
    expect(file_get_contents(ykIdentitiesPath()))->toContain(YK_ID_1)->toContain(YK_ID_2);

    $before = file_get_contents(ykIdentitiesPath());
    Prompt::fake([]); // both are saved now: nothing to choose, so no prompt is shown
    expect(Artisan::call('yubikey'))->toBe(0);
    expect(Artisan::output())->toContain('already saved, left as it is');
    expect(file_get_contents(ykIdentitiesPath()))->toBe($before);
});

it('exits 0 on an interactive re-run when everything is already saved, without asking', function (): void {
    ykToken(111, 1, YK_ID_1, YK_REC_1);
    $this->artisan('yubikey', ['--no-interaction' => true])->assertSuccessful();
    $before = file_get_contents(ykIdentitiesPath());

    VaultTestYubikeyCommand::$choose = static fn (): array => throw new LogicException('nothing to choose, must not ask');

    $this->artisan('yubikey')
        ->expectsOutputToContain('yubikey-111-slot1: already saved, left as it is.')
        ->assertSuccessful();
    $this->artisan('yubikey', ['--no-interaction' => true])->assertSuccessful();

    expect(file_get_contents(ykIdentitiesPath()))->toBe($before);
});

it('writes nothing when the selection is empty or cancelled', function (): void {
    ykToken(111, 1, YK_ID_1, YK_REC_1);

    VaultTestYubikeyCommand::$choose = fn (): array => [];
    $this->artisan('yubikey')->expectsOutputToContain('Nothing selected, nothing was saved.')->assertFailed();
    expect(file_exists(ykIdentitiesPath()))->toBeFalse();

    VaultTestYubikeyCommand::$choose = static fn (): array => throw new TuiCancelled;
    $this->artisan('yubikey')->expectsOutputToContain('Cancelled, nothing was saved.')->assertFailed();
    expect(file_exists(ykIdentitiesPath()))->toBeFalse();
});

it('offers the plugin wizard when no identity is found and detects again', function (): void {
    ykPlugin();
    VaultTestYubikeyCommand::$wizard = fn () => ykToken(111, 1, YK_ID_1, YK_REC_1);
    VaultTestYubikeyCommand::$choose = fn (array $options): array => array_keys($options);
    Prompt::fake([Key::ENTER]); // the wizard question defaults to yes

    expect(Artisan::call('yubikey'))->toBe(0);
    expect(Artisan::output())->toContain('No age identity found on a connected YubiKey')->toContain('yubikey-111-slot1: saved.');
    expect(VaultTestYubikeyCommand::$wizardRuns)->toBe(1);
});

it('saves nothing when the wizard is declined or finds nothing', function (): void {
    ykPlugin();
    Prompt::fake(['n', Key::ENTER]); // No

    expect(Artisan::call('yubikey'))->toBe(1);
    expect(Artisan::output())->toContain('Nothing was saved.');
    expect(VaultTestYubikeyCommand::$wizardRuns)->toBe(0);

    Prompt::fake([Key::ENTER]); // Yes, but the wizard creates nothing

    expect(Artisan::call('yubikey'))->toBe(1);
    expect(Artisan::output())->toContain('Still no age identity found');
    expect(VaultTestYubikeyCommand::$wizardRuns)->toBe(1);
    expect(file_exists(ykIdentitiesPath()))->toBeFalse();
});

it('fails with instructions when no device is connected in non-interactive mode', function (): void {
    ykPlugin(); // plugin present, empty output, exit 0

    expect(Artisan::call('yubikey', ['--no-interaction' => true]))->toBe(1);
    expect(Artisan::output())->toContain('No age identity found on a connected YubiKey')->toContain('Create one by running `age-plugin-yubikey` in a terminal');
    expect(file_exists(ykIdentitiesPath()))->toBeFalse();
});

it('reports a failing plugin with its message', function (): void {
    ykPlugin();
    touch(vaultTestDir().'-bin/fail');

    $this->artisan('yubikey', ['--no-interaction' => true])
        ->expectsOutputToContain('age-plugin-yubikey failed: Error: no PC/SC service.')
        ->assertFailed();
});

it('reports a missing plugin and a missing age with install links', function (): void {
    ykPathWithout('age');
    $this->artisan('yubikey', ['--no-interaction' => true])
        ->expectsOutputToContain('age-plugin-yubikey is not installed: https://github.com/str4d/age-plugin-yubikey')
        ->assertFailed();

    vaultTestRemoveTree(vaultTestDir().'-bin');
    ykPathWithout('age-plugin-yubikey');
    $this->artisan('yubikey', ['--no-interaction' => true])
        ->expectsOutputToContain('The "age" binary is not installed: https://github.com/FiloSottile/age')
        ->assertFailed();
});

it('narrows with --serial and --slot and refuses an ambiguous choice', function (): void {
    ykToken(111, 1, YK_ID_1, YK_REC_1);
    ykToken(222, 2, YK_ID_2, YK_REC_2);

    $this->artisan('yubikey', ['--no-interaction' => true])
        ->expectsOutputToContain('Several age identities were found')
        ->expectsOutputToContain('--serial=111 --slot=1')
        ->expectsOutputToContain('--serial=222 --slot=2')
        ->assertFailed();
    expect(file_exists(ykIdentitiesPath()))->toBeFalse();

    $this->artisan('yubikey', ['--no-interaction' => true, '--serial' => '222', '--slot' => '2'])->expectsOutputToContain(YK_REC_2)->assertSuccessful();
    expect(file_get_contents(ykIdentitiesPath()))->toContain(YK_ID_2)->not->toContain(YK_ID_1);
    expect(file_get_contents(vaultTestDir().'-bin/plugin-calls'))->toContain('--identity --serial 222 --slot 2');

    $this->artisan('yubikey', ['--no-interaction' => true, '--serial' => '999'])->expectsOutputToContain('No age identity matches --serial/--slot')->assertFailed();
});

it('rejects bad --serial / --slot values and unknown actions', function (): void {
    ykPlugin();
    $this->artisan('yubikey', ['--no-interaction' => true, '--slot' => '21'])->expectsOutputToContain('--slot must be a number from 1 to 20.')->assertFailed();
    $this->artisan('yubikey', ['--no-interaction' => true, '--serial' => 'x'])->expectsOutputToContain('--serial must be a number.')->assertFailed();
    $this->artisan('yubikey', ['action' => 'frobnicate'])->expectsOutputToContain('Unknown action "frobnicate". Valid actions: setup, status.')->assertFailed();
});

it('reports status without running the plugin or touching a token', function (): void {
    $bin = ykPlugin();
    mkdir(dirname(ykIdentitiesPath()), 0700, true);
    file_put_contents(ykIdentitiesPath(), "# name: yubikey-111-slot1\n# recipient: ".YK_REC_1."\n".YK_ID_1."\n\n# name: laptop\nAGE-SECRET-KEY-1SECRETSECRETSECRET\n");
    chmod(ykIdentitiesPath(), 0644);
    file_put_contents(vaultTestDir().'/staging.decrypt.key.age', "x\n");
    file_put_contents(vaultTestDir().'/production.decrypt.key.age', "x\n");

    expect(Artisan::call('yubikey', ['action' => 'status']))->toBe(0);
    $output = Artisan::output();
    expect($output)
        ->toContain(ykIdentitiesPath())
        ->toContain('mode 0644')
        ->toContain('Stored identities: 2')
        ->toContain('yubikey-111-slot1 [YubiKey]')
        ->toContain(YK_REC_1)
        ->toContain('laptop [age X25519]')
        ->toContain('recipient unknown')
        ->not->toContain('SECRETSECRET')
        ->not->toContain(YK_ID_1)
        ->toContain('Environments with an age-wrapped key')
        ->toContain('production, staging');

    expect(file_exists($bin.'/plugin-calls'))->toBeFalse();
});

it('lists the age-wrapped signing key in status, labelled as such', function (): void {
    ykPathWithout();
    mkdir(dirname(ykIdentitiesPath()), 0700, true);
    file_put_contents(ykIdentitiesPath(), "# name: yubikey-111-slot1\n# recipient: ".YK_REC_1."\n".YK_ID_1."\n");
    file_put_contents(vaultTestDir().'/signing.key.age', "x\n");

    expect(Artisan::call('yubikey', ['action' => 'status']))->toBe(0);
    expect(Artisan::output())
        ->toContain('The signing key is age-wrapped')
        ->toContain('the signing key: no recipients manifest')
        ->not->toContain('Environments with an age-wrapped key');

    $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nx\n";
    file_put_contents(vaultTestDir().'/signing.key.age', $envelope);
    file_put_contents(vaultTestDir().'/signing.key.recipients.json', RecipientsEditor::render(Recipients::fromMap(['me' => YK_REC_1]), $envelope));

    expect(Artisan::call('yubikey', ['action' => 'status']))->toBe(0);
    expect(Artisan::output())->toContain('the signing key: managed, you are listed as "me"');
});

it('warns in status when a YubiKey identity is stored but the plugin is missing', function (): void {
    ykPathWithout('age');
    mkdir(dirname(ykIdentitiesPath()), 0700, true);
    file_put_contents(ykIdentitiesPath(), "# name: yk\n".YK_ID_1."\n");
    chmod(ykIdentitiesPath(), 0600);

    $this->artisan('yubikey', ['action' => 'status'])
        ->expectsOutputToContain('age-plugin-yubikey is not on PATH')
        ->doesntExpectOutputToContain('has mode')
        ->assertSuccessful();
});

it('shows an empty status without any file', function (): void {
    ykPathWithout();

    $this->artisan('yubikey', ['action' => 'status'])
        ->expectsOutputToContain('Stored identities: none')
        ->expectsOutputToContain('The "age" binary is missing')
        ->assertSuccessful();
});

it('does not need a vault, a key or an environment (boot skips vault commands)', function (): void {
    ykToken(111, 1, YK_ID_1, YK_REC_1);
    expect(app(Vault::class)->exists())->toBeFalse();

    $this->artisan('yubikey', ['--no-interaction' => true])->assertSuccessful();
    $this->artisan('yubikey', ['action' => 'status'])->assertSuccessful();
});

it('prints one config-vault access example per saved recipient in the setup output', function (): void {
    ykToken(111, 1, YK_ID_1, YK_REC_1);
    ykToken(222, 2, YK_ID_2, YK_REC_2);
    VaultTestYubikeyCommand::$choose = fn (array $options): array => array_keys($options);

    $this->artisan('yubikey')
        ->expectsOutputToContain('config-vault access add <env> yubikey-111-slot1 '.YK_REC_1)
        ->expectsOutputToContain('config-vault access add <env> yubikey-222-slot2 '.YK_REC_2)
        ->expectsOutputToContain('(environments without vault/{env}.recipients.json: config-vault keys <env> --rewrap --wrap-age=<every recipient>)')
        ->assertSuccessful();
});

/** Stores one YubiKey identity (recipient YK_REC_1) and writes an envelope for $env, optionally with a manifest. */
function ykStatusFixture(string $env, ?Closure $manifest): void
{
    mkdir(dirname(ykIdentitiesPath()), 0700, true);
    file_put_contents(ykIdentitiesPath(), "# name: yubikey-111-slot1\n# recipient: ".YK_REC_1."\n".YK_ID_1."\n");
    chmod(ykIdentitiesPath(), 0600);
    file_put_contents(vaultTestDir()."/{$env}.decrypt.key.age", "envelope content\n");

    if ($manifest !== null) {
        file_put_contents(vaultTestDir()."/{$env}.recipients.json", $manifest());
    }
}

it('shows in status whether an environment is managed and lists you', function (): void {
    ykStatusFixture('production', fn (): string => RecipientsEditor::render(Recipients::fromMap(['krystian' => YK_REC_1, 'backup' => YK_REC_2]), "envelope content\n"));

    $this->artisan('yubikey', ['action' => 'status'])
        ->expectsOutputToContain('production: managed, you are listed as "krystian"')
        ->assertSuccessful();
});

it('shows in status that a managed environment does not list your identities', function (): void {
    ykStatusFixture('production', fn (): string => RecipientsEditor::render(Recipients::fromMap(['alice' => YK_REC_2]), "envelope content\n"));

    $this->artisan('yubikey', ['action' => 'status'])
        ->expectsOutputToContain('production: managed, none of your identities is listed (only those with a known recipient are compared)')
        ->assertSuccessful();
});

it('shows in status an environment without a recipients manifest', function (): void {
    ykStatusFixture('production', null);

    $this->artisan('yubikey', ['action' => 'status'])
        ->expectsOutputToContain('production: no recipients manifest')
        ->assertSuccessful();
});

it('shows in status an invalid recipients manifest without failing', function (): void {
    ykStatusFixture('production', fn (): string => "{\"version\": 1, \"recipients\": {}}\n");

    $this->artisan('yubikey', ['action' => 'status'])
        ->expectsOutputToContain('production: invalid recipients manifest (run `config-vault check`)')
        ->assertSuccessful();
});
