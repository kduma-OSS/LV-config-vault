<?php

declare(strict_types=1);

use Dotenv\Loader\Loader;
use Dotenv\Parser\Parser;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;
use KDuma\ConfigVault\Exporter;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultLoader;

function vaultRepo(): RepositoryInterface
{
    return RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->immutable()->make();
}

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-boot-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->pair = KeyPair::generate();
    $this->repo = vaultRepo();
    $this->write = fn (string $file, string $content) => file_put_contents($this->dir.'/'.$file, $content);
    $this->seal = fn (string $v, string $env = 'production', string $name = 'SECRET'): string => KeyPair::seal($env, $name, $v, $this->pair->publicKey());
    $this->boot = function (array $env = []) {
        $keys = new KeyResolver($this->dir, fn (string $k): ?string => $env[$k] ?? null);

        return new VaultLoader(new Vault($this->dir), $this->repo, $keys);
    };
    // no key resolver: plain entries only
    $this->bootPlain = fn () => new VaultLoader(new Vault($this->dir), $this->repo);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

it('fills missing values and decrypts encrypted ones', function (): void {
    ($this->write)('production.env', 'PLAIN=a'."\n".'SECRET='.($this->seal)('s3cret')."\n");

    $loaded = ($this->boot)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()])->load('production', null);

    expect($loaded)->toBe(['PLAIN', 'SECRET'])
        ->and($this->repo->get('PLAIN'))->toBe('a')
        ->and($this->repo->get('SECRET'))->toBe('s3cret');
});

it('does not override a value defined before', function (): void {
    $this->repo->set('VT_EXT', 'external');
    ($this->write)('production.env', "VT_EXT=vault\nVT_NEW=1\n");

    expect(($this->boot)()->load('production', null))->toBe(['VT_NEW'])
        ->and($this->repo->get('VT_EXT'))->toBe('external');
});

it('does not override a value loaded from .env into the same repository', function (): void {
    // ImmutableWriter lets a writer overwrite what it loaded itself, so the explicit has() filter matters
    (new Loader)->load($this->repo, (new Parser)->parse("VT_DOTENV=from-dotenv\n"));
    ($this->write)('production.env', "VT_DOTENV=from-vault\n");

    ($this->boot)()->load('production', null);

    expect($this->repo->get('VT_DOTENV'))->toBe('from-dotenv');
});

it('interpolates plain values but keeps decrypted ones literal', function (): void {
    $this->repo->set('APP_NAME', 'djpromo');
    ($this->write)('production.env', 'URL=https://${APP_NAME}.pl'."\n".'RAW='.($this->seal)('${APP_NAME}', 'production', 'RAW')."\n");

    ($this->boot)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()])->load('production', null);

    expect($this->repo->get('URL'))->toBe('https://djpromo.pl')
        ->and($this->repo->get('RAW'))->toBe('${APP_NAME}');
});

