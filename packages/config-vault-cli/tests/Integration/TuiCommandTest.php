<?php

declare(strict_types=1);

use App\Editor\SigningSession;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Signing\SignaturePolicy;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Integration\VaultTestTuiCommand;
use Tests\Tui\Browser as B;
use Tests\Tui\FakeTty;
use Tests\Tui\TuiSession as S;

require_once __DIR__.'/VaultCommandTestCase.php';
require_once __DIR__.'/AgeHelpers.php';
require_once __DIR__.'/VaultTestTuiCommand.php';

/*
 * The wiring of the tui command: preconditions, options, the terminal lifecycle and the exit codes, on a scripted terminal
 * (Tests\Tui\FakeTty). What the editor does with keys is tested in tests/Unit/Tui; here only that the command connects the parts.
 */

const TUI_SECRET = 'tui-existing-secret-7d41';

const TUI_HINT = 'Resolving the private key for staging… the terminal or YubiKey may ask for a PIN or touch.';

beforeEach(function (): void {
    vaultTestSetup();
    VaultTestTuiCommand::reset();
    app(Kernel::class)->registerCommand(new VaultTestTuiCommand);
});
afterEach(function (): void {
    VaultTestTuiCommand::reset();
    Env::getRepository()->clear('VAULT_DECRYPTION_KEY_COMMAND_STAGING');
    vaultTestTeardown();
});

/** staging with keys, a plain value, a secret and a section; returns the key pair. */
function tuiSeed(): KeyPair
{
    $pair = vaultTestKeys('staging');
    $vault = app(Vault::class);
    file_put_contents(vaultTestDir().'/default.env', "# == App ==\nAPP_NAME=Vault\n\n\n# == Mail ==\n");
    file_put_contents(vaultTestDir().'/staging.env', "# == Mail ==\nMAIL_HOST=smtp.example.com\nAPI_TOKEN=".$vault->encrypt('staging', 'API_TOKEN', TUI_SECRET)."\n");

    return $pair;
}

/** Puts a scripted terminal under the command; the script is made with the keys helper of the editor tests. */
function tuiTerminal(string|Closure|array|null ...$script): FakeTty
{
    $keys = new S(vaultTestDir());
    $items = [];

    foreach ($script as $item) {
        $items = [...$items, ...(is_array($item) ? $item : [$item])];
    }

    return VaultTestTuiCommand::$fake = new FakeTty(array_map(static fn ($i) => $i instanceof Closure ? $i($keys) : $i, $items), 120, 30);
}

/** A script item (for tuiTerminal()) that stores the screen at that moment in $into. */
function tuiSnap(?string &$into): Closure
{
    return static function () use (&$into): Closure {
        return static function (FakeTty $tty) use (&$into): void {
            $into = implode("\n", array_map(rtrim(...), $tty->screen()));
        };
    };
}

/** @return list<string|null> */
function tuiOpen(string $name, string $column): array
{
    return (new S(vaultTestDir()))->open($name, $column);
}

/** Keys that reveal API_TOKEN in staging. */
function tuiRevealKeys(): array
{
    return [...tuiOpen('API_TOKEN', 'staging'), ...S::choose('Reveal')];
}

/**
 * Runs the command with an output that records whether the terminal was still in the TUI mode when something was written.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string, 2: list<bool>} exit code, output, and for every write whether the terminal was started
 */
function tuiRun(array $options = [], ?FakeTty $tty = null): array
{
    $writes = [];
    $output = new class($tty ?? VaultTestTuiCommand::$fake, $writes) extends BufferedOutput
    {
        /** @param  list<bool>  $writes */
        public function __construct(private readonly ?FakeTty $tty, private array &$writes)
        {
            parent::__construct();
        }

        #[Override]
        protected function doWrite(string $message, bool $newline): void
        {
            $this->writes[] = $this->tty?->started() ?? false;
            parent::doWrite($message, $newline);
        }
    };
    $code = Artisan::call('tui', $options, $output);

    return [$code, $output->fetch(), $writes];
}

