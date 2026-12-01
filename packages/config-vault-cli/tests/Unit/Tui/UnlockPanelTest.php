<?php

declare(strict_types=1);

use App\Editor\CellRevealer;
use App\Editor\KeyTtl;
use App\Editor\PromptBroker;
use App\Keys\AgeEnvelope;
use App\Keys\AgeIdentities;
use App\Keys\UserConfig;
use App\Tui\Screen;
use App\Tui\SecretReveal;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use Tests\Tui\Browser as B;
use Tests\Tui\FakeAge;
use Tests\Tui\FakeTty;
use Tests\Tui\RevealRig;
use Tests\Tui\Sgr;
use Tests\Tui\TuiSession as S;
use Tests\Tui\TuiVault;

/*
 * The unlock panel (App\Tui\UnlockView, driven by App\Tui\SecretReveal): the age envelope of staging is read by a fake `age` on PATH
 * (tests/Fixtures/age/fake-age.php) with the identity of a fake PIN-asking plugin (fake-plugin.php; the identity string selects its
 * behaviour, the right PIN is 123456) through real prompt brokers, on a FakeTty. Waiting for the background job is real time
 * (S::waitFor()).
 */

const PANEL_PIN = '123456';

const PANEL_HINT = 'Resolving the private key for %s… the terminal or YubiKey may ask for a PIN or touch.';

beforeEach(function (): void {
    FakeAge::start();
})->skip(PHP_OS_FAMILY === 'Windows');

afterEach(function (): void {
    FakeAge::stop();
    TuiVault::cleanup();
    gc_collect_cycles();
});

/**
 * A session whose staging key is only in the age envelope, read through the fake age and the fake plugin with $identity.
 *
 * @param  array<string, string>  $variables  what the resolver sees besides (e.g. a key command)
 * @param  ?Closure(): ?PromptBroker  $brokers  default: FakeAge::brokers()
 * @param  bool  $mouse  mouse reporting on (the panel draws its buttons)
 */
function panelRig(string $identity, float $sleep = 2.0, int $ttl = 300, array $variables = [], ?Closure $brokers = null, ?string $dir = null, bool $mouse = false): RevealRig
{
    $dir ??= TuiVault::sample();
    $age = FakeAge::current();
    $age->install($identity, TuiVault::pair($dir)->secretKey(), $sleep);
    file_put_contents($dir.'/staging.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");

    $keys = new KeyResolver($dir, static fn (string $name): ?string => $variables[$name] ?? null, 120);
    $keys->useEnvelope(new AgeEnvelope($dir, new AgeIdentities(new UserConfig(static fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $age->xdg() : null)), 120));
    $brokers ??= $age->brokers();

    $made = null;
    $s = new S($dir, reveal: static function (Screen $screen) use ($dir, $keys, $ttl, $brokers, &$made): Closure {
        $clock = new KeyTtl;
        $made = new SecretReveal($screen, new CellRevealer(new Vault($dir), $keys, $clock->touch(...)), $keys, $clock, $ttl, static fn (string $env): string => sprintf(PANEL_HINT, $env), $brokers);

        return $made->reveal(...);
    }, mouse: $mouse);
    $rig = new RevealRig($s, $keys, $dir);
    $rig->reveal = $made;

    return $rig;
}

/** The keys that choose Reveal in the cell panel of $name in $column. */
function panelRevealKeys(S $s, string $name = 'API_TOKEN', string $column = 'staging'): array
{
    return [...$s->open($name, $column), ...S::choose('Reveal')];
}

/** Neither the PIN nor the secret was ever drawn, except the secret in its own value view; nothing printed holds them either. */
function panelExpectClean(FakeTty $tty, string $secret = TuiVault::SECRET): void
{
    foreach ($tty->frames() as $i => $frame) {
        $text = implode("\n", $frame->lines());

        expect($text)->not->toMatch('/(?<!\d)'.PANEL_PIN.'(?!\d)/', "frame {$i}");

        if (! str_contains($text, 'Enter/Esc: hide')) {
            expect($text)->not->toContain($secret, "frame {$i}");
        }
    }

    expect($tty->printed())->not->toContain(PANEL_PIN)
        ->and($tty->printed())->not->toContain($secret);
}

it('asks the PIN in a masked field of the editor without leaving the screen, then shows the value', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN');
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), $s->snap($prompt), PANEL_PIN, $s->snap($typed), B::ENTER, S::waitFor('Enter/Esc: hide'), $s->snap($open), B::ENTER, $s->snap($closed), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->tty->suspends())->toBe(0)
        ->and($s->tty->printed())->toBe('')
        ->and($prompt)->toContain(' Unlocking staging ')
        ->and($prompt)->toContain('Enter PIN for YubiKey with serial 12345678')
        ->and($prompt)->toContain('The time limit is paused while the question waits.')
        ->and($prompt)->toContain('Enter send  Esc cancel  Ctrl+T use the terminal')
        ->and($typed)->toContain('> ••••••')
        ->and($s->tty->transcript())->toContain('Sending…') // drawn before the answer is written to the plugin
        ->and($open)->toContain(TuiVault::SECRET)
        ->and($closed)->toContain('API_TOKEN in staging was shown once and is hidden again.')
        ->and($rig->keys->isResolved('staging'))->toBeTrue()
        ->and(FakeAge::current()->runs())->toBe(1)
        ->and(FakeAge::current()->brokers)->toHaveCount(1)
        ->and(is_dir(FakeAge::current()->brokerDirectory()))->toBeFalse();
    panelExpectClean($s->tty);

    $rig->reveal->shutdown();

    expect($rig->keys->isResolved('staging'))->toBeFalse();
});

