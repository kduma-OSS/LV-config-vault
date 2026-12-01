<?php

declare(strict_types=1);

use KDuma\ConfigVault\Signing\Manifest;
use KDuma\ConfigVault\Signing\ManifestHint;
use KDuma\ConfigVault\Signing\ManifestSigner;
use KDuma\ConfigVault\Signing\ManifestVerifier;
use KDuma\ConfigVault\Signing\SignatureFile;
use KDuma\ConfigVault\Signing\SignatureStatus;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Vault;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-verify-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    file_put_contents($this->dir.'/default.env', "# shared\nA=1\nB=2\n");
    file_put_contents($this->dir.'/dev.env', "C=3\nD='\${A}'\nE=\n");
    file_put_contents($this->dir.'/dev.eu.env', "F=eu\n");
    file_put_contents($this->dir.'/dev.public.key', base64_encode(random_bytes(32))."\n");
    file_put_contents($this->dir.'/config.json', '{"public":{"prefixes":["VITE_"]}}');
    file_put_contents($this->dir.'/dev.recipients.json', '{"version":1}');
    $this->vault = new Vault($this->dir);
    $this->key = SigningKey::generate();
    $this->trusted = TrustedKeys::fromString($this->key->publicKey());
    $this->verifier = new ManifestVerifier($this->vault);
    (new ManifestSigner($this->vault))->sign('dev', $this->key);
    $this->status = fn (?TrustedKeys $trusted = null): SignatureStatus => $this->verifier->verify('dev', $trusted ?? $this->trusted)->status;
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/{,.}[!.]*', GLOB_BRACE) ?: []);
    rmdir($this->dir);
});

it('verifies a freshly signed vault', function (): void {
    $result = $this->verifier->verify('dev', $this->trusted);

    expect($result->status)->toBe(SignatureStatus::Valid)
        ->and($result->valid())->toBeTrue()
        ->and($result->signedBy)->toBe($this->key->keyId())
        ->and($result->env)->toBe('dev')
        ->and($this->verifier->hint('dev'))->toBe(ManifestHint::InStep);
});

it('goes stale on every change that is loaded', function (Closure $change): void {
    $change($this->dir);

    $result = $this->verifier->verify('dev', $this->trusted);

    expect($result->status)->toBe(SignatureStatus::Stale)
        ->and($result->message)->toContain('dev')->toContain('config-vault sign dev')
        ->and($this->verifier->hint('dev'))->toBe(ManifestHint::OutOfStep);
})->with([
    'value changed' => [fn (string $d) => file_put_contents("$d/dev.env", "C=4\nD='\${A}'\nE=\n")],
    'entry added' => [fn (string $d) => file_put_contents("$d/dev.env", "C=3\nD='\${A}'\nE=\nG=1\n")],
    'entry removed' => [fn (string $d) => file_put_contents("$d/dev.env", "C=3\nD='\${A}'\n")],
    'lines reordered' => [fn (string $d) => file_put_contents("$d/dev.env", "D='\${A}'\nC=3\nE=\n")],
    'duplicate name added' => [fn (string $d) => file_put_contents("$d/dev.env", "C=3\nD='\${A}'\nE=\nC=3\n")],
    'single vs double quotes with a reference' => [fn (string $d) => file_put_contents("$d/dev.env", "C=3\nD=\"\${A}\"\nE=\n")],
    'empty value vs value-less' => [fn (string $d) => file_put_contents("$d/dev.env", "C=3\nD='\${A}'\nE\n")],
    'dev and variant swapped' => [function (string $d): void {
        $a = file_get_contents("$d/dev.env");
        file_put_contents("$d/dev.env", file_get_contents("$d/dev.eu.env"));
        file_put_contents("$d/dev.eu.env", $a);
    }],
    'variant added' => [fn (string $d) => file_put_contents("$d/dev.us.env", "F=us\n")],
    'variant removed' => [fn (string $d) => unlink("$d/dev.eu.env")],
    'default.env edited' => [fn (string $d) => file_put_contents("$d/default.env", "A=1\nB=3\n")],
    'default.env removed' => [fn (string $d) => unlink("$d/default.env")],
    'config.json changed' => [fn (string $d) => file_put_contents("$d/config.json", '{}')],
    'config.json removed' => [fn (string $d) => unlink("$d/config.json")],
    'public key changed' => [fn (string $d) => file_put_contents("$d/dev.public.key", base64_encode(random_bytes(32)))],
    'recipients changed' => [fn (string $d) => file_put_contents("$d/dev.recipients.json", '{"version":2}')],
    'recipients removed' => [fn (string $d) => unlink("$d/dev.recipients.json")],
    'non-UTF-8 value' => [fn (string $d) => file_put_contents("$d/dev.env", "C=\"\xff\xfe\"\nD='\${A}'\nE=\n")],
]);

