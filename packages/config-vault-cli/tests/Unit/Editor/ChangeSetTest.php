<?php

declare(strict_types=1);

use App\Editor\Change;
use App\Editor\ChangeSet;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-cs-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    file_put_contents($this->dir.'/default.env', "A=1\n");
    file_put_contents($this->dir.'/production.env', "A=2\n");
    file_put_contents($this->dir.'/production.web.env', "A=3\n");
    file_put_contents($this->dir.'/staging.public.key', KeyPair::generate()->publicKey());
    $this->vault = new Vault($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

it('parses typed changes with their files', function (): void {
    $set = ChangeSet::parse([
        ['op' => 'set', 'column' => 'production.web', 'name' => 'X', 'value' => 'v', 'section' => ' Mail ', 'after' => 'A'],
        ['op' => 'set', 'column' => 'staging', 'name' => 'S', 'value' => 's', 'mode' => 'secret'],
        ['op' => 'remove', 'column' => 'default', 'name' => 'A'],
    ], $this->vault);
    [$first, $second, $third] = $set->all();

    expect($set)->toHaveCount(3)
        ->and($first->file)->toBe('production.web.env')
        ->and($first->env)->toBe('production')
        ->and($first->mode)->toBe(Change::LITERAL)
        ->and($first->section)->toBe('Mail')
        ->and($first->after)->toBe('A')
        ->and($second->file)->toBe('staging.env')
        ->and($second->mode)->toBe(Change::SECRET)
        ->and($third->op)->toBe(Change::REMOVE)
        ->and($third->env)->toBeNull();
});

it('rejects invalid changes', function (mixed $changes): void {
    expect(fn () => ChangeSet::parse($changes, $this->vault))->toThrow(VaultException::class);
})->with([
    'not a list' => [['op' => 'set']],
    'empty' => [[]],
    'string item' => [['x']],
    'unknown op' => [[['op' => 'drop', 'column' => 'default', 'name' => 'A']]],
    'missing op' => [[['column' => 'default', 'name' => 'A']]],
    'unknown field' => [[['op' => 'remove', 'column' => 'default', 'name' => 'A', 'value' => 'x']]],
    'unknown column' => [[['op' => 'remove', 'column' => 'nope', 'name' => 'A']]],
    'variant file that does not exist' => [[['op' => 'set', 'column' => 'staging.web', 'name' => 'A', 'value' => '1']]],
    'column not a string' => [[['op' => 'remove', 'column' => 5, 'name' => 'A']]],
    'lower case name' => [[['op' => 'remove', 'column' => 'default', 'name' => 'a']]],
    'value missing' => [[['op' => 'set', 'column' => 'default', 'name' => 'A']]],
    'value not a string' => [[['op' => 'set', 'column' => 'default', 'name' => 'A', 'value' => 1]]],
    'bad mode' => [[['op' => 'set', 'column' => 'default', 'name' => 'A', 'value' => '1', 'mode' => 'x']]],
    'default secret' => [[['op' => 'set', 'column' => 'default', 'name' => 'A', 'value' => '1', 'mode' => 'secret']]],
    'vite secret' => [[['op' => 'set', 'column' => 'production', 'name' => 'VITE_A', 'value' => '1', 'mode' => 'secret']]],
    'mix secret' => [[['op' => 'set', 'column' => 'production', 'name' => 'MIX_A', 'value' => '1', 'mode' => 'secret']]],
    'plain vault prefix' => [[['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => 'vault:x']]],
    'expression vault prefix' => [[['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => 'vault:x', 'mode' => 'expression']]],
    'bad section' => [[['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => '1', 'section' => 'a == b']]],
    'blank section' => [[['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => '1', 'section' => '  ']]],
    'bad after' => [[['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => '1', 'after' => 'x y']]],
    'section not a string' => [[['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => '1', 'section' => 3]]],
]);

it('allows a VITE_ name as a plain value and never repeats values in messages', function (): void {
    expect(ChangeSet::parse([['op' => 'set', 'column' => 'production', 'name' => 'VITE_A', 'value' => '1']], $this->vault))->toHaveCount(1);

    try {
        ChangeSet::parse([['op' => 'set', 'column' => 'production', 'name' => 'VITE_A', 'value' => 'topsecret-value', 'mode' => 'secret']], $this->vault);
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain('topsecret-value');
    }
});

it('judges secrets by the public prefixes of vault/config.json', function (): void {
    $secret = fn (string $name) => ChangeSet::parse([['op' => 'set', 'column' => 'staging', 'name' => $name, 'value' => 'x', 'mode' => 'secret']], $this->vault);

    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_", "PUSHER_"]}}');
    expect(fn () => $secret('PUSHER_X'))->toThrow(VaultException::class, 'PUSHER_X would be public');

    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_"]}}');
    expect($secret('MIX_X'))->toHaveCount(1);
});

it('parses layer note changes: one line of text, null to remove, normalised, in any column', function (): void {
    $set = ChangeSet::parse([
        ['op' => 'comment', 'column' => 'default', 'name' => 'A', 'comment' => "  hello world \t "],
        ['op' => 'comment', 'column' => 'production.web', 'name' => 'A', 'comment' => null],
        ['op' => 'comment', 'column' => 'staging', 'name' => 'A', 'comment' => ''],
    ], $this->vault);
    [$first, $second, $third] = $set->all();

    expect($first->op)->toBe(Change::COMMENT)
        ->and($first->comment)->toBe('hello world')
        ->and($first->file)->toBe('default.env')
        ->and($second->comment)->toBeNull()
        ->and($second->file)->toBe('production.web.env')
        ->and($third->comment)->toBeNull();
});

it('rejects invalid comment changes without repeating the comment', function (array $item): void {
    try {
        ChangeSet::parse([['op' => 'comment', 'column' => 'default', 'name' => 'A', ...$item]], $this->vault);
        $this->fail('expected an exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain('TOPSECRET');
    }
})->with([
    'missing' => [[]],
    'not a string' => [['comment' => 5]],
    'section header' => [['comment' => '== TOPSECRET ==']],
    'control character' => [['comment' => "TOPSECRET\x01"]],
    'too many lines' => [['comment' => str_repeat("TOPSECRET\n", 25)]],
    'several lines' => [['comment' => "TOPSECRET\nTOPSECRET"]],
    'unknown field' => [['comment' => 'x', 'value' => 'TOPSECRET']],
]);
