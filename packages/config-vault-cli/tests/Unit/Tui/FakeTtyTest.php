<?php

declare(strict_types=1);

use App\Tui\Frame;
use Tests\Tui\FakeTty;

it('plays the script, then closes the input instead of hanging', function (): void {
    $tty = new FakeTty(['a', null, fn (FakeTty $t) => $t->resize(100, 30), 'b'], idleReads: 2);

    expect($tty->read(0.1))->toBe('a')
        ->and($tty->read(0.1))->toBeNull()
        ->and($tty->size())->toBe([80, 24])
        ->and($tty->read(0.1))->toBeNull()
        ->and($tty->size())->toBe([100, 30])
        ->and($tty->read(0.1))->toBe('b')
        ->and($tty->read(0.1))->toBeNull()
        ->and($tty->closed())->toBeFalse()
        ->and($tty->read(0.1))->toBeNull()
        ->and($tty->closed())->toBeTrue();

    expect(function () use ($tty): void {
        for ($i = 0; $i < 1000; $i++) {
            $tty->read(0.1);
        }
    })->toThrow(LogicException::class, 'script exhausted');
});

it('records every frame drawn', function (): void {
    $tty = new FakeTty;
    $tty->start();

    foreach (['first', 's3cret', 'last'] as $text) {
        $frame = new Frame(10, 2);
        $frame->put(0, 0, $text);
        $tty->draw($frame);
    }

    expect($tty->frames())->toHaveCount(3)
        ->and($tty->screen())->toBe(['last      ', '          '])
        ->and($tty->transcript())->toContain('s3cret');
});

it('records suspends and printed text, and triggers the interrupt callback', function (): void {
    $tty = new FakeTty;
    $tty->start();
    $interrupted = 0;
    $tty->onSuspend(fn (FakeTty $t) => $t->interrupt());

    $result = $tty->suspend(function () use ($tty): string {
        $tty->print("PIN prompt\n");

        return 'done';
    }, function () use (&$interrupted): void {
        $interrupted++;
    });

    expect($result)->toBe('done')
        ->and($interrupted)->toBe(1)
        ->and($tty->suspends())->toBe(1)
        ->and($tty->invalidations())->toBe(1)
        ->and($tty->printed())->toBe("PIN prompt\n")
        ->and(fn () => $tty->print('on the TUI screen'))->toThrow(LogicException::class)
        ->and(fn () => $tty->interrupt())->toThrow(LogicException::class);
});

it('reads a line, re-applies the cooked mode and ends a line wait on interrupt or the end of the script, only while suspended', function (): void {
    $tty = new FakeTty([null, "\r", fn (FakeTty $t) => $t->interrupt(), 'left']);
    $tty->start();

    $tty->suspend(function () use ($tty): void {
        $tty->cooked();
        $tty->readLine(); // skips the tick, takes "\r"
        $tty->readLine(); // the closure presses Ctrl+C
        $tty->readLine(); // takes "left"
        expect($tty->closed())->toBeFalse();
        $tty->readLine(); // the script is used up: the input counts as closed
    });

    expect($tty->lines())->toBe(2)
        ->and($tty->cookeds())->toBe(1)
        ->and($tty->closed())->toBeTrue()
        ->and($tty->interruptible())->toBeTrue()
        ->and(fn () => $tty->readLine())->toThrow(LogicException::class);

    $tty->cooked(); // outside suspend(): nothing

    expect($tty->cookeds())->toBe(1);
});

it('refuses interrupt() on a terminal without signals, as Ctrl+C would have ended PHP', function (): void {
    $tty = new FakeTty(interruptible: false);
    $tty->start();

    expect($tty->interruptible())->toBeFalse()
        ->and(fn () => $tty->suspend(fn () => $tty->interrupt()))->toThrow(LogicException::class);
});