it('is registered as tui with --reveal and --key-ttl', function (): void {
    $definition = Artisan::all()['tui']->getDefinition();

    expect(array_keys(Artisan::all()))->toContain('tui')
        ->and($definition->hasOption('reveal'))->toBeTrue()
        ->and($definition->getOption('reveal')->acceptValue())->toBeFalse()
        ->and($definition->getOption('key-ttl')->getDefault())->toBe('5')
        ->and($definition->hasOption('no-mouse'))->toBeTrue()
        ->and($definition->getOption('no-mouse')->acceptValue())->toBeFalse()
        ->and($definition->hasOption('mouse'))->toBeFalse()
        ->and($definition->hasOption('no-sign'))->toBeTrue()
        ->and($definition->getOption('no-sign')->acceptValue())->toBeFalse();
});

it('starts with mouse reporting on and says once how to select text', function (): void {
    tuiSeed();
    $first = null;
    $tty = tuiTerminal(tuiSnap($first), S::QUIT);

    [$code] = tuiRun();

    expect($code)->toBe(0)
        ->and($tty->mouseSwitches())->toBe([true])
        ->and($first)->toContain('Mouse on: hold Shift (Option on macOS) to select text, M turns it off.')
        ->and($first)->toContain('Tab menu', 'q quit');
});

it('starts without mouse reporting with --no-mouse until M turns it on', function (): void {
    tuiSeed();
    $first = $toggled = null;
    $tty = tuiTerminal(tuiSnap($first), 'M', tuiSnap($toggled), S::QUIT);

    [$code] = tuiRun(['--no-mouse' => true]);

    expect($code)->toBe(0)
        ->and($tty->mouseSwitches())->toBe([true])
        ->and($first)->not->toContain('Mouse on')->toContain('Enter open')
        ->and($toggled)->toContain('Mouse on: hold Shift (Option on macOS) to select text.');
});

it('ignores clicks with --no-mouse: they are never typed and never select', function (): void {
    tuiSeed();
    $last = null;
    $tty = tuiTerminal("\e[<0;5;6M\e[<0;5;6m", "\e[<0;5;6M\e[<0;5;6m", "\e[<65;5;5M", tuiSnap($last), S::QUIT);

    [$code] = tuiRun(['--no-mouse' => true]);

    expect($code)->toBe(0)->and($tty->mouseSwitches())->toBe([])
        ->and($last)->toContain('APP_NAME in default: Vault')->not->toContain('<0;')->not->toContain('5;6');
});

it('refuses without a terminal and never touches it', function (): void {
    tuiSeed();
    VaultTestTuiCommand::$tty = false;
    $tty = tuiTerminal();

    [$code, $output] = tuiRun();

    expect($code)->toBe(1)->and($output)->toContain('The terminal UI needs an interactive terminal (TTY).')
        ->and($tty->started())->toBeFalse()->and($tty->frames())->toBe([]);
});

it('refuses on Windows before anything else and never touches the terminal or a key', function (): void {
    tuiSeed();
    app()->forgetInstance(KeyResolver::class);
    VaultTestTuiCommand::$windows = true;
    $tty = tuiTerminal();

    [$code, $output] = tuiRun(['--reveal' => true]);

    expect($code)->toBe(1)->and($output)->toContain('The terminal UI is not supported on Windows; use `config-vault edit`.')
        ->and($tty->started())->toBeFalse()->and($tty->frames())->toBe([])
        ->and(app()->resolved(KeyResolver::class))->toBeFalse();
});

it('refuses without a vault', function (): void {
    $tty = tuiTerminal();

    [$code, $output] = tuiRun();

    expect($code)->toBe(1)->and($output)->toContain('No vault in')->and($tty->started())->toBeFalse();
});

