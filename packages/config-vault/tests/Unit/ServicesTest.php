<?php

declare(strict_types=1);

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use KDuma\ConfigVault\Exporter;
use KDuma\ConfigVault\KeyManager;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultLister;
use KDuma\ConfigVault\VaultWriter;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-svc-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->vault = new Vault($this->dir);
    $this->keys = new KeyResolver($this->dir, static fn (string $k): ?string => null);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/{,.}[!.]*', GLOB_BRACE) ?: []);
    rmdir($this->dir);
});

it('generates a key pair, then refuses to overwrite without --force', function (): void {
    $manager = new KeyManager($this->vault, $this->keys);

    $result = $manager->generate('staging');

    expect($result->wrapped)->toBeFalse()
        ->and(trim((string) file_get_contents($this->dir.'/staging.public.key')))->toBe($result->pair->publicKey())
        ->and(trim((string) file_get_contents($this->dir.'/staging.decrypt.key')))->toBe($result->pair->secretKey())
        ->and(decoct(fileperms($this->dir.'/staging.decrypt.key') & 0777))->toBe('600')
        ->and(file_get_contents($this->dir.'/.gitignore'))->toContain('*.decrypt.key');

    expect(fn () => $manager->generate('staging'))->toThrow(VaultException::class, 'already exists');
    expect($manager->generate('staging', force: true, confirmOverwrite: fn (): bool => false))->toBeNull();
});

it('rotates keys and re-encrypts the layers', function (): void {
    $manager = new KeyManager($this->vault, new KeyResolver($this->dir, static fn (): ?string => null));
    $old = $manager->generate('staging')->pair;
    file_put_contents($this->dir.'/staging.env', 'A='.$this->vault->encrypt('staging', 'A', 'secret')."\nB=plain\n");

    $result = (new KeyManager($this->vault, new KeyResolver($this->dir)))->generate('staging', rotate: true);

    expect($result->rotated)->toBeTrue()
        ->and($result->reencryptedFiles)->toBe(1)
        ->and($result->pair->publicKey())->not->toBe($old->publicKey())
        ->and(is_file($this->dir.'/staging.decrypt.key.bak'))->toBeFalse()
        ->and($this->vault->check('staging'))->toBe([])
        ->and($result->pair->open('staging', 'A', $this->vault->entries('staging', null)['A']->rawValue))->toBe('secret');
});

it('validates age recipients and rotation preconditions', function (): void {
    $manager = new KeyManager($this->vault, $this->keys);

    expect(fn () => $manager->generate('staging', ageRecipients: ['nope']))->toThrow(VaultException::class, 'Invalid age recipient')
        ->and(fn () => $manager->generate('staging', rotate: true))->toThrow(VaultException::class, 'nothing to rotate');
});

it('exports resolved values as dotenv and json, filtered by prefix', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/staging.env', "HOST=example.test\nURL=https://\${HOST}/x\nVITE_A=1\nSECRET=".KeyPair::seal('staging', 'SECRET', 'hunter 2', $pair->publicKey())."\n");
    $keys = new KeyResolver($this->dir, static fn (string $k): ?string => $k === 'VAULT_DECRYPTION_KEY' ? $pair->secretKey() : null);
    $exporter = new Exporter($this->vault, $keys);

    expect($exporter->render('staging', null))->toContain('URL=https://example.test/x')->toContain('SECRET="hunter 2"')
        ->and($exporter->render('staging', null, ['VITE_']))->toBe("VITE_A=1\n")
        ->and(json_decode($exporter->render('staging', null, ['HOST', 'VITE_'], 'json'), true))->toBe(['HOST' => 'example.test', 'VITE_A' => '1'])
        ->and($exporter->chunks('staging', null, ['HOST', 'VITE_']))->toBe(["HOST=example.test\n", "VITE_A=1\n"]);

    expect(fn () => $exporter->render('staging', null, [], 'xml'))->toThrow(VaultException::class, 'Unknown --format');
});

it('needs no key to export plain entries selected by prefix', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/staging.env', 'VITE_A=1'."\n".'SECRET='.KeyPair::seal('staging', 'SECRET', 'x', $pair->publicKey())."\n");

    expect((new Exporter($this->vault, $this->keys))->render('staging', null, ['VITE_']))->toBe("VITE_A=1\n");
});

