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
