<?php

declare(strict_types=1);

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-keys-'.bin2hex(random_bytes(4));
    $this->dir = $this->root.'/vault';
    mkdir($this->dir, 0777, true);
    $this->pair = KeyPair::generate();
    $this->reader = fn (array $env) => fn (string $k): ?string => $env[$k] ?? null;
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
    array_map(unlink(...), glob($this->root.'/*.txt') ?: []);
    rmdir($this->root);
});

it('returns null when nothing is configured', function (): void {
    expect((new KeyResolver($this->dir, ($this->reader)([])))->resolve('local'))->toBeNull();
});

it('prefers the explicit per-env key over everything else', function (): void {
    file_put_contents($this->dir.'/local.decrypt.key', KeyPair::generate()->secretKey());
    $resolver = new KeyResolver($this->dir, ($this->reader)([
        'VAULT_DECRYPTION_KEY_LOCAL' => $this->pair->secretKey(),
        'VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'exit 3',
        'VAULT_DECRYPTION_KEY' => KeyPair::generate()->secretKey(),
    ]));

    expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey());
});

it('prefers the per-env command over the generic key and the file', function (): void {
    file_put_contents($this->dir.'/local.decrypt.key', KeyPair::generate()->secretKey());
    $resolver = new KeyResolver($this->dir, ($this->reader)([
        'VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'printf %s '.escapeshellarg($this->pair->secretKey()),
        'VAULT_DECRYPTION_KEY' => KeyPair::generate()->secretKey(),
    ]));

    expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey());
});

it('maps dashes in the env name to underscores in the variable names', function (): void {
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_WEB_1' => $this->pair->secretKey()]));

    expect($resolver->resolve('web-1')?->publicKey())->toBe($this->pair->publicKey());
});

it('uses the generic key before the file when it matches the public key', function (): void {
    file_put_contents($this->dir.'/local.public.key', $this->pair->publicKey()."\n");
    file_put_contents($this->dir.'/local.decrypt.key', KeyPair::generate()->secretKey());
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()]));

    expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey());
});

it('ignores a generic key of another environment and falls through to the file', function (): void {
    $local = KeyPair::generate();
    file_put_contents($this->dir.'/local.public.key', $local->publicKey()."\n");
    file_put_contents($this->dir.'/local.decrypt.key', $local->secretKey()."\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()]));

    expect($resolver->resolve('local')?->publicKey())->toBe($local->publicKey());
});

it('returns null when the generic key does not match and nothing else exists', function (): void {
    file_put_contents($this->dir.'/local.public.key', KeyPair::generate()->publicKey()."\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()]));

    expect($resolver->resolve('local'))->toBeNull();
});

it('remembers that a generic key of another key pair was ignored', function (): void {
    file_put_contents($this->dir.'/local.public.key', KeyPair::generate()->publicKey()."\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()]));

    expect($resolver->ignoredGenericKey('local'))->toBeFalse()
        ->and($resolver->resolve('local'))->toBeNull()
        ->and($resolver->ignoredGenericKey('local'))->toBeTrue()
        ->and(VaultException::missingKey('local', ['A'], true)->getMessage())
        ->toContain('VAULT_DECRYPTION_KEY is set but does not match vault/local.public.key')
        ->and(VaultException::missingKey('local', ['A'])->getMessage())->not->toContain('is set but');
});

it('throws on a mismatching explicit per-env key or command and on a mismatching file', function (string $how): void {
    file_put_contents($this->dir.'/local.public.key', KeyPair::generate()->publicKey()."\n");
    $env = match ($how) {
        'key' => ['VAULT_DECRYPTION_KEY_LOCAL' => $this->pair->secretKey()],
        'command' => ['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'printf %s '.escapeshellarg($this->pair->secretKey())],
        default => [],
    };

    if ($how === 'file') {
        file_put_contents($this->dir.'/local.decrypt.key', $this->pair->secretKey());
    }

    (new KeyResolver($this->dir, ($this->reader)($env)))->resolve('local');
})->throws(VaultException::class, 'does not match')->with(['key', 'command', 'file']);

it('names the accepted variables when the key is missing', function (): void {
    expect(VaultException::missingKey('web-1', ['A'])->getMessage())
        ->toContain('VAULT_DECRYPTION_KEY_WEB_1')
        ->toContain('VAULT_DECRYPTION_KEY_COMMAND_WEB_1')
        ->toContain('or VAULT_DECRYPTION_KEY,')
        ->toContain('vault/web-1.decrypt.key');
});

it('rejects invalid environment names', function (): void {
    (new KeyResolver($this->dir, ($this->reader)([])))->resolve('../x');
})->throws(VaultException::class, 'invalid environment name');

it('runs the command in the repo root and trims output', function (): void {
    file_put_contents($this->root.'/key.txt', $this->pair->secretKey()."\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'cat key.txt']));

    expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey());
});

it('fails with the exit code but not the output when the command fails', function (): void {
    $resolver = new KeyResolver($this->dir, ($this->reader)([
        'VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'echo TOPSECRET; exit 3',
    ]));

    try {
        $resolver->resolve('local');
        $this->fail('expected exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('exit code 3')->not->toContain('TOPSECRET');
    }
});

it('fails on empty command output', function (): void {
    (new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'true'])))->resolve('local');
})->throws(VaultException::class, 'empty output');

it('reads the key file', function (): void {
    file_put_contents($this->dir.'/local.decrypt.key', $this->pair->secretKey()."\n");

    expect((new KeyResolver($this->dir, ($this->reader)([])))->resolve('local')?->publicKey())
        ->toBe($this->pair->publicKey());
});

it('memoizes the command per env', function (): void {
    $counter = $this->root.'/count';
    $cmd = sprintf('echo x >> %s; printf %%s %s', escapeshellarg($counter), escapeshellarg($this->pair->secretKey()));
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => $cmd]));
    $resolver->resolve('local');
    $resolver->resolve('local');

    expect(file($counter))->toHaveCount(1);
    unlink($counter);
});