it('shows a wrong PIN with its detail and the tries left, retries only on request and keeps the warning for the next PIN', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN');
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), '000000', B::ENTER, S::waitFor('Retry'), $s->snap($failure));
    // a while of nothing typed: no new job
    $s->keys(...array_fill(0, 10, static fn () => usleep(30_000)));
    $s->keys($s->step(function () use (&$before): void {
        $before = [FakeAge::current()->runs(), count(FakeAge::current()->brokers)];
    }), B::UP, B::ENTER, S::waitFor('Enter PIN'), $s->snap($again), PANEL_PIN, B::ENTER, S::waitFor('Enter/Esc: hide'), $s->snap($open), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->tty->suspends())->toBe(0)
        ->and($failure)->toContain('reading staging.decrypt.key.age')
        ->and($failure)->toContain('Invalid PIN (2 tries remaining before it is blocked)')
        ->and($failure)->toContain('2 PIN tries remaining.')
        ->and(S::entries($failure))->toBe(['Retry', '› Back'])
        ->and($before)->toBe([1, 1])
        ->and($again)->toContain('2 PIN tries remaining.')->and($again)->toContain('Enter PIN for YubiKey')
        ->and($open)->toContain(TuiVault::SECRET)
        ->and(FakeAge::current()->runs())->toBe(2);
    panelExpectClean($s->tty);
});

it('goes back on the default choice after a failure, with the message in the status line and the key not in memory', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN');
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), '000000', B::ENTER, S::waitFor('Retry'), B::ENTER, $s->snap($back), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($back)->toContain('reading staging.decrypt.key.age')->and($back)->not->toContain('Unlocking staging')
        ->and($rig->keys->isResolved('staging'))->toBeFalse()
        ->and(FakeAge::current()->runs())->toBe(1);
});

it('offers only Back when the PIN is locked', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1LOCKED');
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), '000000', B::ENTER, S::waitFor('Back'), $s->snap($failure), B::UP, B::ENTER, $s->snap($back), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($failure)->toContain('The PIN is locked. Unblock the device (PUK) before trying again.')
        ->and($failure)->toContain('Invalid PIN (0 tries remaining before it is blocked)')
        ->and(S::entries($failure))->toBe(['› Back'])
        ->and($back)->not->toContain('Unlocking staging')
        ->and(FakeAge::current()->runs())->toBe(1);
});

it('shows the plugin message in the log and answers a confirmation with its own labels', function (bool $yes): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1MSG-CONFIRM');
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('plugged'), $s->snap($confirm));
    $s->keys(...($yes
        ? [B::ENTER, S::waitFor('Enter PIN'), $s->snap($pin), PANEL_PIN, B::ENTER, S::waitFor('Enter/Esc: hide'), B::ENTER]
        : [B::DOWN, B::ENTER, S::waitFor('Retry'), $s->snap($pin), B::ENTER]));
    $s->keys(S::QUIT);

    expect($s->run())->toBe(0)
        ->and($confirm)->toContain('age-plugin-fake: Using the fake YubiKey')
        ->and($confirm)->toContain('Please insert YubiKey with serial 12345678')
        ->and(S::entries($confirm))->toBe(['› YubiKey is plugged in', 'Skip this YubiKey'])
        ->and($confirm)->toContain('↑↓ move  Enter choose  Esc cancel  Ctrl+T use the terminal')
        ->and($s->tty->suspends())->toBe(0)
        ->and($rig->keys->isResolved('staging'))->toBe($yes)
        ->and($pin)->toContain($yes ? 'Enter PIN for YubiKey' : 'No YubiKey available');
    panelExpectClean($s->tty);
})->with(['yes' => [true], 'skip' => [false]]);

