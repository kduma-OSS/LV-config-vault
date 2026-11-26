<?php

declare(strict_types=1);

use Support\Vault\KeyPair;
use Support\Vault\Vault;
use Support\Vault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-test-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

it('merges layers in order with attribution', function (): void {
    file_put_contents($this->dir.'/default.env', "A=default\nB=default\n");
    file_put_contents($this->dir.'/production.env', "# c\nB=prod\nC=prod\n");
    file_put_contents($this->dir.'/production.app.env', "C=app\nD=app\n");
    file_put_contents($this->dir.'/production.web.env', "E=web\n");

    $vault = new Vault($this->dir);
    $entries = $vault->entries('production', 'app');

    expect(array_keys($entries))->toBe(['A', 'B', 'C', 'D'])
        ->and($entries['A']->layer)->toBe('default.env')
        ->and($entries['B']->rawValue)->toBe('prod')
        ->and($entries['B']->layer)->toBe('production.env')
        ->and($entries['C']->layer)->toBe('production.app.env')
        ->and($vault->layerPaths('production', null))->toHaveCount(2)
        ->and($vault->layerPaths('staging', null))->toHaveCount(1)
        ->and($vault->layerPath('production', 'web'))->toBe($this->dir.'/production.web.env')
        ->and($vault->layerPath('production', null))->toBe($this->dir.'/production.env');
});

it('detects encrypted values', function (): void {
    file_put_contents($this->dir.'/local.env', "A=vault:v1:AAAA\nB=plain\n");
    $entries = (new Vault($this->dir))->entries('local', null);

    expect($entries['A']->encrypted)->toBeTrue()
        ->and($entries['B']->encrypted)->toBeFalse()
        ->and(Vault::isEncrypted('vault:v1:x'))->toBeTrue();
});

it('encrypts with the public key of the env', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/local.public.key', $pair->publicKey()."\n");
    $vault = new Vault($this->dir);

    expect($pair->open('local', 'A', $vault->encrypt('local', 'A', 'x')))->toBe('x');

    $vault->encrypt('staging', 'A', 'x');
})->throws(VaultException::class);

it('reports invalid files by name only', function (): void {
    file_put_contents($this->dir.'/local.env', "SECRETVALUE=1\n=x\n");

    try {
        (new Vault($this->dir))->entries('local', null);
        $this->fail('expected exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('local.env');
    }
});

it('rejects path traversal in env names', function (): void {
    (new Vault($this->dir))->layerPath('../x', null);
})->throws(VaultException::class);

it('rejects names with a trailing newline', function (): void {
    expect(Vault::isValidName("production\n"))->toBeFalse()
        ->and(Vault::isValidName('production'))->toBeTrue();

    (new Vault($this->dir))->layerPath("production\n", null);
})->throws(VaultException::class);
