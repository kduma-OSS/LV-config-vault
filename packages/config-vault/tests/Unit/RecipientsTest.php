<?php

declare(strict_types=1);

use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\VaultException;

/** A manifest file as `config-vault access` writes it (the writer lives in the CLI). */
function renderManifest(Recipients $recipients, string $envelope): string
{
    return json_encode([
        'version' => Recipients::VERSION,
        'envelope_sha256' => Recipients::hashOf($envelope),
        'recipients' => (object) $recipients->all(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
}

beforeEach(function (): void {
    $this->file = sys_get_temp_dir().'/vault-rcp-'.bin2hex(random_bytes(4)).'.recipients.json';
});

afterEach(function (): void {
    is_file($this->file) && unlink($this->file);
});

it('reads back a rendered manifest, sorted by name', function (): void {
    $recipients = Recipients::fromMap(['zed' => 'age1zzz', 'alice' => 'age1aaa', 'ten' => 'age1ten']);
    file_put_contents($this->file, renderManifest($recipients, "envelope\r\ncontent\n"));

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

it('compares recipient sets regardless of order', function (): void {
    $set = Recipients::fromMap(['a' => 'age1aaa', 'b' => 'age1bbb']);

    expect($set->sameSet(['age1bbb', 'age1aaa']))->toBeTrue()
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

it('accepts only well-formed recipients', function (string $recipient, bool $valid): void {
    expect(Recipients::isValidRecipient($recipient))->toBe($valid);
})->with([
    ['age1abc', true],
    ['age1yubikey1abc', true],
    ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIabc', true],
    ["ssh-ed25519 AAAA\0BBB", false],
    ["ssh-ed25519 AAAA\nBBB", false],
    ['ssh-ed25519 AAAA comment', false],
    ['ssh-RSA AAAA', false],
]);

it('asserts a list of recipients', function (): void {
    Recipients::assertRecipients(['age1abc', 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIabc']);

    expect(fn () => Recipients::assertRecipients(['age1abc', '  ']))->toThrow(VaultException::class, 'An age recipient is empty')
        ->and(fn () => Recipients::assertRecipients(['nope']))->toThrow(VaultException::class, 'Invalid age recipient: nope');
});

describe('envelope consistency, with static age envelopes (no age binary needed)', function (): void {
    beforeEach(function (): void {
        $this->fixtures = __DIR__.'/../Fixtures/recipients';
        $this->two = (string) file_get_contents($this->fixtures.'/two-recipients.age');
        $this->one = (string) file_get_contents($this->fixtures.'/one-recipient.age');
        /** @var array<string, string> $map */
        $map = json_decode((string) file_get_contents($this->fixtures.'/recipients.json'), true);
        $this->map = $map;
        $this->envelopePath = $this->fixtures.'/two-recipients.age';
        $this->manifest = fn (array $map, string $envelope): Recipients => Recipients::parse(renderManifest(Recipients::fromMap($map), $envelope), 'staging.recipients.json');
    });

    it('counts the recipient stanzas of an envelope without any key', function (): void {
        expect(Recipients::stanzaCount($this->two))->toBe(2)
            ->and(Recipients::stanzaCount($this->one))->toBe(1)
            ->and(Recipients::stanzaCount(str_replace("\n", "\r\n", $this->two)))->toBe(2)
            ->and(Recipients::stanzaCount('not an envelope'))->toBeNull()
            ->and(Recipients::stanzaCount("-----BEGIN AGE ENCRYPTED FILE-----\n!!!\n-----END AGE ENCRYPTED FILE-----\n"))->toBeNull();
    });

    it('does not count grease stanzas', function (): void {
        $header = "age-encryption.org/v1\n-> X25519 abc\nbody\n-> w-grease xyz\nbody\n--- mac\n";
        $armored = "-----BEGIN AGE ENCRYPTED FILE-----\n".chunk_split(base64_encode($header.'payload'), 64, "\n")."-----END AGE ENCRYPTED FILE-----\n";

        expect(Recipients::stanzaCount($armored))->toBe(1);
    });

    it('finds no problem when manifest and envelope agree', function (): void {
        expect(Recipients::consistencyProblem('staging', ($this->manifest)($this->map, $this->two), $this->envelopePath))->toBeNull();
    });

    it('flags a manifest-only edit: the hash is fine, the count differs, and never recommends sync', function (): void {
        $problem = Recipients::consistencyProblem('staging', ($this->manifest)($this->map + ['mallory' => 'age1mmm'], $this->two), $this->envelopePath);

        expect($problem)->toContain('wrapped for 2 recipient(s), but staging.recipients.json lists 3')->toContain('Review')
            ->not->toContain('hash mismatch')->not->toContain('config-vault access sync');
    });

    it('reports the count mismatch together with the hash mismatch and never recommends sync for it', function (): void {
        $problem = Recipients::consistencyProblem('staging', ($this->manifest)($this->map + ['mallory' => 'age1mmm'], $this->two."\n"), $this->envelopePath);

        expect($problem)->toContain('hash mismatch')->toContain('wrapped for 2 recipient(s), but staging.recipients.json lists 3')
            ->not->toContain('config-vault access sync')->toContain('Review');
    });

    it('points to sync when only the hash differs', function (): void {
        $problem = Recipients::consistencyProblem('staging', ($this->manifest)($this->map, $this->two."\n"), $this->envelopePath);

        expect($problem)->toContain('hash mismatch')->toContain('config-vault access sync')->not->toContain('lists 3');
    });

    it('reports a missing envelope and points to the CLI', function (): void {
        expect(Recipients::consistencyProblem('staging', Recipients::fromMap($this->map), $this->fixtures.'/nope.age'))
            ->toContain('staging.recipients.json exists but staging.decrypt.key.age does not')->toContain('config-vault access sync');
    });

    it('keeps the default messages byte-identical', function (): void {
        expect(Recipients::consistencyProblem('staging', Recipients::fromMap($this->map), $this->fixtures.'/nope.age'))
            ->toBe('Vault: staging.recipients.json exists but staging.decrypt.key.age does not (run `config-vault access sync staging`, or init again after deleting the manifest).')
            ->and(Recipients::consistencyProblem('staging', ($this->manifest)($this->map, $this->two), $this->envelopePath, null, null, null))->toBeNull()
            ->and(Recipients::consistencyProblem('staging', ($this->manifest)($this->map, $this->two."\n"), $this->envelopePath))
            ->toBe('Vault: staging.decrypt.key.age changed outside config-vault access (hash mismatch with staging.recipients.json); review the change, then run `config-vault access sync staging`.')
            ->and(Recipients::consistencyProblem('staging', ($this->manifest)($this->map + ['mallory' => 'age1mmm'], $this->two), $this->envelopePath))
            ->toBe('Vault: staging.decrypt.key.age is wrapped for 2 recipient(s), but staging.recipients.json lists 3. Review vault/staging.recipients.json and its git history (git log -p) before any re-wrap; it may have been edited to add someone.');
    });

    it('names the files of another key with the label parameters', function (): void {
        $labels = ['signing.key.age', 'signing.key.recipients.json', 'signing.key'];

        expect(Recipients::consistencyProblem('signing.key', Recipients::fromMap($this->map), $this->fixtures.'/nope.age', ...$labels))
            ->toBe('Vault: signing.key.recipients.json exists but signing.key.age does not (run `config-vault access sync signing.key`, or init again after deleting the manifest).')
            ->and(Recipients::consistencyProblem('signing.key', ($this->manifest)($this->map, $this->two."\n"), $this->envelopePath, ...$labels))
            ->toBe('Vault: signing.key.age changed outside config-vault access (hash mismatch with signing.key.recipients.json); review the change, then run `config-vault access sync signing.key`.')
            ->and(Recipients::consistencyProblem('signing.key', ($this->manifest)($this->map + ['mallory' => 'age1mmm'], $this->two), $this->envelopePath, ...$labels))
            ->toBe('Vault: signing.key.age is wrapped for 2 recipient(s), but signing.key.recipients.json lists 3. Review vault/signing.key.recipients.json and its git history (git log -p) before any re-wrap; it may have been edited to add someone.');
    });
});
