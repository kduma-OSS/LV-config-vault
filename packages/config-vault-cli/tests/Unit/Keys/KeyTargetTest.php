<?php

declare(strict_types=1);

use App\Keys\KeyTarget;
use KDuma\ConfigVault\Vault;

beforeEach(function (): void {
    $this->vault = new Vault('/tmp/some/vault');
});

it('describes the key of an environment', function (): void {
    $target = KeyTarget::env($this->vault, 'dev');

    expect($target->label)->toBe('dev')
        ->and($target->isSigning())->toBeFalse()
        ->and($target->displayName())->toBe('environment "dev"')
        ->and($target->recipientsFile())->toBe('dev.recipients.json')
        ->and($target->recipientsPath())->toBe('/tmp/some/vault/dev.recipients.json')
        ->and($target->envelopeFile())->toBe('dev.decrypt.key.age')
        ->and($target->envelopePath())->toBe('/tmp/some/vault/dev.decrypt.key.age')
        ->and($target->plainKeyPath())->toBe('/tmp/some/vault/dev.decrypt.key')
        ->and($target->syncHint())->toBe('config-vault access sync dev');
});

it('describes the signing key', function (): void {
    $target = KeyTarget::signing($this->vault);

    expect($target->label)->toBe('signing.key')
        ->and($target->isSigning())->toBeTrue()
        ->and($target->displayName())->toBe('the signing key')
        ->and($target->recipientsFile())->toBe('signing.key.recipients.json')
        ->and($target->recipientsPath())->toBe('/tmp/some/vault/signing.key.recipients.json')
        ->and($target->envelopeFile())->toBe('signing.key.age')
        ->and($target->envelopePath())->toBe('/tmp/some/vault/signing.key.age')
        ->and($target->plainKeyPath())->toBe('/tmp/some/vault/signing.key')
        ->and($target->syncHint())->toBe('config-vault access sync signing.key');
});

it('never mistakes an environment for the signing key', function (): void {
    expect(Vault::isValidName('signing.key'))->toBeFalse()
        ->and(KeyTarget::envelopeFileFor('signing.key'))->toBe('signing.key.age')
        ->and(KeyTarget::envelopeFileFor('signing'))->toBe('signing.decrypt.key.age');
});

it('names what is wrapped for the recipients', function (): void {
    expect(KeyTarget::env($this->vault, 'dev')->privateKeyName())->toBe('the private key of "dev"')
        ->and(KeyTarget::signing($this->vault)->privateKeyName())->toBe('the signing key');
});

it('knows whether the key exists: the public key of an environment, signing.key or signing.key.age', function (): void {
    $dir = sys_get_temp_dir().'/vault-target-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $vault = new Vault($dir);
    $env = KeyTarget::env($vault, 'dev');
    $signing = KeyTarget::signing($vault);

    expect($env->exists())->toBeFalse()->and($signing->exists())->toBeFalse();

    file_put_contents($dir.'/dev.public.key', 'x');
    file_put_contents($dir.'/signing.key.age', 'x');
    expect($env->exists())->toBeTrue()->and($signing->exists())->toBeTrue();

    unlink($dir.'/signing.key.age');
    file_put_contents($dir.'/signing.key', 'x');
    expect($signing->exists())->toBeTrue();

    array_map(unlink(...), glob($dir.'/*') ?: []);
    rmdir($dir);
});