it('refuses on a system that cannot drive a terminal', function (): void {
    tuiSeed();
    VaultTestTuiCommand::$supported = false;
    $tty = tuiTerminal();

    [$code, $output] = tuiRun();

    expect($code)->toBe(1)
        ->and($output)->toContain('The terminal UI needs a POSIX terminal with stty. Use `config-vault edit` (the editor in the browser) instead.')->not->toContain('Windows')
        ->and($tty->started())->toBeFalse()->and($tty->frames())->toBe([]);
});

it('rejects an invalid --key-ttl before any key is looked up', function (string $value): void {
    tuiSeed();
    app()->forgetInstance(KeyResolver::class);
    $tty = tuiTerminal();

    [$code, $output] = tuiRun(['--reveal' => true, '--key-ttl' => $value]);

    expect($code)->toBe(1)->and($output)->toContain('--key-ttl must be a whole number of minutes between 1 and 1440.')
        ->and(app()->resolved(KeyResolver::class))->toBeFalse()->and($tty->started())->toBeFalse();
})->with(['0', '1441', 'abc', '9223372036854775807']);

it('validates --key-ttl without --reveal as well', function (): void {
    tuiSeed();
    tuiTerminal();

    [$code, $output] = tuiRun(['--key-ttl' => '0']);

    expect($code)->toBe(1)->and($output)->toContain('--key-ttl must be');
});

it('runs a whole session: edit a value, review, save, quit', function (): void {
    tuiSeed();
    $tty = tuiTerminal(
        [...tuiOpen('MAIL_HOST', 'staging'), ...S::choose('plain value'), S::CTRL_U, 'smtp.changed.test', B::ENTER],
        S::SAVE, B::ENTER, S::YES, S::QUIT,
    );

    [$code, $output, $writes] = tuiRun();

    expect($code)->toBe(0)
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->toContain('MAIL_HOST=smtp.changed.test')
        ->and($tty->started())->toBeFalse()
        ->and($tty->transcript())->toContain('MAIL_HOST', 'Saved: staging.env')->not->toContain(TUI_SECRET)
        ->and($output)->not->toContain(TUI_SECRET);
});

it('never resolves a private key without --reveal and offers no reveal action', function (): void {
    tuiSeed();
    app()->forgetInstance(KeyResolver::class);
    $tty = tuiTerminal(tuiOpen('API_TOKEN', 'staging'), S::QUIT);

    tuiRun();

    expect(app()->resolved(KeyResolver::class))->toBeFalse()
        ->and($tty->transcript())->toContain('API_TOKEN')->not->toContain('Reveal')->not->toContain(TUI_SECRET);
});

it('reveals with a plain key in a frame, never prints the value and leaves cleanly', function (): void {
    $pair = tuiSeed();
    unlink(vaultTestDir().'/staging.decrypt.key');
    Env::getRepository()->set('VAULT_DECRYPTION_KEY_STAGING', $pair->secretKey());
    $tty = tuiTerminal(tuiRevealKeys(), B::ENTER, S::QUIT);

    try {
        [$code, $output] = tuiRun(['--reveal' => true]);
    } finally {
        Env::getRepository()->clear('VAULT_DECRYPTION_KEY_STAGING');
    }

    expect($code)->toBe(0)
        ->and($tty->transcript())->toContain(TUI_SECRET)
        ->and($tty->suspends())->toBe(0)
        ->and($tty->started())->toBeFalse()
        ->and($output)->not->toContain(TUI_SECRET)
        ->and($tty->printed())->not->toContain(TUI_SECRET)
        ->and(app(KeyResolver::class)->isResolved('staging'))->toBeFalse();
});

it('reveals through a key command: leaves the screen once, prints the hint', function (): void {
    $pair = tuiSeed();
    Env::getRepository()->set('VAULT_DECRYPTION_KEY_COMMAND_STAGING', 'echo '.escapeshellarg($pair->secretKey()));
    $tty = tuiTerminal(tuiRevealKeys(), B::ENTER, S::QUIT);

    [$code] = tuiRun(['--reveal' => true]);

    expect($code)->toBe(0)
        ->and($tty->suspends())->toBe(1)
        ->and($tty->printed())->toContain(TUI_HINT)
        ->and($tty->transcript())->toContain(TUI_SECRET)
        ->and(app(KeyResolver::class)->isResolved('staging'))->toBeFalse();
});

