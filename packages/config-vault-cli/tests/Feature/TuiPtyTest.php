<?php

declare(strict_types=1);

use Tests\Tui\Pty;

/*
 * `config-vault tui` as a user runs it: the entry script of this checkout on a real pseudo-terminal in a seeded project. The same
 * open and reveal scenarios run against the PHAR in PharTest.php. Frames position the cursor at every blank, so the tests wait for
 * single words only.
 */

beforeEach(function (): void {
    if (($reason = Pty::unavailable()) !== null) {
        $this->markTestSkipped($reason);
    }
});

it('opens, shows the seeded variables and quits with the terminal restored', function (): void {
    tuiOpenScenario(null);
});

it('edits a plain value and saves it to the vault file', function (): void {
    $exit = tuiPtyScenario(null, ['tui'], function (Pty $pty, $project): void {
        expect($project->read('vault/dev.env'))->toContain('FOO=bar');

        $pty->waitFor('SECRET');
        // FOO in dev: the cell panel, its first entry "Change the plain value", the field cleared and filled; outside a field every
        // key waits for the screen to show the previous one (a read that mixes keys is dropped)
        tuiPtyKeys($pty, "\e[C");
        $pty->waitFor('dev:');
        tuiPtyKeys($pty, "\r");
        $pty->waitFor('plain');
        tuiPtyKeys($pty, "\r");
        $pty->waitFor('Value');
        tuiPtyKeys($pty, "\x15", 'b', 'a', 'z', "\r");
        $pty->waitFor('pending');
        tuiPtyKeys($pty, 's');
        $pty->waitFor('Review');
        tuiPtyKeys($pty, "\r");
        $pty->waitFor('changes?');
        tuiPtyKeys($pty, "\e[B");
        $pty->waitFor('2/2');
        tuiPtyKeys($pty, "\r");
        $pty->waitFor('Saved:');
        tuiPtyKeys($pty, 'q');

        expect($pty->wait(20))->toBe(0)
            ->and($project->read('vault/dev.env'))->toContain('FOO=baz')
            ->and($project->read('vault/dev.env'))->not->toContain('FOO=bar');
    });

    expect($exit)->toBe(0);
});

it('reveals a secret with --reveal, hides it again and quits', function (): void {
    tuiRevealScenario(null);
});