it('stays valid when only comments or blank lines change', function (): void {
    file_put_contents($this->dir.'/dev.env', "# new comment\n\n\nC=3 # trailing\nD='\${A}'\n\n# more\nE=\n");
    file_put_contents($this->dir.'/default.env', "\n# other\nA=1\nB=2\n");

    expect(($this->status)())->toBe(SignatureStatus::Valid);
});

it('stays valid when only CRLF line endings of the JSON files or of a layer change', function (): void {
    $before = fn (string $file): string => file_get_contents($this->dir.'/'.$file);
    file_put_contents($this->dir.'/config.json', "{\n\"public\": {\"prefixes\": [\"VITE_\"]}\n}\n");
    file_put_contents($this->dir.'/dev.recipients.json', "{\n  \"version\": 1\n}\n");
    (new ManifestSigner($this->vault))->sign('dev', $this->key);

    foreach (['config.json', 'dev.recipients.json'] as $file) {
        file_put_contents($this->dir.'/'.$file, str_replace("\n", "\r\n", $before($file)));
    }

    expect(($this->status)())->toBe(SignatureStatus::Valid);
});

it('stays valid when only the line endings of a layer change', function (): void {
    foreach (['default.env', 'dev.env', 'dev.eu.env'] as $file) {
        file_put_contents($this->dir.'/'.$file, str_replace("\n", "\r\n", file_get_contents($this->dir.'/'.$file)));
    }

    expect(($this->status)())->toBe(SignatureStatus::Valid);
});

it('stays valid when only whitespace around the public key changes', function (): void {
    $key = trim(file_get_contents($this->dir.'/dev.public.key'));
    file_put_contents($this->dir.'/dev.public.key', "  $key \r\n\n");

    expect(($this->status)())->toBe(SignatureStatus::Valid);
});

it('never throws for a non-UTF-8 public key or an unloadable file name', function (): void {
    file_put_contents($this->dir.'/dev.public.key', "\xff\xfe\x00");
    @file_put_contents($this->dir.'/dev.'."\xFF".'.env', "A=evil\n"); // APFS (macOS) refuses non-UTF-8 names; the public key still proves it

    expect(($this->status)())->toBe(SignatureStatus::Stale)
        ->and($this->verifier->hint('dev'))->toBe(ManifestHint::OutOfStep);
});

it('detects a tampered variant in a vault under a path with glob metacharacters', function (): void {
    $dir = $this->dir.'/[1]';
    mkdir($dir);

    foreach (['default.env', 'dev.env', 'dev.eu.env'] as $file) {
        copy($this->dir.'/'.$file, $dir.'/'.$file);
    }

    $vault = new Vault($dir);
    (new ManifestSigner($vault))->sign('dev', $this->key);
    $verifier = new ManifestVerifier($vault);

    expect($verifier->verify('dev', $this->trusted)->status)->toBe(SignatureStatus::Valid);

    file_put_contents($dir.'/dev.eu.env', "F=tampered\n");

    expect($verifier->verify('dev', $this->trusted)->status)->toBe(SignatureStatus::Stale)
        ->and($verifier->hint('dev'))->toBe(ManifestHint::OutOfStep);

    foreach (array_diff(scandir($dir), ['.', '..']) as $file) {
        unlink($dir.'/'.$file);
    }

    rmdir($dir);
});

it('is valid when one of several signatures is by a trusted key', function (): void {
    $other = SigningKey::generate();
    (new ManifestSigner($this->vault))->sign('dev', $other);

    expect(SignatureFile::read($this->dir.'/dev.sig')->signatures())->toHaveCount(2)
        ->and(($this->status)())->toBe(SignatureStatus::Valid)
        ->and(($this->status)(TrustedKeys::fromString($other->publicKey())))->toBe(SignatureStatus::Valid);
});

