<?php

declare(strict_types=1);

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;
use KDuma\ConfigVault\Signing\Manifest;
use KDuma\ConfigVault\Signing\ManifestSigner;
use KDuma\ConfigVault\Signing\ManifestVerifier;
use KDuma\ConfigVault\Signing\SignatureStatus;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\Signing\TrustedKeys;
use KDuma\ConfigVault\Structure\StructureWriter;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultLoader;
use KDuma\ConfigVault\VaultWriter;

function structure_repo(): RepositoryInterface
{
    return RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->immutable()->make();
}

/*
 * What the signature covers once layer files carry a layout (sections, groups, headings, descriptions, notes) and parked
 * definitions: what is loaded is signed, what is only presentation is not.
 */

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-manifest-structure-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    file_put_contents($this->dir.'/default.env', "# == App ==\n# the name\nAPP_NAME=demo\nAPP_ENV=local\n");
    file_put_contents($this->dir.'/dev.env', "# == App ==\nAPP_ENV=dev\nDEBUG=1\n");
    $this->vault = new Vault($this->dir);
    $this->key = SigningKey::generate();
    $this->trusted = TrustedKeys::fromString($this->key->publicKey());
    (new ManifestSigner($this->vault))->sign('dev', $this->key);
    $this->status = fn (): SignatureStatus => (new ManifestVerifier(new Vault($this->dir)))->verify('dev', $this->trusted)->status;
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    @rmdir($this->dir);
});

it('is valid after a layout-only save of every layer, also of one that creates default.env', function (): void {
    unlink($this->dir.'/default.env');
    file_put_contents($this->dir.'/dev.env', "APP_ENV=dev\nDEBUG=1 # why\n");
    (new ManifestSigner(new Vault($this->dir)))->sign('dev', $this->key);

    $changed = (new StructureWriter)->write(new Vault($this->dir), (new Vault($this->dir))->structure()->document());

    expect($changed)->not->toBe([])
        ->and(is_file($this->dir.'/default.env'))->toBeTrue()
        ->and(($this->status)())->toBe(SignatureStatus::Valid);
});

it('is valid after descriptions, notes, sections, headings and the order of the variables changed', function (): void {
    $writer = new VaultWriter(new Vault($this->dir));
    $writer->describe('APP_NAME', 'A new description');
    $writer->note('dev', 'DEBUG', 'a layer note');
    file_put_contents($this->dir.'/dev.env', "# == Other ==\n# a note about it\n\n# -- Sub --\n# ---- A heading ----\nDEBUG=1 # a layer note\nAPP_ENV=dev\n");
    file_put_contents($this->dir.'/default.env', "# top\n\nAPP_ENV=local\n# == Renamed ==\n\n# A description\nAPP_NAME=demo\n");

    expect(($this->status)())->toBe(SignatureStatus::Valid);
});

it('keeps the order of the definitions of one name, which decides the winner', function (): void {
    file_put_contents($this->dir.'/dev.env', "APP_ENV=dev\nDEBUG=1\nDEBUG=2\n");
    (new ManifestSigner(new Vault($this->dir)))->sign('dev', $this->key);
    expect(($this->status)())->toBe(SignatureStatus::Valid);

    file_put_contents($this->dir.'/dev.env', "DEBUG=2\nAPP_ENV=dev\nDEBUG=1\n");

    expect(($this->status)())->toBe(SignatureStatus::Stale);
});

it('goes stale when a definition is parked and when it is restored, but not when only the parked text changes', function (): void {
    $writer = new VaultWriter(new Vault($this->dir));
    $before = file_get_contents($this->dir.'/dev.env');

    // parked: dotenv sees a comment, so it is no longer loaded and the manifest has no entry for it
    $writer->disable('dev', 'DEBUG');
    expect(file_get_contents($this->dir.'/dev.env'))->toContain('#~ DEBUG=1')
        ->and((new Vault($this->dir))->readLayer($this->dir.'/dev.env'))->not->toHaveKey('DEBUG')
        ->and(($this->status)())->toBe(SignatureStatus::Stale);

    (new ManifestSigner(new Vault($this->dir)))->sign('dev', $this->key);
    expect(($this->status)())->toBe(SignatureStatus::Valid);

    // what is parked is not loaded, so it is not signed either
    file_put_contents($this->dir.'/dev.env', str_replace('#~ DEBUG=1', '#~ DEBUG=changed', file_get_contents($this->dir.'/dev.env')));
    expect(($this->status)())->toBe(SignatureStatus::Valid);

    // restoring loads it again
    $writer->enable('dev', 'DEBUG');
    expect((new Vault($this->dir))->readLayer($this->dir.'/dev.env'))->toHaveKey('DEBUG')
        ->and(($this->status)())->toBe(SignatureStatus::Stale);

    file_put_contents($this->dir.'/dev.env', $before);
    (new ManifestSigner(new Vault($this->dir)))->sign('dev', $this->key);
    expect(($this->status)())->toBe(SignatureStatus::Valid);
});

it('never loads a parked definition, whatever it contains', function (): void {
    file_put_contents($this->dir.'/dev.env', "#~ APP_ENV=parked\n#~ EVIL=1\nDEBUG=1\n");
    $repository = structure_repo();

    $loaded = (new VaultLoader(new Vault($this->dir), $repository))->load('dev', null);

    expect($loaded)->toContain('DEBUG', 'APP_ENV')
        ->and($loaded)->not->toContain('EVIL')
        ->and($repository->get('APP_ENV'))->toBe('local');
    expect(Manifest::build(new Vault($this->dir), 'dev'))->not->toContain(base64_encode('EVIL'));
});

it('is not changed by the order of the layers lines, also with a reference cycle', function (): void {
    file_put_contents($this->dir.'/dev.env', "A='x\${B}'\nB='y\${A}'\nC='\${A}'\n");
    $load = function (): array {
        $repository = structure_repo();
        (new VaultLoader(new Vault($this->dir), $repository))->load('dev', null);

        return [$repository->get('A'), $repository->get('B'), $repository->get('C')];
    };
    $first = $load();
    $manifest = Manifest::build(new Vault($this->dir), 'dev');

    file_put_contents($this->dir.'/dev.env', "C='\${A}'\nB='y\${A}'\nA='x\${B}'\n");

    expect($load())->toBe($first)
        ->and(Manifest::build(new Vault($this->dir), 'dev'))->toBe($manifest);
});

it('reads the layout from the snapshot of a frozen vault, not from the disk', function (): void {
    $frozen = (new Vault($this->dir))->frozen();
    $expected = $frozen->structure()->document();
    file_put_contents($this->dir.'/dev.env', "# == Swapped ==\nNEW=1\n");
    file_put_contents($this->dir.'/zzz.env', "# == Another ==\nZ=1\n");

    expect($frozen->structure()->document())->toBe($expected)
        ->and($frozen->readDocument($this->dir.'/dev.env')->content())->toContain('# == App ==');
});