it('reveals through the age envelope in the editor\'s unlock panel, without leaving the screen', function (): void {
    $pair = tuiSeed();
    unlink(vaultTestDir().'/staging.decrypt.key');
    // a stand-in age that prints the key at once and asks nothing: the panel only shows the job running, then the value follows
    vaultTestEnvelope('staging', $pair);
    $shown = static fn (): Closure => S::waitFor('Enter/Esc: hide');
    $tty = tuiTerminal(tuiRevealKeys(), $shown, B::ENTER, tuiRevealKeys(), B::ENTER, S::QUIT);

    [$code, $output] = tuiRun(['--reveal' => true]);

    expect($code)->toBe(0)
        ->and($tty->suspends())->toBe(0)
        ->and($tty->printed())->toBe('')
        ->and($tty->transcript())->toContain('Unlocking staging')
        ->and($tty->transcript())->toContain(TUI_SECRET)
        ->and($output)->not->toContain(TUI_SECRET)
        ->and(vaultTestAgeCalls())->toBe(1)
        ->and(app(KeyResolver::class)->isResolved('staging'))->toBeFalse();
});

it('discards on a second Ctrl+C after the terminal is restored and exits 0', function (): void {
    tuiSeed();
    $before = file_get_contents(vaultTestDir().'/staging.env');
    $tty = tuiTerminal(
        [...tuiOpen('MAIL_HOST', 'staging'), ...S::choose('plain value'), S::CTRL_U, 'x', B::ENTER],
        B::CTRL_C, B::CTRL_C, B::CTRL_C,
    );

    [$code, $output, $writes] = tuiRun();

    expect($code)->toBe(0)
        ->and($output)->toContain('1 pending change(s) were discarded.')
        ->and($writes)->not->toBe([])->and(in_array(true, $writes, true))->toBeFalse()
        ->and($tty->started())->toBeFalse()
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->toBe($before);
});

it('reports closed input after the terminal is restored and exits 1', function (): void {
    tuiSeed();
    $before = file_get_contents(vaultTestDir().'/staging.env');
    $tty = tuiTerminal([...tuiOpen('MAIL_HOST', 'staging'), ...S::choose('plain value'), S::CTRL_U, 'x', B::ENTER]);

    [$code, $output, $writes] = tuiRun();

    expect($code)->toBe(1)
        ->and($output)->toContain('Input closed; 1 pending change(s) were discarded, nothing was written.')
        ->and(in_array(true, $writes, true))->toBeFalse()
        ->and($tty->started())->toBeFalse()
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->toBe($before);
});

it('restores the terminal before it prints the error of an exception in the session', function (): void {
    tuiSeed();
    VaultTestTuiCommand::$beforeSave = static fn () => throw new RuntimeException('disk exploded');
    $tty = tuiTerminal(
        [...tuiOpen('MAIL_HOST', 'staging'), ...S::choose('plain value'), S::CTRL_U, 'x', B::ENTER],
        S::SAVE, B::ENTER, S::YES, S::QUIT,
    );

    [$code, $output, $writes] = tuiRun();

    expect($code)->toBe(1)
        ->and($output)->toContain('Vault: unexpected error (RuntimeException')
        ->and($writes)->not->toBe([])->and(in_array(true, $writes, true))->toBeFalse()
        ->and($tty->started())->toBeFalse();
});

/** Signing set up: a key and a trust anchor in the environment, staging signed before the editor opens. */
function tuiSigning(): SigningKey
{
    $key = SigningKey::generate();
    Env::getRepository()->set('VAULT_SIGNING_KEY', $key->seed());
    Env::getRepository()->set('VAULT_SIGNING_PUBLIC_KEYS', $key->publicKey());
    $session = SigningSession::fromContainer(app(Vault::class));
    $session->sign(['staging'], [...array_map(static fn (array $state): string => (string) $state['sha256'], $session->states())], confirmReview: true);

    return $key;
}

