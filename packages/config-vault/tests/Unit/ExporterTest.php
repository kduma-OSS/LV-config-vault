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

describe('public mode', function (): void {
    beforeEach(function (): void {
        $this->seal = fn (string $name, string $value): string => KeyPair::seal('production', $name, $value, $this->pair->publicKey());
        $this->pub = function (array $environment = [], array $only = ['VITE_', 'MIX_'], array $hidden = []) {
            $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();

            foreach ($environment as $name => $value) {
                $repository->set($name, $value);
            }

            $keys = new KeyResolver($this->dir, fn (string $k): ?string => $k === 'VAULT_DECRYPTION_KEY' ? $this->pair->secretKey() : null);

            return new Exporter(new Vault($this->dir), $keys, environment: $repository, loadedFromVault: $hidden);
        };
    });

    it('fails when a selected entry is encrypted', function (): void {
        ($this->write)('VITE_KEY='.($this->seal)('VITE_KEY', 'secret-value')."\n");

        expect(fn () => ($this->pub)()->render('production', null, ['VITE_'], 'json', true))
            ->toThrow(VaultException::class, 'VITE_KEY (encrypted) would be public in the bundle');
    });

    it('fails on a reference to an encrypted entry even with a key available and when the environment overrides it', function (array $environment): void {
        ($this->write)("VITE_DSN=\"https://\${DB_PASSWORD}@x\"\nDB_PASSWORD=".($this->seal)('DB_PASSWORD', 'secret-value')."\n");

        try {
            ($this->pub)($environment)->render('production', null, ['VITE_'], 'json', true);
            $this->fail('expected an exception');
        } catch (VaultException $e) {
            expect($e->getMessage())->toBe('VITE_DSN -> DB_PASSWORD (encrypted) would be public in the bundle')
                ->and($e->getMessage())->not->toContain('secret-value');
        }
    })->with([[[]], [['DB_PASSWORD' => 'env-pw']]]);

    it('names the whole chain through plain entries and reports every offender', function (): void {
        ($this->write)("VITE_A=\"\${B}\"\nB=\"\${C}\"\nC=".($this->seal)('C', 'x')."\nMIX_Z=\"\${C}\"\n");

        $violations = ($this->pub)()->publicViolations('production', null, ['VITE_', 'MIX_'], ['B']);

        expect($violations)->toBe([
            'VITE_A -> B -> C (encrypted) would be public in the bundle',
            'MIX_Z -> C (encrypted) would be public in the bundle',
        ]);
    });

    it('never decrypts and exports plain values; an environment-only name must be allowed', function (): void {
        ($this->write)("MIX_LABEL=\"\${CI_TOKEN}\"\nVITE_X=1\nS=".($this->seal)('S', 'x')."\n");
        $exporter = ($this->pub)(['CI_TOKEN' => 'tok', 'UNRELATED' => 'u']);

        expect(fn () => $exporter->render('production', null, ['MIX_', 'VITE_'], 'json', true))
            ->toThrow(VaultException::class, 'MIX_LABEL -> CI_TOKEN is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=CI_TOKEN (or add CI_TOKEN to public.references in vault/config.json) if it is meant to be public')
            ->and(json_decode($exporter->render('production', null, ['MIX_', 'VITE_'], 'json', true, ['CI_TOKEN']), true))->toBe(['MIX_LABEL' => 'tok', 'VITE_X' => '1']);
    });

    it('decides on names: an undefined unlisted name is a violation too', function (): void {
        ($this->write)("VITE_A=\"\${NOPE}\"\n");

        expect(($this->pub)()->publicViolations('production', null, ['VITE_']))->toBe(['VITE_A -> NOPE is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=NOPE (or add NOPE to public.references in vault/config.json) if it is meant to be public'])
            ->and(($this->pub)()->publicViolations('production', null, ['VITE_'], ['NOPE']))->toBe([]);
    });

    it('allows a reference to another exported entry', function (): void {
        ($this->write)("VITE_A=\"\${VITE_B}\"\nVITE_B=b\n");

        expect(($this->pub)()->publicViolations('production', null, ['VITE_']))->toBe([]);
    });

    it('does not let a listed name cover what it references itself, nor an encrypted one', function (): void {
        ($this->write)("VITE_A=\"\${APP_URL}\"\nAPP_URL=\"\${HOST}\"\nVITE_B=\"\${S}\"\nS=".($this->seal)('S', 'x')."\n");
        $exporter = ($this->pub)(['S' => 'env-s']);

        expect($exporter->publicViolations('production', null, ['VITE_'], ['APP_URL', 'S']))->toBe([
            'VITE_A -> APP_URL -> HOST is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=HOST (or add HOST to public.references in vault/config.json) if it is meant to be public',
            'VITE_B -> S (encrypted) would be public in the bundle',
        ])
            ->and($exporter->publicViolations('production', null, ['VITE_'], ['APP_URL', 'HOST', 'S']))->toBe(['VITE_B -> S (encrypted) would be public in the bundle']);
    });

    it('does not walk through a listed name the environment overrides', function (): void {
        ($this->write)("VITE_A=\"\${APP_URL}\"\nAPP_URL=\"\${HOST}\"\n");

        expect(($this->pub)(['APP_URL' => 'u'])->publicViolations('production', null, ['VITE_'], ['APP_URL']))->toBe([]);
    });

    it('allows what public.references of vault/config.json lists, with no flags; an invalid entry fails the export', function (): void {
        ($this->write)("VITE_A=\"\${APP_NAME}\"\nAPP_NAME=x\n");
        $exporter = ($this->pub)();

        expect(fn () => $exporter->render('production', null, ['VITE_'], 'json', true))->toThrow(VaultException::class, 'APP_NAME is neither exported nor allowed');

        file_put_contents($this->dir.'/config.json', '{"public": {"references": ["APP_NAME"]}}');
        expect(json_decode($exporter->render('production', null, ['VITE_'], 'json', true), true))->toBe(['VITE_A' => 'x']);

        file_put_contents($this->dir.'/config.json', '{"public": {"references": ["APP_NAME", "APP_KEY"]}}');
        expect(fn () => $exporter->render('production', null, ['VITE_'], 'json', true))->toThrow(VaultException::class, 'public.references[1]: APP_KEY: a key can never be public')
            ->and(fn () => $exporter->publicOverrides('production', null, ['VITE_']))->toThrow(VaultException::class, 'public.references[1]');
    });

    it('selects the vault public prefixes when --only is empty, and never a plain DB_HOST', function (): void {
        ($this->write)("DB_HOST=db\nVITE_A=1\nMIX_B=2\nPUSHER_KEY=3\n");
        $exporter = ($this->pub)();

        expect(json_decode($exporter->render('production', null, [], 'json', true), true))->toBe(['VITE_A' => '1', 'MIX_B' => '2']);

        file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_", "PUSHER_"]}}');

        $output = json_decode($exporter->render('production', null, [], 'json', true), true);
        expect(array_keys($output))->toBe(['VITE_A', 'PUSHER_KEY'])->and($output)->not->toHaveKey('DB_HOST');

        $dotenv = $exporter->render('production', null, [], 'dotenv', true);
        expect($dotenv)->not->toContain('DB_HOST')->and($dotenv)->not->toContain('MIX_B');
    });

    it('fails closed on an empty public.prefixes and never writes a plain DB_HOST', function (): void {
        ($this->write)("DB_HOST=db\nVITE_A=1\n");
        file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": []}}');
        $exporter = ($this->pub)();

        expect(fn () => $exporter->render('production', null, [], 'json', true))->toThrow(VaultException::class, 'public.prefixes must be a non-empty array')
            ->and(fn () => $exporter->render('production', null, [], 'dotenv', true))->toThrow(VaultException::class);
    });

    it('checks what it writes: a plain secret-looking name outside the prefixes is neither written nor judged', function (): void {
        ($this->write)('DB_PASSWORD='.($this->seal)('DB_PASSWORD', 'pw')."\nVITE_A=1\n");

        expect(json_decode(($this->pub)()->render('production', null, [], 'json', true), true))->toBe(['VITE_A' => '1']);
    });

    it('rejects a key selected by any prefix, plain or overridden by the environment', function (): void {
        file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["APP_"]}}');
        ($this->write)("APP_KEY=base64:abc\nAPP_NAME=n\n");

        foreach ([[], ['APP_KEY' => 'env-key']] as $environment) {
            expect(($this->pub)($environment)->publicViolations('production', null))->toBe(['APP_KEY is a key and can never be public'])
                ->and(fn () => ($this->pub)($environment)->render('production', null, [], 'json', true))->toThrow(VaultException::class, 'APP_KEY is a key and can never be public');
        }
    });

    it('fails the export on an unknown key in public, but not on an unknown top-level section', function (): void {
        ($this->write)("VITE_A=1\n");
        $exporter = ($this->pub)();

        file_put_contents($this->dir.'/config.json', '{"editor": {"theme": "dark"}, "public": {"references": []}}');
        expect(json_decode($exporter->render('production', null, [], 'json', true), true))->toBe(['VITE_A' => '1']);

        file_put_contents($this->dir.'/config.json', '{"public": {"prefix": ["VITE_"]}}');
        expect(fn () => $exporter->render('production', null, [], 'json', true))->toThrow(VaultException::class, 'unknown key in "public": prefix');
    });

    it('fails closed on invalid JSON, wrong types and invalid prefixes', function (string $json): void {
        ($this->write)("VITE_A=1\n");
        file_put_contents($this->dir.'/config.json', $json);

        expect(fn () => ($this->pub)()->render('production', null, ['VITE_'], 'json', true))->toThrow(VaultException::class, 'config.json');
    })->with(['{', '[]', '{"public": []}', '{"public": {"prefixes": "VITE_"}}', '{"public": {"prefixes": []}}', '{"public": {"prefixes": ["1X"]}}', '{"public": {"references": "A"}}']);

    it('accepts only --only prefixes that are public in the vault; a narrower one is fine', function (): void {
        ($this->write)("VITE_APP_A=1\nVITE_B=2\nPUSHER_KEY=3\n");
        $exporter = ($this->pub)();

        expect(fn () => $exporter->render('production', null, ['PUSHER_'], 'json', true))
            ->toThrow(VaultException::class, '--only=PUSHER_ is not a public prefix of the vault; add it to public.prefixes in vault/config.json')
            ->and(json_decode($exporter->render('production', null, ['VITE_APP_'], 'json', true), true))->toBe(['VITE_APP_A' => '1']);

        file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_", "PUSHER_"]}}');
        expect(json_decode($exporter->render('production', null, ['PUSHER_'], 'json', true), true))->toBe(['PUSHER_KEY' => '3']);
    });

    it('never allows keys, as list entry or as reference', function (): void {
        ($this->write)("VITE_A=\"\${APP_KEY}\"\nVITE_B=\"\${VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION}\"\n");

        expect(($this->pub)()->publicViolations('production', null, ['VITE_']))->toContain(
            'VITE_A -> APP_KEY is a key and can never be public',
            'VITE_B -> VAULT_DECRYPTION_KEY_COMMAND_PRODUCTION is a key and can never be public',
        )
            ->and(fn () => ($this->pub)()->publicViolations('production', null, ['VITE_'], ['VAULT_DECRYPTION_KEY_X']))->toThrow(VaultException::class, '--allow-ref=VAULT_DECRYPTION_KEY_X: a key can never be public')
            ->and(fn () => ($this->pub)()->render('production', null, ['VITE_'], 'json', true, ['APP_KEY']))->toThrow(VaultException::class, '--allow-ref=APP_KEY: a key can never be public')
            ->and(fn () => ($this->pub)()->publicViolations('production', null, ['VITE_'], ['APP_*']))->toThrow(VaultException::class, 'wildcards')
            ->and(fn () => ($this->pub)()->publicViolations('production', null, ['VITE_'], ['app']))->toThrow(VaultException::class, 'not a valid variable name');
    });

    it('exempts only exported vault entries: a prefix-matching name that only the environment defines is a violation', function (): void {
        ($this->write)("PUSHER_KEY=\"\${PUSHER_APP_SECRET}\"\n");
        file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["PUSHER_"]}}');
        $exporter = ($this->pub)(['PUSHER_APP_SECRET' => 'env-secret'], ['PUSHER_']);

        expect($exporter->publicViolations('production', null, ['PUSHER_']))->toBe([
            'PUSHER_KEY -> PUSHER_APP_SECRET is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=PUSHER_APP_SECRET (or add PUSHER_APP_SECRET to public.references in vault/config.json) if it is meant to be public',
        ])
            ->and(fn () => $exporter->render('production', null, ['PUSHER_'], 'json', true))->toThrow(VaultException::class, '--allow-ref=PUSHER_APP_SECRET');
    });

    it('fails when the prefix-matching referenced name is an encrypted vault entry', function (): void {
        file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["PUSHER_"]}}');
        ($this->write)("PUSHER_KEY=\"\${PUSHER_APP_SECRET}\"\nPUSHER_APP_SECRET=".($this->seal)('PUSHER_APP_SECRET', 'secret-value')."\n");

        expect(($this->pub)(['PUSHER_APP_SECRET' => 'env-secret'], ['PUSHER_'])->publicViolations('production', null, ['PUSHER_']))->toContain(
            'PUSHER_APP_SECRET (encrypted) would be public in the bundle',
            'PUSHER_KEY -> PUSHER_APP_SECRET (encrypted) would be public in the bundle',
        );
    });

    it('terminates on reference cycles', function (): void {
        ($this->write)("VITE_A=\"\${B}\"\nB=\"\${C}\"\nC=\"\${B}\"\n");

        expect(($this->pub)()->publicViolations('production', null, ['VITE_'], ['B', 'C']))->toBe([]);
    });

    it('lists selected names whose value comes from the environment and does not walk their vault value', function (): void {
        ($this->write)("VITE_A=\"\${B}\"\nVITE_O=\"\${UNLISTED}\"\nB=vault-b\n");
        $exporter = ($this->pub)(['VITE_O' => 'env-o', 'B' => 'env-b'], ['VITE_']);

        expect($exporter->publicOverrides('production', null, ['VITE_']))->toBe(['VITE_O'])
            ->and($exporter->publicViolations('production', null, ['VITE_'], ['B']))->toBe([])
            ->and(json_decode($exporter->render('production', null, ['VITE_'], 'json', true, ['B']), true))->toBe(['VITE_A' => 'env-b', 'VITE_O' => 'env-o']);
    });

    it('ignores names the environment holds only because the vault was loaded', function (): void {
        ($this->write)("VITE_A=\"\${B}\"\nB=vault-b\nVITE_O=vault-o\n");
        $exporter = ($this->pub)(['B' => 'loaded-b', 'VITE_O' => 'env-o'], ['VITE_'], ['B', 'VITE_O']);

        expect(json_decode($exporter->render('production', null, ['VITE_'], 'json', true, ['B']), true))->toEqual(['VITE_A' => 'vault-b', 'VITE_O' => 'vault-o'])
            ->and($exporter->publicOverrides('production', null, ['VITE_']))->toBe([]);
    });

    it('leaves the default mode unchanged', function (): void {
        ($this->write)("VITE_DSN=\"\${DB_PASSWORD}\"\nDB_PASSWORD=".($this->seal)('DB_PASSWORD', 'pw')."\n");

        expect(json_decode(($this->pub)()->render('production', null, ['VITE_'], 'json'), true))->toBe(['VITE_DSN' => 'pw']);
    });
});

