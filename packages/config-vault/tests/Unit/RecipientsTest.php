<?php

declare(strict_types=1);

use KDuma\ConfigVault\Age;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->file = sys_get_temp_dir().'/vault-rcp-'.bin2hex(random_bytes(4)).'.recipients.json';
});

afterEach(function (): void {
    is_file($this->file) && unlink($this->file);
});

it('renders a stable manifest sorted by name and reads it back', function (): void {
    $recipients = Recipients::fromMap(['zed' => 'age1zzz', 'alice' => 'age1aaa', 'ten' => 'age1ten']);
    file_put_contents($this->file, $recipients->render("envelope\r\ncontent\n"));

    $text = file_get_contents($this->file);
    expect($text)->toBe(json_encode(['version' => 1, 'envelope_sha256' => hash('sha256', "envelope\ncontent\n"), 'recipients' => ['alice' => 'age1aaa', 'ten' => 'age1ten', 'zed' => 'age1zzz']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

    $read = Recipients::read($this->file);
    expect(array_map(strval(...), array_keys($read->all())))->toBe(['alice', 'ten', 'zed'])
        ->and($read->envelopeSha256())->toBe(Recipients::hashOf("envelope\ncontent\n"))
        ->and($read->values())->toBe(['age1aaa', 'age1ten', 'age1zzz']);
});

it('hashes the envelope after CRLF normalisation', function (): void {
    expect(Recipients::hashOf("a\r\nb"))->toBe(Recipients::hashOf("a\nb"));
});

it('validates names, recipients and duplicates', function (array $map, string $message): void {
    expect(fn () => Recipients::fromMap($map))->toThrow(VaultException::class, $message);
})->with([
    'numeric' => [['2024' => 'age1abc'], 'invalid recipient name'],
    'upper case' => [['Alice' => 'age1abc'], 'invalid recipient name'],
    'leading dot' => [['.x' => 'age1abc'], 'invalid recipient name'],
    'space' => [['a b' => 'age1abc'], 'invalid recipient name'],
    'bad recipient' => [['a' => 'nope'], 'Invalid age recipient'],
    'empty recipient' => [['a' => ''], 'empty'],
    'duplicate recipient' => [['a' => 'age1abc', 'b' => 'age1abc'], 'already listed'],
    'none' => [[], 'at least one'],
]);

it('rejects a duplicate name, an unknown name and the last recipient when changing', function (): void {
    $set = Recipients::fromMap(['a' => 'age1aaa', 'b' => 'age1bbb']);

    expect(fn () => $set->with('a', 'age1ccc'))->toThrow(VaultException::class, 'already exists')
        ->and(fn () => $set->with('c', 'age1bbb'))->toThrow(VaultException::class, 'already listed')
        ->and(fn () => $set->without('zzz'))->toThrow(VaultException::class, 'no recipient named')
        ->and(fn () => $set->without('a')->without('b'))->toThrow(VaultException::class, 'last recipient')
        ->and(array_keys($set->with('c', 'age1ccc')->all()))->toBe(['a', 'b', 'c'])
        ->and($set->sameSet(['age1bbb', 'age1aaa']))->toBeTrue()
        ->and($set->sameSet(['age1bbb']))->toBeFalse();
});

it('reports a bad manifest naming the file', function (string $content, string $message): void {
    file_put_contents($this->file, $content);

    expect(fn () => Recipients::read($this->file))->toThrow(VaultException::class, basename($this->file))
        ->and(fn () => Recipients::read($this->file))->toThrow(VaultException::class, $message);
})->with([
    'not json' => ["<<<<<<< HEAD\n{}", 'not valid JSON'],
    'list' => ['[]', 'expected a JSON object'],
    'version' => ['{"version":2,"envelope_sha256":"'.str_repeat('a', 64).'","recipients":{"a":"age1a"}}', 'unsupported version'],
    'hash' => ['{"version":1,"envelope_sha256":"zz","recipients":{"a":"age1a"}}', 'envelope_sha256'],
    'recipients shape' => ['{"version":1,"envelope_sha256":"'.str_repeat('a', 64).'","recipients":["age1a"]}', 'recipients must be an object'],
    'recipient type' => ['{"version":1,"envelope_sha256":"'.str_repeat('a', 64).'","recipients":{"a":1}}', 'must be a string'],
    'bad name' => ['{"version":1,"envelope_sha256":"'.str_repeat('a', 64).'","recipients":{"A":"age1a"}}', 'invalid recipient name'],
    'duplicate recipient' => ['{"version":1,"envelope_sha256":"'.str_repeat('a', 64).'","recipients":{"a":"age1a","b":"age1a"}}', 'already listed'],
    'empty' => ['{"version":1,"envelope_sha256":"'.str_repeat('a', 64).'","recipients":{}}', 'at least one'],
]);

it('fails on a missing file', function (): void {
    expect(fn () => Recipients::read($this->file))->toThrow(VaultException::class, 'cannot read');
});

it('rejects duplicate and unknown keys that json_decode would swallow', function (string $content, string $message): void {
    file_put_contents($this->file, $content);

    expect(fn () => Recipients::read($this->file))->toThrow(VaultException::class, $message);
})->with(function (): array {
    $hash = str_repeat('a', 64);
    $head = '"version":1,"envelope_sha256":"'.$hash.'"';

    return [
        'duplicate name' => ['{'.$head.',"recipients":{"a":"age1a","a":"age1b"}}', 'duplicate key "a" in recipients'],
        'duplicate name, escaped' => ['{'.$head.',"recipients":{"a":"age1a","\\u0061":"age1b"}}', 'duplicate key "a" in recipients'],
        'duplicate recipients object' => ['{'.$head.',"recipients":{"a":"age1a"},"recipients":{"b":"age1b"}}', 'duplicate key "recipients" in top level'],
        'duplicate version' => ['{"version":1,'.$head.',"recipients":{"a":"age1a"}}', 'duplicate key "version"'],
        'unknown key' => ['{'.$head.',"recipients":{"a":"age1a"},"admins":{"x":"y"}}', 'unknown key "admins"'],
    ];
});

it('does not renumber or merge names when adding to a set', function (): void {
    $set = Recipients::fromMap(['alice' => 'age1aaa', 'bob' => 'age1bbb'])->with('carol', 'age1ccc');

    expect($set->all())->toBe(['alice' => 'age1aaa', 'bob' => 'age1bbb', 'carol' => 'age1ccc'])
        ->and(fn () => $set->with('0', 'age1zzz'))->toThrow(VaultException::class, 'invalid recipient name');
});

it('accepts only well-formed recipients', function (string $recipient, bool $valid): void {
    expect(Age::isValidRecipient($recipient))->toBe($valid);
})->with([
    ['age1abc', true],
    ['age1yubikey1abc', true],
    ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIabc', true],
    ["ssh-ed25519 AAAA\0BBB", false],
    ["ssh-ed25519 AAAA\nBBB", false],
    ['ssh-ed25519 AAAA comment', false],
    ['ssh-RSA AAAA', false],
]);