it('forgets memoized keys, so the command runs again', function (): void {
    $counter = $this->root.'/count';
    $cmd = sprintf('echo x >> %s; printf %%s %s', escapeshellarg($counter), escapeshellarg($this->pair->secretKey()));
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => $cmd]));
    $resolver->resolve('local');
    $resolver->forget('other');
    $resolver->resolve('local');
    $resolver->forget('local');
    $resolver->resolve('local');
    $resolver->forget();
    $resolver->resolve('local');

    expect(file($counter))->toHaveCount(3);
    unlink($counter);
});

it('times out a slow key command after the configured number of seconds', function (): void {
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'sleep 5']), 1);
    $started = microtime(true);

    expect(fn () => $resolver->resolve('local'))->toThrow(VaultException::class, 'timed out after 1s')
        ->and(microtime(true) - $started)->toBeLessThan(4.0);
});

it('accepts a key that matches the public key file', function (): void {
    file_put_contents($this->dir.'/production.public.key', $this->pair->publicKey()."\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()]));

    expect($resolver->resolve('production'))->not->toBeNull();
});

it('names the source of a malformed key', function (array $env, string $source): void {
    $resolver = new KeyResolver($this->dir, ($this->reader)($env));

    expect(fn () => $resolver->resolve('local'))->toThrow(VaultException::class, $source.' is not a valid key');
})->with([
    'generic' => [['VAULT_DECRYPTION_KEY' => 'not-a-key'], 'VAULT_DECRYPTION_KEY'],
    'explicit' => [['VAULT_DECRYPTION_KEY_LOCAL' => 'nope'], 'VAULT_DECRYPTION_KEY_LOCAL'],
]);

it('names the key file when it is malformed', function (): void {
    file_put_contents($this->dir.'/local.decrypt.key', 'garbage');

    (new KeyResolver($this->dir, ($this->reader)([])))->resolve('local');
})->throws(VaultException::class, 'local.decrypt.key is not a valid key');

it('tells whether a key command is configured and whether the key is memoized', function (): void {
    $dir = sys_get_temp_dir().'/kr-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $pair = KeyPair::generate();
    file_put_contents($dir.'/dev.public.key', $pair->publicKey()."\n");
    $env = ['VAULT_DECRYPTION_KEY_COMMAND_DEV' => 'echo '.escapeshellarg($pair->secretKey())];
    $resolver = new KeyResolver($dir, function (string $k) use (&$env): ?string {
        return $env[$k] ?? null;
    });

    expect($resolver->usesCommand('dev'))->toBeTrue()
        ->and($resolver->usesCommand('other'))->toBeFalse()
        ->and($resolver->isResolved('dev'))->toBeFalse();

    $resolver->resolve('dev');
    expect($resolver->isResolved('dev'))->toBeTrue();
    $resolver->forget('dev');
    expect($resolver->isResolved('dev'))->toBeFalse();

    $env['VAULT_DECRYPTION_KEY_DEV'] = $pair->secretKey();
    expect($resolver->usesCommand('dev'))->toBeFalse();

    unlink($dir.'/dev.public.key');
    rmdir($dir);
});
