<?php

declare(strict_types=1);

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use KDuma\ConfigVault\Exporter;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-export-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->pair = KeyPair::generate();
    $this->write = fn (string $content) => file_put_contents($this->dir.'/production.env', $content);
    $this->export = function (array $environment = [], array $only = [], string $format = 'json') {
        $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();

        foreach ($environment as $name => $value) {
            $repository->set($name, $value);
        }

        $keys = new KeyResolver($this->dir, fn (string $k): ?string => $k === 'VAULT_DECRYPTION_KEY' ? $this->pair->secretKey() : null);

        return (new Exporter(new Vault($this->dir), $keys, environment: $repository))->render('production', null, $only, $format);
    };
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

it('resolves a reference to a variable that only the environment defines', function (): void {
    ($this->write)("VITE_APP_NAME=\"\${APP_NAME}\"\nOTHER=x\n");

    expect(json_decode(($this->export)(['APP_NAME' => 'From env'], ['VITE_']), true))->toBe(['VITE_APP_NAME' => 'From env']);
});

it('lets the environment value win over the vault value of a referenced variable', function (): void {
    ($this->write)("APP_NAME=Vault\nVITE_APP_NAME=\"\${APP_NAME}\"\n");

    expect(json_decode(($this->export)(['APP_NAME' => 'Env'], ['VITE_']), true))->toBe(['VITE_APP_NAME' => 'Env']);
});

it('exports the value the application sees for a vault name the environment defines', function (): void {
    ($this->write)("APP_NAME=Vault\nB=\"\${APP_NAME}!\"\n");

    expect(json_decode(($this->export)(['APP_NAME' => 'Env']), true))->toBe(['B' => 'Env!', 'APP_NAME' => 'Env']);
});

it('never exports names that are not in the vault', function (): void {
    ($this->write)("A=\"\${APP_NAME}\"\n");

    expect(json_decode(($this->export)(['APP_NAME' => 'Env', 'SECRET' => 'x']), true))->toBe(['A' => 'Env']);
});

it('keeps the --only filter for names the environment defines', function (): void {
    ($this->write)("VITE_A=1\nAPP_NAME=Vault\n");

    expect(json_decode(($this->export)(['APP_NAME' => 'Env'], ['VITE_']), true))->toBe(['VITE_A' => '1']);
});

it('never interpolates encrypted values', function (): void {
    ($this->write)('S='.KeyPair::seal('production', 'S', 'p${APP_NAME}', $this->pair->publicKey())."\n");

    expect(json_decode(($this->export)(['APP_NAME' => 'Env']), true))->toBe(['S' => 'p${APP_NAME}']);
});

it('needs no key for an encrypted entry the environment already defines', function (): void {
    ($this->write)('S='.KeyPair::seal('production', 'S', 'x', $this->pair->publicKey())."\n");
    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    $repository->set('S', 'env');

    $exporter = new Exporter(new Vault($this->dir), new KeyResolver($this->dir, fn (): ?string => null), environment: $repository);

    expect(json_decode($exporter->render('production', null, [], 'json'), true))->toBe(['S' => 'env']);
});

it('leaves unresolvable references empty without an environment, as before', function (): void {
    ($this->write)("A=\"x\${APP_NAME}\"\n");

    $exporter = new Exporter(new Vault($this->dir), new KeyResolver($this->dir, fn (): ?string => null));

    expect(json_decode($exporter->render('production', null, [], 'json'), true))->toBe(['A' => 'x${APP_NAME}']);
});

it('ignores names the environment holds only because a vault was loaded into it', function (): void {
    ($this->write)("DB_PASSWORD=staging-pw\nDB_HOST=staging-host\nDB_URL=\"\${DB_HOST}\"\n");
    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    $repository->set('DB_PASSWORD', 'prod');
    $repository->set('DB_HOST', 'prod-host');
    $keys = new KeyResolver($this->dir, fn (): ?string => null);

    $exporter = new Exporter(new Vault($this->dir), $keys, environment: $repository, loadedFromVault: ['DB_PASSWORD', 'DB_HOST']);

    expect(json_decode($exporter->render('production', null, [], 'json'), true))
        ->toBe(['DB_PASSWORD' => 'staging-pw', 'DB_HOST' => 'staging-host', 'DB_URL' => 'staging-host']);
});