it('shows the next question of the same job when the plugin asks again', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN');
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), '12', B::ENTER, S::waitFor('too short'), $s->snap($again), PANEL_PIN, B::ENTER, S::waitFor('Enter/Esc: hide'), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($again)->toContain('PIN was too short. Enter PIN for YubiKey with serial 12345678')
        ->and($again)->toContain('> ')->and($again)->not->toContain('••')
        ->and(FakeAge::current()->brokers)->toHaveCount(1)
        ->and(FakeAge::current()->runs())->toBe(1)
        ->and($rig->keys->isResolved('staging'))->toBeTrue();
    panelExpectClean($s->tty);
});

it('asks for a touch while the plugin is silent after the PIN, then completes', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1SLOW', sleep: 2.0);
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), PANEL_PIN, B::ENTER, S::waitFor('Touch'), $s->snap($touch), S::waitFor('Enter/Esc: hide'), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($touch)->toContain('Touch your YubiKey…')
        ->and($touch)->toContain('Esc cancel  Ctrl+T use the terminal')
        ->and($rig->keys->isResolved('staging'))->toBeTrue();
    panelExpectClean($s->tty);
});

it('cancels the job with Esc: the plugin and the broker directory are gone, the queue and the cursor stay', function (string $key): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN');
    $s = $rig->s;
    $s->keys($s->open('APP_DEBUG', 'staging'), S::choose('plain value'), S::CTRL_U, '2', B::ENTER);
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), '12', $key === 'esc' ? B::ESC : B::CTRL_C, $s->snap($back), $s->step(function (S $s) use (&$state): void {
        $state = [$s->queue()->count(), $s->editor->model()->nav->name, $s->editor->model()->nav->column, is_dir(FakeAge::current()->brokerDirectory())];
    }), S::QUIT, S::YES);

    expect($s->run())->toBe(0)
        ->and($back)->toContain('Reading the private key for environment "staging" was cancelled.')
        ->and($back)->not->toContain('Unlocking staging')
        ->and($state)->toBe([1, 'API_TOKEN', 'staging', false])
        ->and(FakeAge::current()->pluginAlive())->toBeFalse()
        ->and($rig->keys->isResolved('staging'))->toBeFalse()
        ->and($s->tty->suspends())->toBe(0);
})->with(['esc' => ['esc'], 'ctrl+c' => ['ctrl+c']]);

it('lets an Esc that is still in the decoder win against the job finishing: nothing is revealed and no key is kept', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1SLOW', sleep: 2.0);
    $s = $rig->s;
    $armed = static function () use ($s): void {
        // a tick after the panel's own: it lets the plugin finish unnoticed (the panel polls before it), then the Esc is read
        $off = null;
        $off = $s->screen->onTick(static function () use ($s, &$off): void {
            while (FakeAge::current()->pluginAlive()) {
                usleep(10_000);
            }

            usleep(400_000); // age exits and writes the key
            $off();
            $s->tty->next("\e");
        });
    };
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), PANEL_PIN, B::ENTER, S::waitFor('Touch'), $armed, null, null, null, $s->snap($after), null, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($after)->toContain('Reading the private key for environment "staging" was cancelled.')
        ->and($after)->not->toContain(TuiVault::SECRET)
        ->and($s->tty->transcript())->not->toContain('Enter/Esc: hide')
        ->and($rig->keys->isResolved('staging'))->toBeFalse();
});

it('hands the terminal over with Ctrl+T: the job is cancelled and the reveal runs on the normal screen once', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN');
    $s = $rig->s;
    // on the normal screen nobody answers the fake age's question (it has no terminal): it fails, Enter, then Back
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), "\x14", B::ENTER, $s->snap($pick), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->tty->suspends())->toBe(1)
        ->and($s->tty->printed())->toContain(sprintf(PANEL_HINT, 'staging'))
        ->and($s->tty->printed())->toContain('Press Enter to return to the editor.')
        ->and($pick)->toContain('Key for staging')
        ->and(FakeAge::current()->brokers)->toHaveCount(1)
        ->and(FakeAge::current()->runs())->toBe(2);
});

it('keeps the normal screen for a key command, even with an envelope', function (): void {
    $dir = TuiVault::sample();
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN', variables: ['VAULT_DECRYPTION_KEY_COMMAND_STAGING' => 'echo '.escapeshellarg(TuiVault::pair($dir)->secretKey())], dir: $dir);
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), $s->snap($open), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($open)->toContain(TuiVault::SECRET)
        ->and($s->tty->suspends())->toBe(1)
        ->and($s->tty->printed())->toContain(sprintf(PANEL_HINT, 'staging'))
        ->and($s->tty->transcript())->not->toContain('Unlocking staging')
        ->and(FakeAge::current()->brokers)->toHaveCount(0)
        ->and(FakeAge::current()->runs())->toBe(0);
});

it('keeps the normal screen for the envelope when no prompt broker can be made', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN', brokers: static fn (): ?PromptBroker => null);
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), B::ENTER, B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->tty->suspends())->toBe(1)
        ->and($s->tty->printed())->toContain(sprintf(PANEL_HINT, 'staging'))
        ->and($s->tty->transcript())->not->toContain('Unlocking staging')
        ->and(FakeAge::current()->runs())->toBe(1);
});