it('resolves output paths and refuses forbidden directories', function (): void {
    mkdir($this->dir.'/public');

    expect(Exporter::resolveOutputPath($this->dir.'/out.env', [$this->dir.'/public']))->toBe(realpath($this->dir).'/out.env')
        ->and(Exporter::resolveOutputPath('out.env', [], $this->dir))->toBe(realpath($this->dir).'/out.env')
        ->and(fn () => Exporter::resolveOutputPath($this->dir.'/public/out.env', [$this->dir.'/public']))->toThrow(VaultException::class, 'Refusing')
        ->and(fn () => Exporter::resolveOutputPath($this->dir.'/missing/out.env', []))->toThrow(VaultException::class, 'does not exist');

    rmdir($this->dir.'/public');
});

it('sets plain and encrypted values and reports overlaps', function (): void {
    (new KeyManager($this->vault, $this->keys))->generate('staging');
    file_put_contents($this->dir.'/default.env', "A=default\n");
    file_put_contents($this->dir.'/staging.app.env', "A=variant\n");
    $writer = new VaultWriter($this->vault);

    $plain = $writer->set('staging', 'A', 'v1', true, null);
    $secret = $writer->set('staging', 'S', 'topsecret', false, null);

    expect($plain->overlaps)->toBe([['kind' => 'overrides', 'file' => 'default.env'], ['kind' => 'shadowed', 'file' => 'staging.app.env']])
        ->and($secret->overlaps)->toBe([])
        ->and($this->vault->entries('staging', null)['S']->encrypted)->toBeTrue()
        ->and($this->vault->entries('staging', null)['A']->rawValue)->toBe('v1');
});

it('rejects invalid names, public names, unknown environments and vault: plain values', function (): void {
    (new KeyManager($this->vault, $this->keys))->generate('staging');
    $writer = new VaultWriter($this->vault);

    expect(fn () => $writer->set('staging', 'bad-name', 'x', true, null))->toThrow(VaultException::class, 'Invalid key name')
        ->and(fn () => $writer->set('staging', 'VITE_A', 'x', false, null))->toThrow(VaultException::class, 'would be public')
        ->and(fn () => $writer->set('nowhere', 'A', 'x', true, null))->toThrow(VaultException::class, 'unknown environment')
        ->and(fn () => $writer->set('staging', 'A', 'vault:v1:x', true, null))->toThrow(VaultException::class, 'must not start with "vault:"');

    $writer->set('fresh', 'A', 'x', true, null, create: true);

    expect($this->vault->isKnownEnvironment('fresh'))->toBeTrue();
});

it('lists entries with layer, fingerprint and environment overrides', function (): void {
    (new KeyManager($this->vault, $this->keys))->generate('staging');
    $writer = new VaultWriter($this->vault);
    $writer->set('staging', 'PLAINV', 'abc', true, null);
    $writer->set('staging', 'SECRET', 'topsecret', false, null);
    $env = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
    $env->set('PLAINV', 'x');

    $rows = (new VaultLister($this->vault, new KeyResolver($this->dir)))->list('staging', null, false, $env);
    $revealed = (new VaultLister($this->vault, new KeyResolver($this->dir)))->list('staging', null, true);

    expect($rows[0]->name)->toBe('PLAINV')
        ->and($rows[0]->value)->toBe('abc')
        ->and($rows[0]->overriddenByEnvironment)->toBeTrue()
        ->and($rows[0]->fingerprint)->toBe(KeyPair::fingerprint('abc'))
        ->and($rows[1]->value)->toBe('******')
        ->and($rows[1]->encrypted)->toBeTrue()
        ->and($rows[1]->overriddenByEnvironment)->toBeFalse()
        ->and($revealed[1]->value)->toBe('topsecret');
});

it('reads the process environment by default', function (): void {
    putenv('VAULT_DECRYPTION_KEY_SVCTEST=from-getenv');
    $_SERVER['VAULT_SVC_PROBE'] = 'from-server';

    expect(KeyResolver::processEnvironment('VAULT_DECRYPTION_KEY_SVCTEST'))->toBe('from-getenv')
        ->and(KeyResolver::processEnvironment('VAULT_SVC_PROBE'))->toBe('from-server')
        ->and(KeyResolver::processEnvironment('VAULT_SVC_NOPE'))->toBeNull();

    putenv('VAULT_DECRYPTION_KEY_SVCTEST');
    unset($_SERVER['VAULT_SVC_PROBE']);
});

