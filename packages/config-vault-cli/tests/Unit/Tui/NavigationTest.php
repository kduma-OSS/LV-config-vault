<?php

declare(strict_types=1);

use App\Tui\Navigation;
use App\Tui\PendingChanges;
use Tests\Tui\TuiVault;

afterEach(fn () => TuiVault::cleanup());

it('groups rows by section in the matrix order, queue-only sections last, all-digit names and sections as strings', function (): void {
    $matrix = TuiVault::matrix(TuiVault::make(['default.env' => "123=a\n# == 0 ==\n456=b\n# == Mail ==\nMAIL=c\n"]));
    $queue = new PendingChanges;
    $queue->enqueue(['op' => 'set', 'column' => 'default', 'name' => 'NEW', 'value' => 'x', 'mode' => 'literal', 'section' => 'Queued']);
    $queue->enqueue(['op' => 'set', 'column' => 'default', 'name' => '789', 'value' => 'x', 'mode' => 'literal', 'section' => '0']);
    $nav = new Navigation;

    expect($nav->rows($matrix, $queue))->toBe([
        ['header' => true, 'name' => ''],
        ['header' => false, 'name' => '123'],
        ['header' => true, 'name' => '0'],
        ['header' => false, 'name' => '456'],
        ['header' => false, 'name' => '789'],
        ['header' => true, 'name' => 'Mail'],
        ['header' => false, 'name' => 'MAIL'],
        ['header' => true, 'name' => 'Queued'],
        ['header' => false, 'name' => 'NEW'],
    ])->and($nav->names($matrix, $queue))->toBe(['123', '456', '789', 'MAIL', 'NEW']);
});

it('starts with all columns and the first cell, narrows to default + one environment and its variants', function (): void {
    $matrix = TuiVault::matrix(TuiVault::sample());
    $queue = new PendingChanges;
    $nav = new Navigation;
    $nav->reconcile($matrix, $queue);
    $ids = static fn (): array => array_map(static fn ($c): string => $c->id, $nav->columns($matrix));

    expect($nav->name)->toBe('API_TOKEN')->and($nav->column)->toBe('default')
        ->and($ids())->toBe(['default', 'production', 'staging', 'staging.web']);

    $nav->shownAll = false;
    $nav->shownEnv = 'staging';
    expect($ids())->toBe(['default', 'staging', 'staging.web']);
});

it('clears the cursor when nothing is shown and finds it again when rows come back', function (): void {
    $matrix = TuiVault::matrix(TuiVault::sample());
    $queue = new PendingChanges;
    $nav = new Navigation;
    $nav->reconcile($matrix, $queue);
    $nav->moveRow($matrix, $queue, 3);
    $nav->moveColumn($matrix, $queue, 2);
    expect($nav->name)->toBe('EMPTY')->and($nav->column)->toBe('staging');

    $nav->missingIn = 'staging.web';
    $nav->reconcile($matrix, $queue);
    expect($nav->name)->toBeNull()->and($nav->column)->toBeNull()
        ->and($nav->emptyMessage())->toBe('No variable is missing in staging.web.');

    $nav->moveRow($matrix, $queue, 1);
    expect($nav->name)->toBeNull();

    $nav->missingIn = null;
    $nav->reconcile($matrix, $queue);
    expect($nav->name)->toBe('EMPTY')->and($nav->column)->toBe('staging')
        ->and($nav->emptyMessage())->toBe('The vault has no variables yet.');

    // a filter column that no longer exists is dropped
    $nav->missingIn = 'gone';
    $nav->reconcile($matrix, $queue);
    expect($nav->missingIn)->toBeNull();
});

it('lands on a queued variable when selected and ignores names that are not shown', function (): void {
    $matrix = TuiVault::matrix(TuiVault::sample());
    $queue = new PendingChanges;
    $queue->enqueue(['op' => 'set', 'column' => 'staging', 'name' => 'NEW_VAR', 'value' => '1', 'mode' => 'literal']);
    $nav = new Navigation;
    $nav->select($matrix, $queue, 'NEW_VAR', 'staging');
    expect($nav->name)->toBe('NEW_VAR')->and($nav->column)->toBe('staging');

    $nav->select($matrix, $queue, 'NOPE');
    expect($nav->name)->toBe('NEW_VAR');
});
