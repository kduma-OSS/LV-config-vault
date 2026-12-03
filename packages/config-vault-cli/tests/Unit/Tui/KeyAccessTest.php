<?php

declare(strict_types=1);

use App\Editor\PromptBroker;
use App\Tui\KeyAccess;
use App\Tui\Screen;
use Tests\Tui\Browser as B;
use Tests\Tui\FakeTty;
use Tests\Tui\FakeUnlockTarget;

afterEach(function (): void {
    // the Screen and its tick closures form a cycle holding every frame drawn: free them now
    gc_collect_cycles();
});

/*
 * App\Tui\KeyAccess on its own: a Screen on a FakeTty and a fake UnlockTarget whose key command is a shell string. The in-editor path
 * runs the job without a plugin (the command just prints); the terminal path needs no broker.
 */

/**
 * @param  list<string|null|Closure>  $script
 *
 * @param-out int $touched
 *
 * @return array{0: bool|Throwable, 1: FakeTty}
 */
function access(array $script, FakeUnlockTarget $target, bool $broker = false, ?int &$touched = null): array
{
    $tty = new FakeTty($script);
    $tty->start();
    $touches = 0;
    $access = new KeyAccess(new Screen($tty), static fn ($t): string => 'Unlocking '.$t->displayName().' on the terminal.', static function () use (&$touches): void {
        $touches++;
    }, $broker ? null : static fn (): ?PromptBroker => null);

    try {
        $result = $access->acquire($target);
    } finally {
        $access->shutdown();
        $touched = $touches;
    }

    return [$result, $tty];
}

/** Ticks of the script that give a background job time to end. */
function waitTicks(int $n = 30): array
{
    return array_fill(0, $n, static fn () => usleep(60_000));
}

it('returns true at once when the key is there or its source does not prompt', function (): void {
    $known = new FakeUnlockTarget('a', 'echo k');
    $known->key = 'k';

    expect(access([], $known)[0])->toBeTrue()
        ->and(access([], new FakeUnlockTarget('b', 'echo k', null))[0])->toBeTrue()
        ->and($known->starts)->toBe(0);
});

it('runs a key command on the normal screen with the hint of the target, memoizes the key and touches the TTL', function (): void {
    $target = new FakeUnlockTarget('dev', 'echo secret-key', name: 'environment "dev"');
    [$result, $tty] = access([], $target, touched: $touched);

    expect($result)->toBeTrue()
        ->and($target->key)->toBe('secret-key')
        ->and($target->starts)->toBe(1)->and($target->completes)->toBe(1)
        ->and($touched)->toBe(1)
        ->and($tty->suspends())->toBe(1)
        ->and($tty->printed())->toBe("Unlocking environment \"dev\" on the terminal.\nThis can take up to 30 seconds; press Ctrl+C to cancel.\n");
});

it('keeps the failure of a key command readable until Enter, then Back returns false and the key stays unknown', function (): void {
    $target = new FakeUnlockTarget('dev', 'exit 3', name: 'the signing key');
    [$result, $tty] = access([B::ENTER, B::ENTER], $target, touched: $touched);

    expect($result)->toBeFalse()
        ->and($target->key)->toBeNull()
        ->and($target->completes)->toBe(0)
        ->and($touched)->toBe(0)
        ->and($tty->printed())->toContain("\nVault: the fake command for the signing key failed (3).\nPress Enter to return to the editor.")
        ->and(implode("\n", $tty->screen()))->toContain('Key for dev');
});

it('runs the command again only when Retry is chosen', function (): void {
    $target = new FakeUnlockTarget('dev', 'test -f '.escapeshellarg(sys_get_temp_dir().'/vault-ka-'.($id = bin2hex(random_bytes(4)))).' && echo ok || { touch '.escapeshellarg(sys_get_temp_dir().'/vault-ka-'.$id).'; exit 1; }');

    try {
        [$result] = access([B::ENTER, B::UP, B::ENTER], $target);
    } finally {
        @unlink(sys_get_temp_dir().'/vault-ka-'.$id);
    }

    expect($result)->toBeTrue()
        ->and($target->starts)->toBe(2)
        ->and($target->key)->toBe('ok');
});

it('cancels a key command with Ctrl+C on the normal screen and reports it', function (): void {
    $target = new FakeUnlockTarget('dev', 'sleep 20');
    $tty = new FakeTty([B::ENTER, B::ENTER]);
    $tty->start();
    $started = microtime(true);
    $access = new KeyAccess(new Screen($tty), static fn ($t): string => 'hint', null, static fn (): ?PromptBroker => null);
    $tty->onSuspend(static function (FakeTty $t): void {
        $t->interrupt();
    });
    $result = $access->acquire($target);

    expect($result)->toBeFalse()
        ->and(microtime(true) - $started)->toBeLessThan(10)
        ->and($tty->printed())->toContain('Vault: resolving the private key for the fake key was cancelled with Ctrl+C.')
        ->and($target->completes)->toBe(0);
});

it('unlocks in the editor through a job when the target prompts through the envelope and a broker can be made', function (): void {
    $target = new FakeUnlockTarget('signing.key', 'sleep 0.3; echo the-key', 'envelope', 'the signing key');
    [$result, $tty] = access(waitTicks(), $target, broker: true, touched: $touched);

    expect($result)->toBeTrue()
        ->and($target->key)->toBe('the-key')
        ->and($target->starts)->toBe(1)
        ->and($target->environments[0])->not->toBe([]) // the broker's variables
        ->and($tty->suspends())->toBe(0)
        ->and($tty->printed())->toBe('')
        ->and($touched)->toBe(1)
        ->and(implode("\n", array_map(static fn ($f) => implode("\n", $f->lines()), $tty->frames())))->toContain('Unlocking signing.key');
});

it('shows a failed job in the editor and returns false on Back, with nothing memoized', function (): void {
    $target = new FakeUnlockTarget('dev', 'sleep 0.3; exit 4', 'envelope', 'environment "dev"');
    [$result, $tty] = access([...waitTicks(), B::ENTER], $target, broker: true);

    expect($result)->toBeFalse()
        ->and($target->key)->toBeNull()
        ->and($target->completes)->toBe(0)
        ->and($tty->suspends())->toBe(0)
        ->and(implode("\n", array_map(static fn ($f) => implode("\n", $f->lines()), $tty->frames())))->toContain('Retry');
});

it('cancels the job of the editor panel with Esc: the command is stopped and the key stays unknown', function (): void {
    $target = new FakeUnlockTarget('signing.key', 'sleep 20', 'envelope', 'the signing key');
    $started = microtime(true);
    [$result, $tty] = access([null, null, ...B::ESC], $target, broker: true);

    expect($result)->toBeFalse()
        ->and(microtime(true) - $started)->toBeLessThan(10)
        ->and($target->key)->toBeNull()
        ->and($target->completes)->toBe(0)
        ->and($tty->suspends())->toBe(0);
});

it('hands the terminal over with Ctrl+T from the editor panel', function (): void {
    $target = new FakeUnlockTarget('dev', 'echo k2', 'envelope');
    [$result, $tty] = access([null, "\x14"], $target, broker: true);

    expect($result)->toBeTrue()
        ->and($tty->suspends())->toBe(1)
        ->and($target->key)->toBe('k2');
});
