<?php

declare(strict_types=1);

use KDuma\ConfigVault\Signing\ManifestSigner;
use KDuma\ConfigVault\Signing\SignatureFile;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

function sigEntry(string $kid): array
{
    return ['kid' => $kid, 'signature' => base64_encode(str_repeat('s', 64)), 'signed_at' => '2026-01-01T00:00:00Z'];
}

it('never echoes a key of the file that is not plainly harmless', function (string $json): void {
    try {
        SignatureFile::parse($json, 'dev.sig');
        $this->fail('should be rejected');
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain("\e")->not->toContain('<')->toContain('unknown key');
    }
})->with([
    'escape sequence and console tag' => ['{"\u001b[2K<fg=green>OK</>":1}'],
    'long key' => ['{"'.str_repeat('a', 200).'":1}'],
    'newline' => ['{"a\nb":1}'],
]);

it('names a short harmless unknown key', function (): void {
    expect(fn () => SignatureFile::parse('{"extra":1}', 'dev.sig'))->toThrow(VaultException::class, 'unknown key: extra');
});

it('requires exact base64 in a signature, without surrounding whitespace', function (): void {
    $file = SignatureFile::create(str_repeat('a', 64), sigEntry('abcdef01'));
    $json = $file->render();

    expect(SignatureFile::parse($json, 'x.sig')->signatures())->toHaveCount(1);

    $padded = str_replace(sigEntry('a')['signature'], ' '.sigEntry('a')['signature'].'\n', $json);

    expect(fn () => SignatureFile::parse($padded, 'x.sig'))->toThrow(VaultException::class, 'signature must be base64');
});

it('keeps only the new signature when adding would exceed the limit', function (): void {
    $sha = str_repeat('a', 64);
    $file = SignatureFile::create($sha, sigEntry('00000000'));

    for ($i = 1; $i < SignatureFile::MAX_SIGNATURES; $i++) {
        $file = $file->withSignature($sha, sigEntry(sprintf('%08x', $i)));
    }

    expect($file->signatures())->toHaveCount(16)
        ->and($file->withSignature($sha, sigEntry('00000000'))->signatures())->toHaveCount(16);

    $next = $file->withSignature($sha, sigEntry('ffffffff'));

    expect($next->signatures())->toBe([sigEntry('ffffffff')])
        ->and(SignatureFile::parse($next->render(), 'x.sig')->signatures())->toHaveCount(1);
});

it('signs a vault whose current signature file already holds 16 other entries', function (): void {
    $dir = sys_get_temp_dir().'/vault-sigfull-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/dev.env', "A=1\n");
    $vault = new Vault($dir);
    $first = SigningKey::generate();
    $signer = new ManifestSigner($vault);
    $signer->sign('dev', $first);
    $sha = SignatureFile::read($dir.'/dev.sig')->manifestSha256();
    $entries = [];

    for ($i = 0; $i < 16; $i++) {
        $entries[] = sigEntry(sprintf('%08x', $i));
    }

    file_put_contents($dir.'/dev.sig', json_encode(['version' => 1, 'manifest_sha256' => $sha, 'signatures' => $entries]));

    $result = $signer->sign('dev', $first);
    $file = SignatureFile::read($dir.'/dev.sig');

    expect($result['changed'])->toBeTrue()->and($result['dropped'])->toBe(16)
        ->and($file->signatures())->toHaveCount(1)
        ->and($file->signatures()[0]['kid'])->toBe($first->keyId());

    unlink($dir.'/dev.sig');
    unlink($dir.'/dev.env');
    rmdir($dir);
});