/** Keys that change MAIL_HOST in staging and save it. */
function tuiSaveKeys(): array
{
    return [...tuiOpen('MAIL_HOST', 'staging'), ...S::choose('plain value'), S::CTRL_U, 'smtp.changed.test', B::ENTER, S::SAVE, B::ENTER, ...S::YES];
}

it('signs by default, without --reveal: the offer after a save signs staging and no private key is resolved', function (): void {
    tuiSeed();
    $key = tuiSigning();
    app()->forgetInstance(KeyResolver::class);
    $tty = tuiTerminal(tuiSaveKeys(), B::ENTER, S::QUIT);

    [$code, $output] = tuiRun();

    expect($code)->toBe(0)
        ->and($tty->transcript())->toContain('staging is now unsigned. Sign now? [Y/n]')
        ->and($tty->transcript())->toContain('Signed staging as '.substr($key->keyId(), 0, 8).' — Commit vault/staging.sig')
        ->and(SigningSession::fromContainer(app(Vault::class))->states()['staging']['good'])->toBeTrue()
        ->and(app()->resolved(KeyResolver::class))->toBeFalse()
        ->and(VaultTestTuiCommand::$accesses)->toHaveCount(1)
        ->and($output)->not->toContain($key->seed());
});

it('does not sign with --no-sign: no offer, no footer state, no key access', function (): void {
    tuiSeed();
    tuiSigning();
    $tty = tuiTerminal(tuiSaveKeys(), S::SIGN, S::QUIT);

    [$code] = tuiRun(['--no-sign' => true]);

    expect($code)->toBe(0)
        ->and($tty->transcript())->toContain('Saved: staging.env')->and($tty->transcript())->toContain('Signing is off')
        ->and($tty->transcript())->not->toContain('Sign now?')->not->toContain('unsigned:')
        ->and(VaultTestTuiCommand::$accesses)->toBe([])
        ->and(SigningSession::fromContainer(app(Vault::class))->states()['staging']['good'])->toBeFalse();
});

it('shares one key access between the reveal and the signing: one job slot for every key', function (): void {
    $pair = tuiSeed();
    tuiSigning();
    unlink(vaultTestDir().'/staging.decrypt.key');
    Env::getRepository()->set('VAULT_DECRYPTION_KEY_STAGING', $pair->secretKey());
    tuiTerminal(tuiRevealKeys(), B::ENTER, tuiSaveKeys(), B::ENTER, S::QUIT);

    [$code] = tuiRun(['--reveal' => true]);

    expect($code)->toBe(0)
        ->and(VaultTestTuiCommand::$accesses)->toHaveCount(1)
        ->and(SigningSession::fromContainer(app(Vault::class))->states()['staging']['good'])->toBeTrue();

    // --reveal alone (signing off) uses the same single access for the reveal
    VaultTestTuiCommand::reset();
    app(Kernel::class)->registerCommand(new VaultTestTuiCommand);
    tuiTerminal(S::QUIT);
    tuiRun(['--reveal' => true, '--no-sign' => true]);

    expect(VaultTestTuiCommand::$accesses)->toHaveCount(1);
});

it('says that signing is off when the signing session cannot be built, instead of running without it silently', function (): void {
    tuiSeed();
    app()->bind(SignaturePolicy::class, static fn () => throw new VaultException('Vault: VAULT_SIGNATURE_MODE is invalid.'));
    $tty = tuiTerminal(S::SIGN, S::QUIT);

    [$code, $output] = tuiRun();

    expect($code)->toBe(0)
        ->and($tty->transcript())->toContain('Signing is off: Vault: VAULT_SIGNATURE_MODE is invalid.')
        ->and($output)->toContain('Signing is off: Vault: VAULT_SIGNATURE_MODE is invalid.')
        ->and(VaultTestTuiCommand::$accesses)->toBe([]);
});