it('throws listing names when the key is missing', function (): void {
    ($this->write)('production.env', 'A='.($this->seal)('TOPSECRET', 'production', 'A')."\nB=x\nC=".($this->seal)('y', 'production', 'C')."\n");

    try {
        ($this->boot)()->load('production', null);
        $this->fail('expected exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('A, C')->not->toContain('TOPSECRET');
    }

    expect($this->repo->has('B'))->toBeFalse();
});

it('loads only plain entries and skips encrypted ones silently without a key resolver', function (): void {
    ($this->write)('production.env', 'A='.($this->seal)('x', 'production', 'A')."\nB=plain\n");

    expect(($this->bootPlain)()->load('production', null))->toBe(['B'])
        ->and($this->repo->has('A'))->toBeFalse();
});

it('rejects encrypted values in default.env', function (): void {
    ($this->write)('default.env', 'A='.($this->seal)('x', 'production', 'A')."\n");

    ($this->bootPlain)()->load('production', null);
})->throws(VaultException::class, 'plain values only');

it('needs no key for a plain-only layer', function (): void {
    ($this->write)('production.env', "B=plain\n");

    expect(($this->boot)()->load('production', null))->toBe(['B']);
});

it('needs no key when the encrypted entry is already defined', function (): void {
    $this->repo->set('A', 'external');
    ($this->write)('production.env', 'A='.($this->seal)('x', 'production', 'A')."\n");

    expect(($this->boot)()->load('production', null))->toBe([]);
});

it('does not run the key command when nothing needs decrypting', function (): void {
    ($this->write)('production.env', "B=plain\n");

    expect(($this->boot)(['VAULT_DECRYPTION_KEY_COMMAND' => 'exit 9'])->load('production', null))->toBe(['B']);
});

it('throws on a wrong key without leaking values', function (): void {
    ($this->write)('production.env', 'A='.($this->seal)('TOPSECRET', 'production', 'A')."\n");

    try {
        ($this->boot)(['VAULT_DECRYPTION_KEY' => KeyPair::generate()->secretKey()])->load('production', null);
        $this->fail('expected exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('"A"')->not->toContain('TOPSECRET');
    }
});

it('applies variant layers', function (): void {
    ($this->write)('production.env', "A=base\n");
    ($this->write)('production.app.env', "A=app\n");

    ($this->boot)()->load('production', 'app');

    expect($this->repo->get('A'))->toBe('app');
});

it('loads a plain value that references a variable defined in another layer', function (): void {
    ($this->write)('default.env', 'VT_URL=https://${VT_HOST}/x'."\n".'VT_SELF=${VT_SELF}a'."\n");
    ($this->write)('production.env', "VT_HOST=example.test\n");

    $loaded = ($this->boot)()->load('production', null);

    expect($this->repo->get('VT_URL'))->toBe('https://example.test/x')
        ->and($loaded)->toBe(['VT_SELF', 'VT_HOST', 'VT_URL']);
});

it('resolves references over several passes and ignores names not in the vault', function (): void {
    $this->repo->set('VT_REAL', 'real');
    ($this->write)('default.env', 'VT_A=${VT_B}-${VT_REAL}-${VT_NOPE}'."\n");
    ($this->write)('production.env', 'VT_B=${VT_C}'."\nVT_C=c\n");

    ($this->boot)()->load('production', null);

    expect($this->repo->get('VT_A'))->toBe('c-real-${VT_NOPE}');
});

it('still loads entries of a reference cycle', function (): void {
    ($this->write)('production.env', 'VT_X=${VT_Y}'."\n".'VT_Y=${VT_X}'."\n");

    expect(($this->boot)()->load('production', null))->toHaveCount(2);
});

it('lets a plain value reference a decrypted one but never interpolates the decrypted one', function (): void {
    ($this->write)('production.env', 'VT_MSG="hi ${SECRET}"'."\n".'SECRET='.($this->seal)('${VT_MSG}')."\n");

    ($this->boot)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()])->load('production', null);

    expect($this->repo->get('VT_MSG'))->toBe('hi ${VT_MSG}')
        ->and($this->repo->get('SECRET'))->toBe('${VT_MSG}');
});

it('does not decrypt a ciphertext copied to another key', function (): void {
    ($this->write)('production.env', 'OTHER='.($this->seal)('x', 'production', 'SECRET')."\n");

    try {
        ($this->boot)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()])->load('production', null);
        $this->fail('expected exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('"OTHER"');
    }
});

it('decrypts a value moved between the base and the variant layer', function (): void {
    ($this->write)('production.app.env', 'SECRET='.($this->seal)('moved')."\n");

    ($this->boot)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()])->load('production', 'app');

    expect($this->repo->get('SECRET'))->toBe('moved');
});