it('refuses to encrypt names of the declared public prefixes and allows the ones no longer declared', function (): void {
    (new KeyManager($this->vault, $this->keys))->generate('staging');
    $writer = new VaultWriter($this->vault);

    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_", "PUSHER_"]}}');
    expect(fn () => $writer->set('staging', 'PUSHER_X', 'x', false, null))->toThrow(VaultException::class, 'PUSHER_X would be public in the JS bundle (VITE_*/PUSHER_* are inlined');

    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_"]}}');
    $writer->set('staging', 'MIX_X', 'x', false, null);

    expect($this->vault->entries('staging', null)['MIX_X']->encrypted)->toBeTrue();
});

it('keeps the inline comment when a value is set and replaces or removes the comment on request', function (): void {
    file_put_contents($this->dir.'/staging.env', "# above\nA=1 #inline\n");
    $writer = new VaultWriter($this->vault);

    $writer->set('staging', 'A', 'two', true, null);

    expect(file_get_contents($this->dir.'/staging.env'))->toBe("# above\nA=two #inline\n");

    $writer->set('staging', 'A', 'three', true, null, comment: "one\ntwo");

    expect(file_get_contents($this->dir.'/staging.env'))->toBe("# one\n# two\nA=three\n");

    $writer->set('staging', 'B', 'x', true, null, comment: 'new key');
    $writer->set('staging', 'A', 'three', true, null, comment: '');

    expect(file_get_contents($this->dir.'/staging.env'))->toBe("A=three\nB=x # new key\n");
});

it('writes a comment with an encrypted value and changes only the comment with comment()', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/staging.public.key', $pair->publicKey());
    $writer = new VaultWriter($this->vault);

    $writer->set('staging', 'TOKEN', 'secret', false, null, comment: 'api token');
    $before = file_get_contents($this->dir.'/staging.env');
    $path = $writer->comment('staging', 'TOKEN', null, 'rotated');
    $after = file_get_contents($this->dir.'/staging.env');

    expect($path)->toBe($this->dir.'/staging.env')
        ->and($before)->toEndWith(" # api token\n")
        ->and($after)->toBe(str_replace(' # api token', ' # rotated', $before));

    $writer->comment('staging', 'TOKEN', null, null);

    expect(file_get_contents($this->dir.'/staging.env'))->toBe(str_replace(' # api token', '', $before));
    expect(fn () => $writer->comment('staging', 'MISSING', null, 'x'))->toThrow(VaultException::class, 'is not defined');
});

it('refuses a comment for a file that cannot be edited structurally, and still sets the value without one', function (): void {
    file_put_contents($this->dir.'/staging.env', "A=\"multi\nline\"\nB=1\n");
    $writer = new VaultWriter($this->vault);

    expect(fn () => $writer->set('staging', 'B', '2', true, null, comment: 'x'))->toThrow(VaultException::class);

    $writer->set('staging', 'B', '2', true, null);

    expect(file_get_contents($this->dir.'/staging.env'))->toBe("A=\"multi\nline\"\nB=2\n");
});

it('lists the comment of the layer each value comes from', function (): void {
    file_put_contents($this->dir.'/default.env', "# base\nA=1\nB=1\n");
    file_put_contents($this->dir.'/staging.env', "A=2 # staging\nC=3\n");

    $rows = [];

    foreach ((new VaultLister($this->vault, new KeyResolver($this->dir)))->list('staging', null) as $row) {
        $rows[$row->name] = $row->comment;
    }

    expect($rows)->toBe(['A' => 'staging', 'B' => null, 'C' => null]);

    file_put_contents($this->dir.'/staging.env', "C=3\n");
    $rows = (new VaultLister($this->vault, new KeyResolver($this->dir)))->list('staging', null);

    expect($rows[0]->name)->toBe('A')
        ->and($rows[0]->comment)->toBe('base');
});
