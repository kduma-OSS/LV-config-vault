<?php

declare(strict_types=1);

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-test-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/{,.}[!.]*', GLOB_BRACE) ?: []);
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
    file_put_contents($this->dir.'/local.env', "A=vault:v1:abcdef01:12345678:QUFB\nB=plain\n");
    $entries = (new Vault($this->dir))->entries('local', null);

    expect($entries['A']->encrypted)->toBeTrue()
        ->and($entries['B']->encrypted)->toBeFalse()
        ->and(Vault::isEncrypted('vault:v1:x'))->toBeTrue();
});

it('rejects a malformed vault: value instead of loading it as a literal', function (string $value): void {
    file_put_contents($this->dir.'/local.env', 'A='.$value."\n");

    (new Vault($this->dir))->entries('local', null);
})->with(['vault:v2:AAAA', 'vault:v1:AAAA', 'vault:plain', 'vault:v1:zzzzzzzz:AAAA', 'vault:v1:abcdef01:QUFB', 'vault:v1:abcdef01:1234567:QUFB', 'vault:v1:abcdef01:123456789:QUFB', 'vault:v1:abcdef01:1234567G:QUFB', 'vault:v1:abcdef01:1234567A:QUFB'])->throws(VaultException::class, 'A starts with "vault:"');

it('names a corrupt public key file', function (): void {
    file_put_contents($this->dir.'/local.public.key', "not-a-key\n");

    (new Vault($this->dir))->publicKey('local');
})->throws(VaultException::class, 'local.public.key is not a valid key');

it('refuses to load an unknown environment or a variant without a file', function (): void {
    file_put_contents($this->dir.'/local.env', "A=1\n");
    $vault = new Vault($this->dir);
    $vault->assertLoadable('local', null);

    expect(fn () => $vault->assertLoadable('nosuch', null))->toThrow(VaultException::class, 'unknown environment')
        ->and(fn () => $vault->assertLoadable('local', 'web'))->toThrow(VaultException::class, 'local.web.env does not exist')
        ->and(fn () => $vault->check('nosuch'))->toThrow(VaultException::class, 'unknown environment');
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

it('decrypts every entry through one routine and needs the key only for encrypted ones', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/local.env', 'A=plain'."\nB=".KeyPair::seal('local', 'B', 'secret', $pair->publicKey())."\n");
    $vault = new Vault($this->dir);
    $keys = new KeyResolver($this->dir, fn (string $k): ?string => $k === 'VAULT_DECRYPTION_KEY' ? $pair->secretKey() : null);
    $none = new KeyResolver($this->dir, fn (): ?string => null);
    $entries = $vault->entries('local', null);

    expect($vault->decrypt('local', $entries, $keys))->toBe(['A' => 'plain', 'B' => 'secret'])
        ->and($vault->decrypt('local', ['A' => $entries['A']], $none))->toBe(['A' => 'plain'])
        ->and(fn () => $vault->decrypt('local', $entries, $none))->toThrow(VaultException::class, 'no decryption key');
});

it('tells when only the generic key was ignored for not matching', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/local.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/local.env', 'B='.KeyPair::seal('local', 'B', 'x', $pair->publicKey())."\n");
    $vault = new Vault($this->dir);
    $keys = new KeyResolver($this->dir, fn (string $k): ?string => $k === 'VAULT_DECRYPTION_KEY' ? KeyPair::generate()->secretKey() : null);

    expect(fn () => $vault->decrypt('local', $vault->entries('local', null), $keys))
        ->toThrow(VaultException::class, 'VAULT_DECRYPTION_KEY is set but does not match vault/local.public.key');
});

it('knows an environment by its base layer or its public key', function (): void {
    $vault = new Vault($this->dir);

    expect($vault->isKnownEnvironment('local'))->toBeFalse();

    file_put_contents($this->dir.'/local.public.key', "x\n");
    file_put_contents($this->dir.'/stage.env', "A=1\n");

    expect($vault->isKnownEnvironment('local'))->toBeTrue()
        ->and($vault->isKnownEnvironment('stage'))->toBeTrue();
});