it('does not drop keys after the TTL while an unlock job runs', function (): void {
    $dir = TuiVault::sample();
    TuiVault::make(['production.env' => "TOKEN={secret:production:TOKEN:prod-s3cret}\n"], dir: $dir);
    $rig = panelRig('AGE-PLUGIN-FAKE-1SLOW', sleep: 2.0, ttl: 1, variables: ['VAULT_DECRYPTION_KEY_PRODUCTION' => TuiVault::pair($dir)->secretKey()], dir: $dir);
    $s = $rig->s;
    $s->keys(panelRevealKeys($s, 'TOKEN', 'production'), $s->snap($production), B::ENTER);
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), PANEL_PIN, B::ENTER, S::waitFor('Enter/Esc: hide'), $s->step(function () use ($rig, &$during): void {
        $during = [$rig->keys->isResolved('production'), $rig->keys->isResolved('staging')];
    }), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($production)->toContain('prod-s3cret')
        ->and($during)->toBe([true, true]);
});

it('cancels the job and ends with code 1 when the input closes while the panel is open', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN');
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), '1234', static fn (FakeTty $tty) => $tty->close());

    expect($s->run())->toBe(1)
        ->and($rig->keys->isResolved('staging'))->toBeFalse()
        ->and(is_dir(FakeAge::current()->brokerDirectory()))->toBeFalse()
        ->and(FakeAge::current()->pluginAlive())->toBeFalse()
        ->and($s->tty->suspends())->toBe(0);
    panelExpectClean($s->tty);
});

// ---------- buttons (mouse on) ----------

it('sends the PIN with [ Send ] and shows the buttons of each state', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1SLOW', sleep: 2.0, mouse: true);
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), $s->snap($prompt), PANEL_PIN, Sgr::at('[ Send ]'), S::waitFor('Touch'), $s->snap($touch));
    $s->keys(S::waitFor('Enter/Esc: hide'), Sgr::at('[ Hide ]'), Sgr::at('q quit'));

    expect($s->run())->toBe(0)
        ->and($prompt)->toContain('│ [ Send ]  [ Cancel ]  [ Use the terminal ]')
        ->and($touch)->toContain('│ [ Cancel ]  [ Use the terminal ]')->and($touch)->not->toContain('[ Send ]')
        ->and($rig->keys->isResolved('staging'))->toBeTrue()
        ->and($s->tty->suspends())->toBe(0);
    panelExpectClean($s->tty);
});

it('cancels the job with [ Cancel ] as Esc does, the PIN field blanked', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN', mouse: true);
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), '12', Sgr::at('[ Cancel ]'), $s->snap($back), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($back)->toContain('Reading the private key for environment "staging" was cancelled.')
        ->and($back)->not->toContain('Unlocking staging')
        ->and(FakeAge::current()->pluginAlive())->toBeFalse()
        ->and($rig->keys->isResolved('staging'))->toBeFalse();
    panelExpectClean($s->tty);
});

it('hands the terminal over with [ Use the terminal ] as Ctrl+T does', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN', mouse: true);
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), Sgr::at('[ Use the terminal ]'), B::ENTER, $s->snap($pick), B::ENTER, S::QUIT);

    expect($s->run())->toBe(0)
        ->and($s->tty->suspends())->toBe(1)
        ->and($s->tty->printed())->toContain(sprintf(PANEL_HINT, 'staging'))
        ->and($pick)->toContain('Key for staging');
});

it('retries after a failure by a click on Retry and [ Choose ]; one click on [ Choose ] takes Back', function (): void {
    $rig = panelRig('AGE-PLUGIN-FAKE-1PIN', mouse: true);
    $s = $rig->s;
    $s->keys(panelRevealKeys($s), S::waitFor('Enter PIN'), '000000', B::ENTER, S::waitFor('Retry'), $s->snap($failure), Sgr::at('Retry'), $s->snap($selected), Sgr::at('[ Choose ]'), S::waitFor('Enter PIN'), $s->snap($again));
    $s->keys('000000', B::ENTER, S::waitFor('Retry'), Sgr::at('[ Choose ]'), $s->snap($back), S::QUIT);

    expect($s->run())->toBe(0)
        ->and($failure)->toContain('│ [ Choose ]  [ Cancel ]')
        ->and(S::entries($failure))->toBe(['Retry', '› Back'])
        ->and(S::entries($selected))->toBe(['› Retry', 'Back'])
        ->and($again)->toContain('Enter PIN for YubiKey')
        ->and($back)->not->toContain('Unlocking staging')
        ->and(FakeAge::current()->runs())->toBe(2);
    panelExpectClean($s->tty);
});