it('is valid when a junk signature under a trusted kid comes first', function (): void {
    $file = SignatureFile::read($this->dir.'/dev.sig');
    $good = $file->signatures()[0];
    $junk = ['kid' => $good['kid'], 'signature' => base64_encode(random_bytes(64)), 'signed_at' => $good['signed_at']];
    file_put_contents($this->dir.'/dev.sig', json_encode([
        'version' => 1,
        'manifest_sha256' => $file->manifestSha256(),
        'signatures' => [$junk, $good],
    ]));

    expect(($this->status)())->toBe(SignatureStatus::Valid);
});

it('tries every trusted key, even when two share a kid or the kid is wrong', function (): void {
    $other = SigningKey::generate();
    $file = SignatureFile::read($this->dir.'/dev.sig');
    $good = $file->signatures()[0];
    // kid is display-only: claim the kid of another trusted key, the signature still verifies under the real one
    file_put_contents($this->dir.'/dev.sig', json_encode([
        'version' => 1,
        'manifest_sha256' => $file->manifestSha256(),
        'signatures' => [['kid' => $other->keyId()] + $good],
    ]));

    $result = $this->verifier->verify('dev', TrustedKeys::fromString($other->publicKey().','.$this->key->publicKey()));

    expect($result->status)->toBe(SignatureStatus::Valid)
        ->and($result->signedBy)->toBe($this->key->keyId());
});

it('reports a signature by an untrusted key', function (): void {
    $result = $this->verifier->verify('dev', TrustedKeys::fromString(SigningKey::generate()->publicKey()));

    expect($result->status)->toBe(SignatureStatus::Untrusted)
        ->and($result->message)->toContain('VAULT_SIGNING_PUBLIC_KEYS')->toContain('dev')
        ->and(($this->status)(TrustedKeys::fromString(null)))->toBe(SignatureStatus::Untrusted);
});

it('reports a corrupted signature under a trusted kid with a matching hash as invalid', function (): void {
    $file = SignatureFile::read($this->dir.'/dev.sig');
    $good = $file->signatures()[0];
    file_put_contents($this->dir.'/dev.sig', json_encode([
        'version' => 1,
        'manifest_sha256' => $file->manifestSha256(),
        'signatures' => [['signature' => base64_encode(random_bytes(64))] + $good],
    ]));

    expect(($this->status)())->toBe(SignatureStatus::Invalid);
});

it('does not accept the signature of another environment', function (): void {
    copy($this->dir.'/dev.public.key', $this->dir.'/prod.public.key');
    copy($this->dir.'/dev.env', $this->dir.'/prod.env');
    copy($this->dir.'/dev.sig', $this->dir.'/prod.sig');

    $result = $this->verifier->verify('prod', $this->trusted);

    // The manifest names the env, so prod's manifest hash differs from the copied one: Stale (not Valid).
    // Had the hash been forged to match, the signature would not verify and the status would be Invalid.
    expect($result->status)->toBe(SignatureStatus::Stale)
        ->and($result->valid())->toBeFalse();

    $file = SignatureFile::read($this->dir.'/prod.sig');
    $forged = SignatureFile::create(Manifest::sha256(Manifest::build($this->vault, 'prod')), $file->signatures()[0]);
    $forged->write($this->dir.'/prod.sig');

    expect($this->verifier->verify('prod', $this->trusted)->status)->toBe(SignatureStatus::Invalid);
});

it('reports a missing signature', function (): void {
    unlink($this->dir.'/dev.sig');

    $result = $this->verifier->verify('dev', $this->trusted);

    expect($result->status)->toBe(SignatureStatus::Missing)
        ->and($result->message)->toContain('config-vault sign dev')
        ->and($this->verifier->hint('dev'))->toBe(ManifestHint::Missing);
});