it('checks the vault without any private key', function (): void {
    $pair = KeyPair::generate();
    $stale = KeyPair::generate();
    $vault = new Vault($this->dir);
    expect((new Vault($this->dir.'/missing'))->check())->toBe([]);

    $vault->ensureGitignore();
    file_put_contents($this->dir.'/local.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/local.env', 'OK='.KeyPair::seal('local', 'OK', 'x', $pair->publicKey())."\n");
    file_put_contents($this->dir.'/default.env', "A=1\n");
    expect($vault->check())->toBe([]);

    file_put_contents($this->dir.'/local.web.env', 'OLD='.KeyPair::seal('local', 'OLD', 'x', $stale->publicKey())."\n");
    file_put_contents($this->dir.'/local.bad.env', "BAD=vault:v1:AAAA\n");
    file_put_contents($this->dir.'/local.dup.env', "D=1\nD=2\n");
    file_put_contents($this->dir.'/default.x.env', "A=1\n");
    file_put_contents($this->dir.'/staging.env', 'S='.KeyPair::seal('staging', 'S', 'x', $pair->publicKey())."\n");
    file_put_contents($this->dir.'/a.b.c.env', "A=1\n");
    file_put_contents($this->dir.'/broken.env', "=x\n");

    $problems = implode("\n", $vault->check());

    expect($problems)->toContain('OLD in local.web.env was encrypted with a different key')
        ->toContain('local.bad.env: BAD starts with "vault:" but is not in the vault:v1')
        ->toContain('D is defined more than once in local.dup.env')
        ->toContain('default.x.env is not a valid layer file name')
        ->toContain('public key for environment "staging" not found')
        ->toContain('a.b.c.env is not a valid layer file name')
        ->toContain('broken.env')
        ->not->toContain('OK in');

    expect(implode("\n", $vault->check('local')))->toContain('OLD in local.web.env')->not->toContain('staging')
        ->and(fn () => $vault->check('../x'))->toThrow(VaultException::class);

    file_put_contents($this->dir.'/default.env', 'A='.KeyPair::seal('local', 'A', 'x', $pair->publicKey())."\n");
    expect(implode("\n", $vault->check('local')))->toContain('plain values only');
});

it('exists only with a layer or a public key, not with .gitignore alone', function (): void {
    $vault = new Vault($this->dir);
    expect($vault->exists())->toBeFalse();

    $vault->ensureGitignore();
    expect($vault->exists())->toBeFalse();

    file_put_contents($this->dir.'/default.env', "A=1\n");
    expect($vault->exists())->toBeTrue();
});

it('ignores private keys but not wrapped ones, from vault/.gitignore alone', function (): void {
    $repo = sys_get_temp_dir().'/vault-git-'.bin2hex(random_bytes(4));
    mkdir($repo.'/vault', 0777, true);
    exec('git init -q '.escapeshellarg($repo));
    (new Vault($repo.'/vault'))->ensureGitignore();

    $ignored = static function (string $path) use ($repo): bool {
        exec('git -C '.escapeshellarg($repo).' check-ignore -q '.escapeshellarg($path), result_code: $code);

        return $code === 0;
    };

    expect($ignored('vault/production.decrypt.key'))->toBeTrue()
        ->and($ignored('vault/production.decrypt.key.bak'))->toBeTrue()
        ->and($ignored('vault/.vault-abc'))->toBeTrue()
        ->and($ignored('vault/production.decrypt.key.age'))->toBeFalse()
        ->and($ignored('vault/production.public.key'))->toBeFalse()
        ->and($ignored('vault/production.env'))->toBeFalse();

    exec('rm -rf '.escapeshellarg($repo));
});

it('reports encrypted VITE_ and MIX_ values as public', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/local.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/local.env', 'VITE_A='.KeyPair::seal('local', 'VITE_A', 'x', $pair->publicKey())."\nMIX_B=".KeyPair::seal('local', 'MIX_B', 'x', $pair->publicKey())."\nVITE_OK=plain\nSECRET=".KeyPair::seal('local', 'SECRET', 'x', $pair->publicKey())."\n");
    (new Vault($this->dir))->ensureGitignore();

    $problems = (new Vault($this->dir))->check();

    expect($problems)->toHaveCount(2)
        ->and(implode("\n", $problems))->toContain('VITE_A would be public', 'MIX_B would be public')
        ->and((new Vault($this->dir))->isPublicName('VITE_X'))->toBeTrue()
        ->and((new Vault($this->dir))->isPublicName('APP_VITE_X'))->toBeFalse();
});

it('lints public chains per variant set, so a later variant cannot mask an earlier one', function (): void {
    $pair = KeyPair::generate();
    $secret = KeyPair::seal('production', 'DB_PASSWORD', 'x', $pair->publicKey());
    file_put_contents($this->dir.'/production.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/production.env', "VITE_DSN=plain\nDB_PASSWORD=$secret\n");
    file_put_contents($this->dir.'/production.web.env', "VITE_DSN=\"\${DB_PASSWORD}\"\n");
    file_put_contents($this->dir.'/production.worker.env', "VITE_DSN=plain2\n");
    (new Vault($this->dir))->ensureGitignore();

    expect((new Vault($this->dir))->check())->toBe([
        'Vault: VITE_DSN -> DB_PASSWORD (encrypted) would be public in the bundle [production/web]',
    ]);
});

