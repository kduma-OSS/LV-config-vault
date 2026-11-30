<?php

declare(strict_types=1);

use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\RecipientsEditor;
use KDuma\ConfigVault\VaultException;

it('renders a stable manifest sorted by name with the hash of the envelope', function (): void {
    $recipients = Recipients::fromMap(['zed' => 'age1zzz', 'alice' => 'age1aaa', 'ten' => 'age1ten']);

    expect(RecipientsEditor::render($recipients, "envelope\r\ncontent\n"))
        ->toBe(json_encode(['version' => 1, 'envelope_sha256' => hash('sha256', "envelope\ncontent\n"), 'recipients' => ['alice' => 'age1aaa', 'ten' => 'age1ten', 'zed' => 'age1zzz']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
});

it('rejects a duplicate name, an unknown name and the last recipient when changing', function (): void {
    $set = Recipients::fromMap(['a' => 'age1aaa', 'b' => 'age1bbb']);

    expect(fn () => RecipientsEditor::with($set, 'a', 'age1ccc'))->toThrow(VaultException::class, 'already exists')
        ->and(fn () => RecipientsEditor::with($set, 'c', 'age1bbb'))->toThrow(VaultException::class, 'already listed')
        ->and(fn () => RecipientsEditor::without($set, 'zzz'))->toThrow(VaultException::class, 'no recipient named')
        ->and(fn () => RecipientsEditor::without(RecipientsEditor::without($set, 'a'), 'b'))->toThrow(VaultException::class, 'last recipient')
        ->and(array_keys(RecipientsEditor::with($set, 'c', 'age1ccc')->all()))->toBe(['a', 'b', 'c'])
        ->and(array_keys(RecipientsEditor::without($set, 'a')->all()))->toBe(['b']);
});

it('does not renumber or merge names when adding to a set', function (): void {
    $set = RecipientsEditor::with(Recipients::fromMap(['alice' => 'age1aaa', 'bob' => 'age1bbb']), 'carol', 'age1ccc');

    expect($set->all())->toBe(['alice' => 'age1aaa', 'bob' => 'age1bbb', 'carol' => 'age1ccc'])
        ->and(fn () => RecipientsEditor::with($set, '0', 'age1zzz'))->toThrow(VaultException::class, 'invalid recipient name');
});