it('never prints a reserved name, not even from the real environment', function (): void {
    $seed = KeyPair::generate()->secretKey();
    ($this->write)("VAULT_SIGNING_KEY=x\nVAULT_DECRYPTION_KEY=y\nVAULT_SIGNATURE_MODE=off\nPLAIN=1\n");

    foreach (['json', 'dotenv'] as $format) {
        $output = ($this->export)(['VAULT_SIGNING_KEY' => $seed, 'VAULT_DECRYPTION_KEY' => $seed, 'VAULT_SIGNATURE_MODE' => 'enforce'], [], $format);

        expect($output)->not->toContain($seed)->not->toContain('VAULT_')->toContain('PLAIN');
    }
});

it('never interpolates key material from the environment', function (string $name): void {
    ($this->write)("X=\"\${{$name}}\"\nY=\"a-\${{$name}}\"\n");

    $out = json_decode(($this->export)([$name => 'SEEDSEEDSEED', 'VAULT_DECRYPTION_KEY' => 'KEYKEYKEY']), true);

    expect(json_encode($out))->not->toContain('SEEDSEED')->not->toContain('KEYKEY')
        ->and($out['X'])->toBe("\${{$name}}"); // unset: the reference stays literal text
})->with(['VAULT_SIGNING_KEY', 'VAULT_DECRYPTION_KEY', 'VAULT_DECRYPTION_KEY_PRODUCTION', 'VAULT_SIGNING_KEY_COMMAND_X', 'VAULT_SIGNING_PUBLIC_KEYS']);