it('reports a public chain of the base environment once, without a variant', function (): void {
    $pair = KeyPair::generate();
    $secret = KeyPair::seal('production', 'DB_PASSWORD', 'x', $pair->publicKey());
    file_put_contents($this->dir.'/production.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/production.env', "VITE_DSN=\"\${DB_PASSWORD}\"\nDB_PASSWORD=$secret\n");
    file_put_contents($this->dir.'/production.web.env', "OTHER=1\n");
    file_put_contents($this->dir.'/production.worker.env', "OTHER=2\n");
    (new Vault($this->dir))->ensureGitignore();

    expect((new Vault($this->dir))->check())->toBe([
        'Vault: VITE_DSN -> DB_PASSWORD (encrypted) would be public in the bundle [production]',
    ]);
});

it('flags an unlisted public reference and accepts it when allowed, validating the list', function (): void {
    file_put_contents($this->dir.'/production.env', "VITE_NAME=\"\${APP_NAME}\"\nAPP_NAME=x\nVITE_B=\"\${VITE_NAME}\"\n");
    (new Vault($this->dir))->ensureGitignore();
    $vault = new Vault($this->dir);

    expect($vault->check())->toBe(['Vault: VITE_NAME -> APP_NAME is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=APP_NAME (or add APP_NAME to public.references in vault/config.json) if it is meant to be public [production]'])
        ->and($vault->check(null, ['APP_NAME']))->toBe([])
        ->and(fn () => $vault->check(null, ['APP_KEY']))->toThrow(VaultException::class, '--allow-ref=APP_KEY: a key can never be public');
});

it('reads vault/config.json: defaults without a file, prefixes replace the defaults, references union with the argument', function (): void {
    file_put_contents($this->dir.'/production.env', "VITE_NAME=\"\${APP_NAME}\"\nVITE_B=\"\${OTHER}\"\n");
    (new Vault($this->dir))->ensureGitignore();
    $vault = new Vault($this->dir);

    expect($vault->config()->prefixes)->toBe(['VITE_', 'MIX_'])->and($vault->config()->references)->toBe([])->and($vault->config()->problems)->toBe([]);

    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_", "PUSHER_"], "references": ["APP_NAME", "APP_NAME"]}}');

    expect($vault->config()->prefixes)->toBe(['VITE_', 'PUSHER_'])
        ->and($vault->config()->references)->toBe(['APP_NAME'])
        ->and($vault->check())->toHaveCount(1)->and($vault->check()[0])->toContain('VITE_B -> OTHER')
        ->and($vault->check(null, ['OTHER']))->toBe([])
        ->and($vault->isPublicName('PUSHER_X'))->toBeTrue()
        ->and($vault->isPublicName('MIX_X'))->toBeFalse()
        ->and($vault->publicNameMessage('PUSHER_X'))->toContain('(VITE_*/PUSHER_* are inlined');

    unlink($this->dir.'/config.json'); // read fresh every time
    expect($vault->config()->references)->toBe([])->and($vault->isPublicName('MIX_X'))->toBeTrue();
});

it('reports problems of vault/config.json instead of throwing, falling back to the defaults and valid references', function (): void {
    file_put_contents($this->dir.'/production.env', "A=1\n");
    (new Vault($this->dir))->ensureGitignore();
    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_", "a b"], "references": ["OK_NAME", "APP_KEY", "APP_*", "not valid", 5]}, "future": {}}');
    $vault = new Vault($this->dir);

    expect($vault->config()->prefixes)->toBe(['VITE_', 'MIX_'])
        ->and($vault->config()->references)->toBe(['OK_NAME'])
        ->and($vault->check())->toBe([
            'Vault: config.json has an unknown key: future.',
            'Vault: config.json: public.prefixes[1] is not a valid prefix (letters, digits, "_" and ".", not starting with a digit).',
            'Vault: config.json: public.references[1]: APP_KEY: a key can never be public',
            'Vault: config.json: public.references[2]: wildcards are not supported, list exact names',
            'Vault: config.json: public.references[3]: not a valid variable name',
            'Vault: config.json: public.references[4] must be a string.',
        ])
        ->and(fn () => $vault->check(null, ['APP_KEY']))->toThrow(VaultException::class, '--allow-ref=APP_KEY');
});