it('still lets a name that is not listed as loaded from the vault win', function (): void {
    ($this->write)("DB_PASSWORD=staging-pw\nDB_HOST=staging-host\n");
    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    $repository->set('DB_PASSWORD', 'prod');
    $repository->set('DB_HOST', 'real-host');
    $keys = new KeyResolver($this->dir, fn (): ?string => null);

    $exporter = new Exporter(new Vault($this->dir), $keys, environment: $repository, loadedFromVault: ['DB_PASSWORD']);

    expect(json_decode($exporter->render('production', null, [], 'json'), true))->toBe(['DB_PASSWORD' => 'staging-pw', 'DB_HOST' => 'real-host']);
});

it('decrypts an encrypted entry that is only "overridden" by a name loaded from the vault', function (): void {
    ($this->write)('S='.KeyPair::seal('production', 'S', 'secret', $this->pair->publicKey())."\n");
    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    $repository->set('S', 'other-env-value');

    $withoutKey = new Exporter(new Vault($this->dir), new KeyResolver($this->dir, fn (): ?string => null), environment: $repository, loadedFromVault: ['S']);
    expect(fn () => $withoutKey->render('production', null, [], 'json'))->toThrow(VaultException::class);

    $keys = new KeyResolver($this->dir, fn (string $k): ?string => $k === 'VAULT_DECRYPTION_KEY' ? $this->pair->secretKey() : null);
    $exporter = new Exporter(new Vault($this->dir), $keys, environment: $repository, loadedFromVault: ['S']);
    expect(json_decode($exporter->render('production', null, [], 'json'), true))->toBe(['S' => 'secret']);
});

it('decrypts an encrypted entry that a selected plain entry references', function (): void {
    ($this->write)('APP_TOKEN='.KeyPair::seal('production', 'APP_TOKEN', 'tok', $this->pair->publicKey())."\nAPP_URL=\"https://\${HOST}\"\nHOST=".KeyPair::seal('production', 'HOST', 'example.test', $this->pair->publicKey())."\n");

    expect(json_decode(($this->export)(['APP_TOKEN' => 'env-tok'], ['APP_']), true))
        ->toBe(['APP_URL' => 'https://example.test', 'APP_TOKEN' => 'env-tok']);
});

it('follows plain references transitively to an encrypted entry', function (): void {
    ($this->write)("APP_A=\"\${B}\"\nB=\"\${C}\"\nC=".KeyPair::seal('production', 'C', 'deep', $this->pair->publicKey())."\n");
    $noKey = new Exporter(new Vault($this->dir), new KeyResolver($this->dir, fn (): ?string => null));

    expect(fn () => $noKey->render('production', null, ['APP_'], 'json'))->toThrow(VaultException::class)
        ->and(json_decode(($this->export)([], ['APP_']), true))->toBe(['APP_A' => 'deep']);
});

it('needs no key when the selected plain entries depend on nothing encrypted', function (): void {
    ($this->write)("APP_A=\"\${B}\"\nB=plain\nS=".KeyPair::seal('production', 'S', 'x', $this->pair->publicKey())."\n");
    $noKey = new Exporter(new Vault($this->dir), new KeyResolver($this->dir, fn (): ?string => null));

    expect(json_decode($noKey->render('production', null, ['APP_'], 'json'), true))->toBe(['APP_A' => 'plain']);
});

it('needs no key for a reference to an encrypted name the environment overrides', function (): void {
    ($this->write)("APP_A=\"\${S}\"\nS=".KeyPair::seal('production', 'S', 'x', $this->pair->publicKey())."\n");
    $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    $repository->set('S', 'env-s');
    $noKey = new Exporter(new Vault($this->dir), new KeyResolver($this->dir, fn (): ?string => null), environment: $repository);

    expect(json_decode($noKey->render('production', null, ['APP_'], 'json'), true))->toBe(['APP_A' => 'env-s']);
});