it('reports a malformed signature file as invalid', function (string $content, string $problem): void {
    file_put_contents($this->dir.'/dev.sig', $content);

    $result = $this->verifier->verify('dev', $this->trusted);

    expect($result->status)->toBe(SignatureStatus::Invalid)
        ->and($result->message)->toContain($problem)
        ->and($this->verifier->hint('dev'))->toBe(ManifestHint::Unreadable);
})->with(function (): array {
    $sha = str_repeat('a', 64);
    $entry = ['kid' => 'abcdef01', 'signature' => base64_encode(str_repeat('s', 64)), 'signed_at' => '2026-01-01T00:00:00Z'];
    $file = static fn (array $overrides = []): string => json_encode($overrides + ['version' => 1, 'manifest_sha256' => $sha, 'signatures' => [$entry]]);

    return [
        'not json' => ['<<<<<<< HEAD', 'not valid JSON'],
        'list' => ['[]', 'expected a JSON object'],
        'duplicate top-level key' => ['{"version":1,"version":1,"manifest_sha256":"'.$sha.'","signatures":'.json_encode([$entry]).'}', 'duplicate key'],
        'duplicate key in a signature' => [
            '{"version":1,"manifest_sha256":"'.$sha.'","signatures":[{"kid":"abcdef01","kid":"abcdef01","signature":"'.$entry['signature'].'","signed_at":"2026-01-01T00:00:00Z"}]}',
            'duplicate key',
        ],
        'unknown top-level key' => [$file(['extra' => 1]), 'unknown key'],
        'unknown signature key' => [$file(['signatures' => [$entry + ['extra' => 1]]]), 'unknown key'],
        'wrong version' => [$file(['version' => 2]), 'version'],
        'bad hash' => [$file(['manifest_sha256' => 'xyz']), 'manifest_sha256'],
        'uppercase hash' => [$file(['manifest_sha256' => strtoupper($sha)]), 'manifest_sha256'],
        'signatures not a list' => [$file(['signatures' => (object) ['a' => $entry]]), 'signatures must be a list'],
        'no signatures' => [$file(['signatures' => []]), 'signatures must hold'],
        'more than 16' => [$file(['signatures' => array_fill(0, 17, $entry)]), 'signatures must hold'],
        'bad kid' => [$file(['signatures' => [['kid' => 'ABCDEF01'] + $entry]]), 'kid'],
        'short signature' => [$file(['signatures' => [['signature' => base64_encode('short')] + $entry]]), 'signature must be base64 of 64 bytes'],
        'bad signature base64' => [$file(['signatures' => [['signature' => '!!!'] + $entry]]), 'signature must be base64'],
        'bad signed_at' => [$file(['signatures' => [['signed_at' => 'yesterday'] + $entry]]), 'signed_at'],
        'missing key' => ['{"version":1,"manifest_sha256":"'.$sha.'"}', 'lacks'],
    ];
});

it('verifies an environment with only a public key or only a variant layer', function (): void {
    file_put_contents($this->dir.'/solo.public.key', base64_encode(random_bytes(32)));
    file_put_contents($this->dir.'/only.us.env', "A=1\n");
    $signer = new ManifestSigner($this->vault);

    foreach (['solo', 'only'] as $env) {
        expect($this->verifier->verify($env, $this->trusted)->status)->toBe(SignatureStatus::Missing);

        $signer->sign($env, $this->key);

        expect($this->verifier->verify($env, $this->trusted)->status)->toBe(SignatureStatus::Valid);
    }

    file_put_contents($this->dir.'/only.us.env', "A=2\n");

    expect($this->verifier->verify('only', $this->trusted)->status)->toBe(SignatureStatus::Stale);
});

it('reports an unreadable vault as invalid instead of throwing', function (): void {
    file_put_contents($this->dir.'/dev.env', "C=\"unterminated\n");

    $result = $this->verifier->verify('dev', $this->trusted);

    expect($result->status)->toBe(SignatureStatus::Invalid)->and($this->verifier->hint('dev'))->toBe(ManifestHint::Unreadable);
});

it('verifies a frozen vault against the signature of the same snapshot, not the one on disk', function (): void {
    $frozen = $this->vault->frozen();

    // a new, validly signed version lands after the freeze
    file_put_contents($this->dir.'/dev.env', "C=NEW\n");
    (new ManifestSigner($this->vault))->sign('dev', $this->key);

    $verifier = new ManifestVerifier($frozen);

    expect($verifier->verify('dev', $this->trusted)->status)->toBe(SignatureStatus::Valid)
        ->and($verifier->hint('dev'))->toBe(ManifestHint::InStep)
        ->and((new ManifestVerifier($this->vault))->verify('dev', $this->trusted)->status)->toBe(SignatureStatus::Valid);
});
