<?php

declare(strict_types=1);

use App\Editor\KeyBusy;
use App\Editor\KeyUnlock;
use Tests\Tui\FakeUnlockTarget;

/** One KeyUnlock, one job slot, any key: two fake targets (a shell command each). */
function targetUnlock(?stdClass $counter = null): KeyUnlock
{
    return new KeyUnlock(static function () use ($counter): void {
        if ($counter !== null) {
            $counter->unlocked++;
        }
    }, static fn () => null);
}

function targetWait(KeyUnlock $unlock, string $job): array
{
    $deadline = microtime(true) + 10;

    do {
        $status = $unlock->status($job);
        usleep(30_000);
    } while ($status['state'] === KeyUnlock::RUNNING && microtime(true) < $deadline);

    return $status;
}

it('has one job slot for every key: the second key is busy while the first one runs', function (): void {
    $unlock = targetUnlock();
    $first = new FakeUnlockTarget('dev', 'sleep 20', 'envelope', 'environment "dev"');
    $second = new FakeUnlockTarget('signing.key', 'echo k', 'envelope', 'the signing key');
    $job = $unlock->begin($first);

    expect($job['env'])->toBe('dev');

    try {
        $unlock->begin($second);
        $this->fail('expected KeyBusy');
    } catch (KeyBusy $busy) {
        expect($busy->env)->toBe('dev')
            ->and($busy->getMessage())->toBe('Vault: the key of environment "dev" is being unlocked.');
    }

    // attaching to the running key gives the same job; a key that needs nothing is not blocked
    $resolved = new FakeUnlockTarget('other', 'echo k', 'envelope');
    $resolved->key = 'k';

    expect($unlock->begin($first))->toBe($job)
        ->and($unlock->begin($resolved))->toBeNull()
        ->and($second->starts)->toBe(0);

    $unlock->shutdown();
});

it('names the other key in the busy message by its display name', function (): void {
    $unlock = targetUnlock();
    $unlock->begin(new FakeUnlockTarget('signing.key', 'sleep 20', 'envelope', 'the signing key'));

    expect(fn () => $unlock->begin(new FakeUnlockTarget('dev', 'echo k', 'envelope')))
        ->toThrow(KeyBusy::class, 'Vault: the key of the signing key is being unlocked.');

    $unlock->shutdown();
});

it('completes only the target of the job and reports its label; the slot is free for the other key afterwards', function (): void {
    $counter = (object) ['unlocked' => 0];
    $unlock = targetUnlock($counter);
    $first = new FakeUnlockTarget('dev', 'echo one', 'envelope');
    $second = new FakeUnlockTarget('signing.key', 'echo two', 'envelope');
    $job = $unlock->begin($first);
    $status = targetWait($unlock, $job['job']);

    expect($status['state'])->toBe(KeyUnlock::DONE)
        ->and($status['env'])->toBe('dev')
        ->and($first->completes)->toBe(1)->and($first->key)->toBe('one')
        ->and($second->completes)->toBe(0)->and($second->starts)->toBe(0)
        ->and($counter->unlocked)->toBe(1);

    $next = $unlock->begin($second);
    $status = targetWait($unlock, $next['job']);

    expect($next['job'])->not->toBe($job['job'])
        ->and($status['env'])->toBe('signing.key')
        ->and($status['state'])->toBe(KeyUnlock::DONE)
        ->and($second->key)->toBe('two')
        ->and($first->completes)->toBe(1)
        ->and($unlock->status($job['job']))->toBeNull(); // the old job is gone once a new one began
});

it('acts on the job of the current target for status, cancel, answer and discard', function (): void {
    $unlock = targetUnlock();
    $first = new FakeUnlockTarget('dev', 'echo one', 'envelope');
    $second = new FakeUnlockTarget('signing.key', 'sleep 20', 'envelope');
    $old = $unlock->begin($first);
    targetWait($unlock, $old['job']);
    $job = $unlock->begin($second);

    expect($unlock->status($job['job'])['env'])->toBe('signing.key')
        ->and($unlock->cancel($old['job']))->toBeFalse()
        ->and($unlock->running())->toBeTrue()
        ->and($unlock->answer($old['job'], 1, ['fail' => true]))->toBeNull()
        ->and($unlock->answer($job['job'], 1, ['fail' => true]))->toBeFalse(); // no prompt outstanding

    $unlock->discard($old['job']); // not the current job: nothing forgotten
    expect($first->forgets)->toBe(0)->and($first->key)->toBe('one')
        ->and($unlock->cancel($job['job']))->toBeTrue()
        ->and($unlock->status($job['job'])['state'])->toBe(KeyUnlock::CANCELLED)
        ->and($second->completes)->toBe(0)->and($second->key)->toBeNull();
});

it('discards (forgets) only the key of the finished job', function (): void {
    $unlock = targetUnlock();
    $first = new FakeUnlockTarget('dev', 'echo one', 'envelope');
    $job = $unlock->begin($first);
    targetWait($unlock, $job['job']);
    $unlock->discard($job['job']);

    expect($first->forgets)->toBe(1)->and($first->key)->toBeNull();
});

it('shuts a running job of any target down without completing it', function (): void {
    $unlock = targetUnlock();
    $target = new FakeUnlockTarget('signing.key', 'sleep 20', 'envelope');
    $job = $unlock->begin($target);
    $unlock->shutdown();

    expect($unlock->running())->toBeFalse()
        ->and($unlock->status($job['job'])['state'])->toBe(KeyUnlock::CANCELLED)
        ->and($target->completes)->toBe(0);
});