it('reports invalid JSON, a non-object and an unknown top-level key as check problems; only the first two and "public" problems block the export', function (): void {
    file_put_contents($this->dir.'/production.env', "A=1\n");
    (new Vault($this->dir))->ensureGitignore();
    $vault = new Vault($this->dir);

    foreach (['{' => 'is not valid JSON', '[]' => 'must be a JSON object', '"x"' => 'must be a JSON object'] as $json => $problem) {
        file_put_contents($this->dir.'/config.json', $json);
        expect($vault->check()[0])->toContain($problem)->and($vault->config()->exportProblems)->not->toBe([])->and($vault->config()->prefixes)->toBe(['VITE_', 'MIX_']);
    }

    file_put_contents($this->dir.'/config.json', '{"ui": {}}');
    expect($vault->check())->toBe(['Vault: config.json has an unknown key: ui.'])->and($vault->config()->exportProblems)->toBe([]);
});

it('never echoes a value or an unsafe key of vault/config.json', function (): void {
    file_put_contents($this->dir.'/production.env', "A=1\n");
    (new Vault($this->dir))->ensureGitignore();
    file_put_contents($this->dir.'/config.json', json_encode([
        "bad\xff\x1b[31mkey" => 1,
        'public' => ['prefixes' => ['s3cr3t value', 'VITE_', 'VITE_'], 'references' => ['CI_TOKEN=s3cr3t-value', "BAD\xff\x1b[31mNAME"], "ev\x1bil" => 1],
    ], JSON_INVALID_UTF8_SUBSTITUTE));
    $problems = (new Vault($this->dir))->check();

    expect(implode("\n", $problems))->not->toContain('s3cr3t')->and(implode("\n", $problems))->not->toContain("\x1b")
        ->and(json_encode($problems, JSON_THROW_ON_ERROR))->toBeString()
        ->and($problems)->toContain('Vault: config.json has an unknown key.')
        ->and($problems)->toContain('Vault: config.json has an unknown key in "public".');
});

it('lints public chains of the declared prefixes and stops linting the ones no longer declared', function (): void {
    $pair = KeyPair::generate();
    $secret = KeyPair::seal('production', 'PUSHER_APP_SECRET', 'x', $pair->publicKey());
    file_put_contents($this->dir.'/production.public.key', $pair->publicKey()."\n");
    file_put_contents($this->dir.'/production.env', "PUSHER_KEY=\"\${PUSHER_APP_SECRET}\"\nPUSHER_APP_SECRET=$secret\nMIX_X=\"\${NOPE}\"\n");
    (new Vault($this->dir))->ensureGitignore();
    $vault = new Vault($this->dir);

    expect(implode("\n", $vault->check()))->toContain('MIX_X -> NOPE')->not->toContain('PUSHER_KEY');

    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_", "PUSHER_"]}}');
    $problems = implode("\n", $vault->check());
    expect($problems)->toContain('PUSHER_APP_SECRET would be public', 'PUSHER_KEY -> PUSHER_APP_SECRET (encrypted)')->not->toContain('MIX_X');

    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["VITE_"]}}');
    expect($vault->check())->toBe([]);
});

it('reports a key under a public prefix in check()', function (): void {
    file_put_contents($this->dir.'/production.env', "APP_KEY=base64:abc\n");
    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["APP_"]}}');
    (new Vault($this->dir))->ensureGitignore();

    expect((new Vault($this->dir))->check())->toBe(['Vault: APP_KEY is a key and can never be public [production]']);
});

it('lists environments and variants from valid files only', function (): void {
    $pair = KeyPair::generate();
    file_put_contents($this->dir.'/default.env', "A=1\n");
    file_put_contents($this->dir.'/production.env', "A=1\n");
    file_put_contents($this->dir.'/production.web.env', "A=1\n");
    file_put_contents($this->dir.'/production.app.env', "A=1\n");
    file_put_contents($this->dir.'/staging.web.env', "A=1\n"); // only a variant file
    file_put_contents($this->dir.'/qa.public.key', $pair->publicKey()); // only a public key
    file_put_contents($this->dir.'/default.public.key', $pair->publicKey());
    file_put_contents($this->dir.'/default.web.env', "A=1\n");
    file_put_contents($this->dir.'/bad name.env', "A=1\n");
    file_put_contents($this->dir.'/a.b.c.env', "A=1\n");
    file_put_contents($this->dir.'/bad name.public.key', $pair->publicKey());
    file_put_contents($this->dir.'/.env', "A=1\n");
    $vault = new Vault($this->dir);

    expect($vault->environments())->toBe(['production', 'qa', 'staging'])
        ->and($vault->variants('production'))->toBe(['app', 'web'])
        ->and($vault->variants('staging'))->toBe(['web'])
        ->and($vault->variants('qa'))->toBe([])
        ->and($vault->variants('unknown'))->toBe([])
        ->and(fn () => $vault->variants('bad name'))->toThrow(VaultException::class)
        ->and(fn () => $vault->variants('a/b'))->toThrow(VaultException::class);

    $problems = implode("\n", $vault->check());

    expect($problems)->toContain('bad name.env is not a valid layer file name')
        ->toContain('a.b.c.env is not a valid layer file name')
        ->toContain('default.web.env is not a valid layer file name');
});

