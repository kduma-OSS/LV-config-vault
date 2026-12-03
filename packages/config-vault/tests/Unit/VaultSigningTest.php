<?php

declare(strict_types=1);

use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\Signing\ManifestSigner;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-signing-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    file_put_contents($this->dir.'/dev.env', "A=1\n");
    $this->vault = new Vault($this->dir);
    $this->vault->ensureGitignore();
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/{,.}[!.]*', GLOB_BRACE) ?: []);
    rmdir($this->dir);
});

it('passes an old vault without any signing file', function (): void {
    expect($this->vault->check())->toBe([])
        ->and($this->vault->signaturePath('dev'))->toBe($this->dir.'/dev.sig');
});

it('validates the environment of a signature path', function (): void {
    expect(fn () => $this->vault->signaturePath('../x'))->toThrow(VaultException::class);
});

it('passes a signed vault and flags an unparseable signature file', function (): void {
    (new ManifestSigner($this->vault))->sign('dev', SigningKey::generate());

    expect($this->vault->check())->toBe([]);

    file_put_contents($this->dir.'/dev.sig', '{"version":1}');
    $problems = $this->vault->check();

    expect($problems)->toHaveCount(1)->and($problems[0])->toContain('dev.sig');

    file_put_contents($this->dir.'/prod.sig', 'x');

    expect($this->vault->check('dev'))->toHaveCount(1)->and($this->vault->check())->toHaveCount(2);
});

it('flags reserved names defined in a layer', function (string $name): void {
    file_put_contents($this->dir.'/default.env', "$name=x\n");
    $problems = $this->vault->check();

    expect($problems)->toHaveCount(1)->and($problems[0])->toContain($name)->toContain('default.env')->toContain('real environment');
})->with(['VAULT_SIGNATURE_MODE', 'VAULT_SIGNING_PUBLIC_KEYS', 'VAULT_SIGNING_KEY', 'VAULT_SIGNING_KEY_COMMAND', 'VAULT_SIGNING_KEY_X', 'VAULT_LOADED', 'VAULT_DECRYPTION_KEY', 'VAULT_DECRYPTION_KEY_COMMAND']);

it('requires the signing.key gitignore pattern only when a signing key exists', function (string $file): void {
    file_put_contents($this->dir.'/'.$file, 'x');

    expect($this->vault->check())->toHaveCount(1)->and($this->vault->check()[0])->toContain('signing.key');

    $this->vault->ensureGitignore([Vault::SIGNING_KEY_PATTERN]);

    expect($this->vault->check())->toBe([])
        ->and(file_get_contents($this->dir.'/.gitignore'))->toContain("\nsigning.key\n");

    $this->vault->ensureGitignore([Vault::SIGNING_KEY_PATTERN]);

    expect(substr_count((string) file_get_contents($this->dir.'/.gitignore'), "signing.key\n"))->toBe(1);
})->with(['signing.key', 'signing.key.age']);

/** A signing.key.recipients.json for the envelope, as `config-vault access` writes it. */
function signingManifest(string $dir, string $envelope, ?string $hash = null, int $recipients = 1): void
{
    file_put_contents($dir.'/signing.key.age', $envelope);
    file_put_contents($dir.'/signing.key.recipients.json', json_encode([
        'version' => 1,
        'envelope_sha256' => $hash ?? Recipients::hashOf($envelope),
        'recipients' => array_combine(array_map(static fn (int $i): string => 'r'.$i, range(1, $recipients)), array_map(static fn (int $i): string => 'age1'.str_repeat('q', 10 + $i), range(1, $recipients))),
    ], JSON_UNESCAPED_SLASHES));
}

it('accepts a consistent signing.key.recipients.json', function (): void {
    signingManifest($this->dir, 'x');
    $this->vault->ensureGitignore(['signing.key']);

    expect($this->vault->check())->toBe([]);
});

it('reports a signing.key.recipients.json that is not valid', function (): void {
    file_put_contents($this->dir.'/signing.key.recipients.json', '{"version":1');
    file_put_contents($this->dir.'/signing.key.age', 'x');
    $this->vault->ensureGitignore(['signing.key']);

    expect($this->vault->check())->toHaveCount(1)->and($this->vault->check()[0])->toContain('signing.key.recipients.json')->toContain('not valid JSON');
});

it('reports a signing.key.recipients.json whose envelope does not match', function (): void {
    signingManifest($this->dir, 'x', hash: str_repeat('0', 64));
    $this->vault->ensureGitignore(['signing.key']);

    $problems = $this->vault->check();

    expect($problems)->toHaveCount(1)
        ->and($problems[0])->toContain('signing.key.age changed outside config-vault access')->toContain('config-vault access sync signing.key');
});

it('reports a signing.key.recipients.json without signing.key.age', function (): void {
    signingManifest($this->dir, 'x');
    unlink($this->dir.'/signing.key.age');
    $this->vault->ensureGitignore(['signing.key']);

    expect($this->vault->check())->toHaveCount(1)->and($this->vault->check()[0])->toContain('signing.key.age does not')->toContain('signing.key');
});

it('keeps an env named signing apart from the signing key files', function (): void {
    file_put_contents($this->dir.'/signing.env', "A=1\n");
    file_put_contents($this->dir.'/signing.key', 'x');
    file_put_contents($this->dir.'/signing.key.age', 'x');
    signingManifest($this->dir, 'x');
    $this->vault->ensureGitignore(['signing.key']);
    $key = SigningKey::generate();

    (new ManifestSigner($this->vault))->sign('signing', $key);

    expect($this->vault->environments())->toBe(['dev', 'signing'])
        ->and($this->vault->check())->toBe([])
        ->and($this->vault->check('signing'))->toBe([])
        ->and(file_exists($this->dir.'/signing.sig'))->toBeTrue()
        ->and($this->vault->variants('signing'))->toBe([]);
});

it('does not take signature files for environments', function (): void {
    file_put_contents($this->dir.'/ghost.sig', 'x');

    expect($this->vault->environments())->toBe(['dev']);
});

it('adds the signing key pattern to an existing vault .gitignore without repeating the header', function (): void {
    $vault = new Vault($this->dir);
    $vault->ensureGitignore();
    $vault->ensureGitignore([Vault::SIGNING_KEY_PATTERN]);
    $content = (string) file_get_contents($this->dir.'/.gitignore');

    expect(substr_count($content, '# Config vault:'))->toBe(1)
        ->and($vault->missingGitignorePatterns([Vault::SIGNING_KEY_PATTERN]))->toBe([])
        ->and($content)->toEndWith("signing.key\n");
});