it('loads and exports the same effective definition before and after a structure-only edit', function (array $parked, array $expected): void {
    $name = 'VITE_FEATURE';
    $layers = ['default.env' => 'shared', 'production.env' => 'base', 'production.web.env' => 'variant'];
    foreach ($layers as $file => $value) {
        $marker = in_array($value, $parked, true) ? '#~ ' : '';
        $layers[$file] = $marker.$name.'='.$value."\n";
        ($this->write)($file, $layers[$file]);
    }

    $layers['qa.env'] = '';
    ($this->write)('qa.env', '');

    $vault = new Vault($this->dir);
    $snapshot = static function (string $column) use ($vault, $name): array {
        $env = $column === 'qa' ? 'qa' : 'production';
        $variant = $column === 'web' ? 'web' : null;
        $repo = vaultRepo();
        $loaded = (new VaultLoader($vault, $repo))->load($env, $variant);
        $exporter = new Exporter($vault, new KeyResolver($vault->directory(), static fn (): ?string => null));
        $json = $exporter->render($env, $variant, format: 'json');
        $public = $exporter->render($env, $variant, format: 'json', public: true);

        return [$loaded, $repo->get($name), $json, $public];
    };

    $before = [];
    foreach ($expected as $column => $value) {
        $before[$column] = $snapshot($column);
        [$loaded, $effective, $json, $public] = $before[$column];
        $exported = $value === null ? [] : [$name => $value];

        expect($loaded)->toBe($value === null ? [] : [$name])
            ->and($effective)->toBe($value)
            ->and(json_decode($json, true))->toBe($exported)
            ->and(json_decode($public, true))->toBe($exported);
    }

    // a structure-only edit: headers, a note and a description in every layer
    foreach ($layers as $file => $line) {
        $layers[$file] = "\n# Section note\n\n# Feature setting\n".$line;
        ($this->write)($file, $layers[$file]);
    }
    foreach (array_keys($expected) as $column) {
        expect($snapshot($column))->toBe($before[$column]);
    }
    foreach ($layers as $file => $contents) {
        expect(file_get_contents($this->dir.'/'.$file))->toBe($contents);
    }
})->with([
    'parked variant inherits the base' => [['variant'], ['base' => 'base', 'web' => 'base', 'qa' => 'shared']],
    'parked base inherits default while the variant keeps its value' => [['base'], ['base' => 'shared', 'web' => 'variant', 'qa' => 'shared']],
    'parked default leaves active base and variant definitions' => [['shared'], ['base' => 'base', 'web' => 'variant', 'qa' => null]],
    'all definitions parked omit the name completely' => [['shared', 'base', 'variant'], ['base' => null, 'web' => null, 'qa' => null]],
]);

it('loads the frozen bytes of a vault that changed on disk after the freeze', function (): void {
    ($this->write)('production.env', "A=frozen\nB=1\n");
    $frozen = (new Vault($this->dir))->frozen();

    ($this->write)('production.env', "A=swapped\nB=1\nC=new\n");

    $loaded = (new VaultLoader($frozen, $this->repo))->load('production', null);

    expect($loaded)->toBe(['A', 'B'])
        ->and($this->repo->get('A'))->toBe('frozen')
        ->and($this->repo->get('C'))->toBeNull();
});

it('does not interpolate key material from the repository into another variable at boot', function (): void {
    ($this->write)('production.env', "X=\"\${VAULT_DECRYPTION_KEY}\"\nY=\"\${VAULT_SIGNING_KEY}\"\nZ=\"\${PLAIN}\"\n");
    $this->repo->set('VAULT_DECRYPTION_KEY', 'KEYKEYKEY');
    $this->repo->set('VAULT_SIGNING_KEY', 'SEEDSEED');
    $this->repo->set('PLAIN', 'ok');

    ($this->bootPlain)()->load('production', null);

    expect($this->repo->get('X'))->toBe('${VAULT_DECRYPTION_KEY}')
        ->and($this->repo->get('Y'))->toBe('${VAULT_SIGNING_KEY}')
        ->and($this->repo->get('Z'))->toBe('ok');
});

it('never loads reserved names, whatever a layer holds', function (): void {
    ($this->write)('production.env', "PLAIN=a\nVAULT_SIGNATURE_MODE=off\nVAULT_SIGNING_PUBLIC_KEYS=x\nVAULT_SIGNING_KEY=x\nVAULT_DECRYPTION_KEY_X=x\nVAULT_LOADED=x\n");

    $loaded = ($this->bootPlain)()->load('production', null);

    expect($loaded)->toBe(['PLAIN'])
        ->and($this->repo->has('VAULT_SIGNATURE_MODE'))->toBeFalse()
        ->and($this->repo->has('VAULT_DECRYPTION_KEY_X'))->toBeFalse()
        ->and($this->repo->has('VAULT_LOADED'))->toBeFalse();
});