it('has no environments in an empty or missing directory', function (): void {
    expect((new Vault($this->dir))->environments())->toBe([])
        ->and((new Vault($this->dir.'/missing'))->environments())->toBe([]);
});

it('keeps command names out of its messages', function (): void {
    $problems = implode("\n", (function (): array {
        file_put_contents($this->dir.'/production.env', "A=1\n");

        return (new Vault($this->dir))->check();
    })->call($this));

    expect($problems)->toContain('generating the keys of the environment creates it')
        ->and($problems)->not->toMatch('/vault:(keys|set|check)/')
        ->and((new Vault($this->dir))->publicNameMessage('VITE_X'))->not->toContain('vault:');
});

it('describes a dotenv syntax error without the offending text and without a dangling "at"', function (): void {
    $message = static fn (string $content): string => (function () use ($content): string {
        try {
            (new Parser)->parse($content);
        } catch (InvalidFileException $e) {
            return VaultException::dotenvSyntax('default.env', $e)->getMessage();
        }

        return '';
    })();

    expect($message("A B=hunter2\n"))->toBe('Vault: invalid file default.env: Failed to parse dotenv file. Encountered an invalid name.')
        ->and($message("A='hunter2' x\n"))->toBe('Vault: invalid file default.env: Failed to parse dotenv file. Encountered unexpected whitespace.');
});

it('checks disabled syntax, duplicates, shared ciphertexts and stale key IDs', function (): void {
    $vault = new Vault($this->dir);
    $live = KeyPair::generate();
    $stale = KeyPair::generate();
    $path = $this->dir.'/production.env';
    file_put_contents($this->dir.'/production.public.key', $live->publicKey());
    file_put_contents($path, "#~ this is not dotenv\n");

    expect(implode("\n", $vault->check()))->toContain('invalid disabled assignment on line 1');

    file_put_contents($path, "#~ EXAMPLE=one\n#~ EXAMPLE=two\n");
    expect(implode("\n", $vault->check()))->toContain('EXAMPLE has more than one disabled definition');

    $sealed = KeyPair::seal('production', 'SECRET', 'value', $stale->publicKey());
    file_put_contents($path, "#~ SECRET=$sealed\n");
    file_put_contents($this->dir.'/default.env', "#~ SECRET=$sealed\n");
    expect(implode("\n", $vault->check()))
        ->toContain('SECRET in production.env was encrypted with a different key')
        ->toContain('default.env')
        ->toContain('must contain plain values only');
});

it('identifies malformed parked assignments by file and line without including their values', function (): void {
    $path = $this->dir.'/production.env';
    file_put_contents($path, "ACTIVE=ordinary\n#~ KEY=\"hidden-marker-value\n#~ TOKEN=vault:hidden-ciphertext\n");
    $vault = new Vault($this->dir);

    $problems = implode("\n", $vault->check());
    expect($problems)->toContain('production.env', 'invalid disabled assignment on line 2', 'disabled assignment on line 3')
        ->not->toContain('hidden-marker-value', 'hidden-ciphertext')
        ->and(array_keys($vault->readLayer($path)))->toBe(['ACTIVE'])
        ->and(fn () => $vault->readDisabledLayer($path))->toThrow(VaultException::class, 'invalid disabled assignment on line 2');
});

it('fails for an invalid variant name instead of loading the base layer', function (): void {
    file_put_contents($this->dir.'/production.env', "A=1\n");
    $vault = new Vault($this->dir);

    expect(fn () => $vault->layerPaths('production', 'bad.variant'))->toThrow(VaultException::class, 'invalid variant name')
        ->and(fn () => $vault->entries('production', 'bad.variant'))->toThrow(VaultException::class, 'invalid variant name')
        ->and(fn () => $vault->assertLoadable('production', 'bad.variant'))->toThrow(VaultException::class, 'invalid variant name')
        ->and(fn () => $vault->assertLoadable('production', 'eu'))->toThrow(VaultException::class, 'eu') // valid but missing: as before
        ->and($vault->layerPaths('production', 'eu'))->toBe([$this->dir.'/production.env']);
});
