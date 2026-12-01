<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use KDuma\ConfigVault\KeyCommand;
use KDuma\ConfigVault\KeyEnvelope;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\PublicReferences;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-keys-'.bin2hex(random_bytes(4));
    $this->dir = $this->root.'/vault';
    mkdir($this->dir, 0777, true);
    $this->pair = KeyPair::generate();
    $this->reader = fn (array $env) => fn (string $k): ?string => $env[$k] ?? null;
});

afterEach(function (): void {
    $remove = function (string $path) use (&$remove): void {
        foreach (glob($path.'/{*,.[!.]*}', GLOB_BRACE) ?: [] as $entry) {
            is_dir($entry) ? $remove($entry) : unlink($entry);
        }

        rmdir($path);
    };
    $remove($this->root);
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

    expect($resolver->mayPrompt('dev'))->toBeTrue()
        ->and($resolver->mayPrompt('other'))->toBeFalse()
        ->and($resolver->isResolved('dev'))->toBeFalse();

    $resolver->resolve('dev');
    expect($resolver->isResolved('dev'))->toBeTrue();
    $resolver->forget('dev');
    expect($resolver->isResolved('dev'))->toBeFalse();

    $env['VAULT_DECRYPTION_KEY_DEV'] = $pair->secretKey();
    expect($resolver->mayPrompt('dev'))->toBeFalse();

    unlink($dir.'/dev.public.key');
    rmdir($dir);
});

/** An envelope that "decrypts" to a fixed key through a real KeyCommand, counting how often it was started. */
final class FakeKeyEnvelope implements KeyEnvelope
{
    public int $starts = 0;

    /** The $passStderr the last start() was asked for (the script itself always runs with false, so tests stay quiet). */
    public ?bool $passStderr = null;

    public function __construct(private readonly string $directory, private readonly string $key, private readonly bool $usable = true, private readonly string $script = 'printf %s "$0"') {}

    public function usable(string $env): bool
    {
        return $this->usable;
    }

    public function setupHint(string $env): string
    {
        return " fake setup hint for {$env}.";
    }

    public function decrypt(string $env): string
    {
        $command = $this->start($env);
        $command->wait();

        return $command->output();
    }

    public function start(string $env, array $environment = [], bool $passStderr = true): KeyCommand
    {
        $this->starts++;
        $this->passStderr = $passStderr;

        return KeyCommand::start(
            $env,
            ['sh', '-c', $this->script, $this->key],
            $env.'.decrypt.key.age',
            dirname($this->directory),
            120,
            $environment,
            passStderr: false,
            failure: fn (?int $exitCode, ?string $reason): VaultException => VaultException::envelopeFailed($env, $exitCode, $reason),
        );
    }
}

describe('envelope', function (): void {
    beforeEach(function (): void {
        file_put_contents($this->dir.'/local.public.key', $this->pair->publicKey()."\n");
        file_put_contents($this->dir.'/local.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
        $this->envelope = fn (bool $usable = true, ?string $key = null): FakeKeyEnvelope => new FakeKeyEnvelope($this->dir, $key ?? $this->pair->secretKey(), $usable);
    });

    it('reads the key through the envelope', function (): void {
        $resolver = new KeyResolver($this->dir, ($this->reader)([]));
        $resolver->useEnvelope($envelope = ($this->envelope)());

        expect($resolver->hasEnvelope())->toBeTrue()
            ->and($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey())
            ->and($envelope->starts)->toBe(1);
    });

    it('ignores the envelope unless it is enabled', function (): void {
        $envelope = ($this->envelope)();

        expect((new KeyResolver($this->dir, ($this->reader)([])))->resolve('local'))->toBeNull()
            ->and($envelope->starts)->toBe(0);
    });

    it('lets every other source win over the envelope', function (string $source): void {
        $secret = $this->pair->secretKey();
        $file = $source === 'decrypt.key';
        $env = match ($source) {
            'variable' => ['VAULT_DECRYPTION_KEY_LOCAL' => $secret],
            'command' => ['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'printf %s '.escapeshellarg($secret)],
            'generic key' => ['VAULT_DECRYPTION_KEY' => $secret],
            default => [],
        };
        $file && file_put_contents($this->dir.'/local.decrypt.key', $this->pair->secretKey());
        $resolver = new KeyResolver($this->dir, ($this->reader)($env));
        $resolver->useEnvelope($envelope = ($this->envelope)(key: 'would-not-match'));

        expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey())
            ->and($envelope->starts)->toBe(0);
    })->with(['variable', 'command', 'generic key', 'decrypt.key']);

    it('falls back to the envelope when the generic key belongs to another pair', function (): void {
        $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => KeyPair::generate()->secretKey()]));
        $resolver->useEnvelope(($this->envelope)());

        expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey())
            ->and($resolver->ignoredGenericKey('local'))->toBeTrue();
    });

    it('rejects an envelope holding a key of another pair', function (): void {
        $resolver = new KeyResolver($this->dir, ($this->reader)([]));
        $resolver->useEnvelope(($this->envelope)(key: KeyPair::generate()->secretKey()));

        $resolver->resolve('local');
    })->throws(VaultException::class, 'local.decrypt.key.age does not match');

    it('does not use an envelope that is not usable and points to the CLI', function (): void {
        $resolver = new KeyResolver($this->dir, ($this->reader)([]));
        $resolver->useEnvelope($envelope = ($this->envelope)(usable: false));

        expect($resolver->resolve('local'))->toBeNull()
            ->and($envelope->starts)->toBe(0)
            ->and($resolver->envelopeNeedsSetup('local'))->toBeTrue()
            ->and($resolver->envelopeHint('local'))->toBe(' fake setup hint for local.')
            ->and(VaultException::missingKey('local', ['A'], false, $resolver->envelopeHint('local'))->getMessage())->toContain('fake setup hint for local.')->not->toContain('standalone CLI')
            ->and(VaultException::missingKeyForRewrap('local', false, $resolver->envelopeHint('local'))->getMessage())->toContain('fake setup hint for local.')
            ->and(VaultException::missingKey('local', ['A'])->getMessage())->not->toContain('yubikey')
            ->and((new KeyResolver($this->dir, ($this->reader)([])))->envelopeHint('local'))
            ->toContain('only the standalone CLI (`config-vault`) reads it')->toContain('VAULT_DECRYPTION_KEY_COMMAND_LOCAL')
            ->and((new KeyResolver($this->dir, ($this->reader)([])))->envelopeHint('other'))->toBeNull();
    });

    it('drops a memoized null when the envelope is enabled', function (): void {
        $resolver = new KeyResolver($this->dir, ($this->reader)([]));

        expect($resolver->resolve('local'))->toBeNull()
            ->and($resolver->isResolved('local'))->toBeTrue();

        $resolver->useEnvelope($envelope = ($this->envelope)());

        expect($resolver->isResolved('local'))->toBeFalse()
            ->and($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey());

        $resolver->useEnvelope($envelope); // idempotent, a found key stays memoized
        expect($resolver->isResolved('local'))->toBeTrue()
            ->and($envelope->starts)->toBe(1);
    });

    it('may prompt only when the envelope would really be tried', function (): void {
        $off = new KeyResolver($this->dir, ($this->reader)([]));
        $on = new KeyResolver($this->dir, ($this->reader)([]));
        $on->useEnvelope(($this->envelope)(usable: false));
        $notUsable = $on->mayPrompt('local');
        $on->useEnvelope(($this->envelope)());
        $withKeyFile = new KeyResolver($this->dir, ($this->reader)([]));
        $withKeyFile->useEnvelope(($this->envelope)());

        expect($off->mayPrompt('local'))->toBeFalse()
            ->and($notUsable)->toBeFalse()
            ->and($on->mayPrompt('local'))->toBeTrue();

        file_put_contents($this->dir.'/local.decrypt.key', $this->pair->secretKey());

        expect($withKeyFile->mayPrompt('local'))->toBeFalse();

        unlink($this->dir.'/local.decrypt.key');
        $explicit = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_LOCAL' => 'x']));
        $explicit->useEnvelope(($this->envelope)());
        $generic = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => $this->pair->secretKey()]));
        $generic->useEnvelope(($this->envelope)());
        $wrongGeneric = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY' => KeyPair::generate()->secretKey()]));
        $wrongGeneric->useEnvelope(($this->envelope)());

        expect($explicit->mayPrompt('local'))->toBeFalse()
            ->and($generic->mayPrompt('local'))->toBeFalse()
            ->and($wrongGeneric->mayPrompt('local'))->toBeTrue();
    });

    it('tells which prompting source the key would come from', function (string $case, ?string $expected): void {
        $secret = $this->pair->secretKey();
        $command = 'printf %s '.escapeshellarg($secret);
        $env = match ($case) {
            'explicit key' => ['VAULT_DECRYPTION_KEY_LOCAL' => $secret, 'VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => $command],
            'key command', 'key command and envelope' => ['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => $command],
            'matching generic key' => ['VAULT_DECRYPTION_KEY' => $secret],
            'generic key of another pair' => ['VAULT_DECRYPTION_KEY' => KeyPair::generate()->secretKey()],
            default => [],
        };
        $case === 'key file' && file_put_contents($this->dir.'/local.decrypt.key', $secret);
        $resolver = new KeyResolver($this->dir, ($this->reader)($env));

        if ($case !== 'key command' && $case !== 'no envelope') {
            $resolver->useEnvelope(($this->envelope)(usable: $case !== 'unusable envelope'));
        }

        expect($resolver->promptsThrough('local'))->toBe($expected)
            ->and($resolver->mayPrompt('local'))->toBe($expected !== null)
            ->and($resolver->promptsThrough('Not valid!'))->toBeNull();
    })->with([
        ['explicit key', null],
        ['key command', 'command'],
        ['matching generic key', null],
        ['generic key of another pair', 'envelope'],
        ['key file', null],
        ['envelope', 'envelope'],
        ['unusable envelope', null],
        ['no envelope', null],
        ['key command and envelope', 'command'],
    ]);

    it('describes the configuration even when the key is memoized', function (string $source): void {
        $env = $source === 'command' ? ['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'printf %s '.escapeshellarg($this->pair->secretKey())] : [];
        $resolver = new KeyResolver($this->dir, ($this->reader)($env));
        $resolver->useEnvelope(($this->envelope)());
        $resolver->resolve('local');

        // as mayPrompt(): whether the key is memoized is isResolved() / needsUnlock()
        expect($resolver->isResolved('local'))->toBeTrue()
            ->and($resolver->needsUnlock('local'))->toBeFalse()
            ->and($resolver->mayPrompt('local'))->toBeTrue()
            ->and($resolver->promptsThrough('local'))->toBe($source);

        $resolver->forget('local');
        expect($resolver->needsUnlock('local'))->toBeTrue()->and($resolver->promptsThrough('local'))->toBe($source);
    })->with(['command', 'envelope']);

    it('starts the envelope in the background and memoizes the key on completion', function (): void {
        $resolver = new KeyResolver($this->dir, ($this->reader)([]));
        $resolver->useEnvelope($envelope = ($this->envelope)());

        $command = $resolver->startAsync('local', ['SOME_VAR' => '1']);
        expect($command)->toBeInstanceOf(KeyCommand::class)->and($command->source())->toBe('local.decrypt.key.age');
        $command->wait();
        $pair = $resolver->complete('local', $command);

        expect($pair->publicKey())->toBe($this->pair->publicKey())
            ->and($resolver->isResolved('local'))->toBeTrue()
            ->and($resolver->startAsync('local'))->toBeNull()
            ->and($envelope->starts)->toBe(1);
    });

    it('returns no async job for the envelope when it is not enabled or an earlier source wins', function (): void {
        $off = new KeyResolver($this->dir, ($this->reader)([]));
        $explicit = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_LOCAL' => $this->pair->secretKey()]));
        $explicit->useEnvelope($envelope = ($this->envelope)());

        expect($off->startAsync('local'))->toBeNull()->and($explicit->startAsync('local'))->toBeNull()->and($envelope->starts)->toBe(0);
    });

    it('prefers the key command over the envelope when starting asynchronously', function (): void {
        $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'printf %s '.escapeshellarg($this->pair->secretKey())]));
        $resolver->useEnvelope($envelope = ($this->envelope)(key: 'would-not-match'));

        $command = $resolver->startAsync('local');
        expect($command?->source())->toBe('VAULT_DECRYPTION_KEY_COMMAND_LOCAL');
        $command->wait();

        expect($resolver->complete('local', $command)->publicKey())->toBe($this->pair->publicKey())->and($envelope->starts)->toBe(0);
    });

    it('reports a failing envelope as an envelope error and memoizes nothing', function (): void {
        $resolver = new KeyResolver($this->dir, ($this->reader)([]));
        $resolver->useEnvelope(new FakeKeyEnvelope($this->dir, 'x', script: 'echo "Invalid PIN (2 tries remaining)" >&2; echo TOPSECRET; exit 1'));
        $command = $resolver->startAsync('local');
        $command->wait();

        try {
            $resolver->complete('local', $command);
            $this->fail('expected an exception');
        } catch (VaultException $e) {
            expect($e->getMessage())->toBe(VaultException::envelopeFailed('local', 1)->getMessage())->not->toContain('TOPSECRET')
                ->and($e->detail())->toBe(['Invalid PIN (2 tries remaining)']);
        }

        expect($resolver->isResolved('local'))->toBeFalse();
    });
});

it('startAsync returns null when the key is memoized or does not come from a command', function (): void {
    $cmd = 'printf %s '.escapeshellarg($this->pair->secretKey());
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => $cmd, 'VAULT_DECRYPTION_KEY_COMMAND_EXPL' => $cmd, 'VAULT_DECRYPTION_KEY_EXPL' => $this->pair->secretKey(), 'VAULT_DECRYPTION_KEY' => $this->pair->secretKey()]));

    expect($resolver->startAsync('other'))->toBeNull()
        ->and($resolver->startAsync('expl'))->toBeNull()
        ->and($resolver->startAsync('Bad Name'))->toBeNull();

    $command = $resolver->startAsync('local');
    expect($command)->toBeInstanceOf(KeyCommand::class);
    $command->wait();
    $resolver->complete('local', $command);

    expect($resolver->startAsync('local'))->toBeNull();
});

it('complete() memoizes the key and a failure memoizes nothing', function (): void {
    $counter = $this->root.'/runs.txt';
    $cmd = 'echo x >> '.escapeshellarg($counter).'; echo "Invalid PIN (1 try remaining)" >&2; exit 2';
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => $cmd]));
    $command = $resolver->startAsync('local');
    $command->wait();

    try {
        $resolver->complete('local', $command);
        $this->fail('expected a failure');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('exit code 2')->not->toContain('Invalid PIN')
            ->and($e->detail())->toBe(['Invalid PIN (1 try remaining)']);
    }

    expect($resolver->isResolved('local'))->toBeFalse();

    $command = $resolver->startAsync('local');
    expect($command)->not->toBeNull();
    $command->wait();
    expect(file($counter))->toHaveCount(2);

    $good = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => 'printf %s '.escapeshellarg($this->pair->secretKey())]));
    $command = $good->startAsync('local');
    $command->wait();
    $pair = $good->complete('local', $command);

    expect($good->isResolved('local'))->toBeTrue()->and($good->resolve('local'))->toBe($pair);
    unlink($counter);
});

it('keeps the key out of the message and the detail of a failing command', function (): void {
    $key = $this->pair->secretKey();
    $cmd = 'printf %s '.escapeshellarg($key).'; echo '.escapeshellarg('leak '.$key).' >&2; echo AGE-SECRET-KEY-1QQQQQQQQQQQQQ >&2; exit 1';
    $resolver = new KeyResolver($this->dir, ($this->reader)(['VAULT_DECRYPTION_KEY_COMMAND_LOCAL' => $cmd]));
    $command = $resolver->startAsync('local');
    $command->wait();

    try {
        $resolver->complete('local', $command);
        $this->fail('expected a failure');
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain($key)
            ->and(implode("\n", $e->detail()))->not->toContain($key)->not->toContain('AGE-SECRET-KEY-1Q')->toContain('leak [redacted]');
    }
});

it('strips ANSI sequences and control characters from stderr lines and redacts registered secrets', function (): void {
    $command = KeyCommand::start('local', "printf '\\033[31mred\\033[0m pin 123456\\r\\n\\n\\a\\377bad\\n' >&2; exit 1", 'X', sys_get_temp_dir(), 10, passStderr: false);
    $command->redact('123456');
    $command->wait();

    expect($command->stderrLines())->toBe(['red pin [redacted]', '?bad']);
});

it('redacts registered secrets only as whole tokens', function (): void {
    $command = KeyCommand::start('local', "printf 'serial 12345678\\nPIN: 123456\\nwas 123456 here\\nx1234567 123456.\\n' >&2; exit 1", 'X', sys_get_temp_dir(), 10, passStderr: false);
    $command->redact('123456');
    $command->wait();

    expect($command->stderrLines())->toBe(['serial 12345678', 'PIN: [redacted]', 'was [redacted] here', 'x1234567 [redacted].'])
        ->and($command->clean('Enter PIN for YubiKey with serial 12345678, not 123456'))->toBe('Enter PIN for YubiKey with serial 12345678, not [redacted]');
});

it('does not count paused time against the key command deadline', function (): void {
    $command = KeyCommand::start('local', 'sleep 4; printf done', 'X', sys_get_temp_dir(), 2, passStderr: false);
    $command->pauseClock();
    usleep(3_000_000); // longer than the deadline, still before the command ends

    expect($command->running())->toBeTrue();

    $command->resumeClock();
    $command->wait();

    expect($command->output())->toBe('done');
});

it('stops a running key command and reports an expired deadline', function (): void {
    $command = KeyCommand::start('local', 'sleep 5', 'X', sys_get_temp_dir(), 1, passStderr: false);
    $started = microtime(true);
    $command->wait();

    expect(fn () => $command->output())->toThrow(VaultException::class, 'timed out after 1s')
        ->and(microtime(true) - $started)->toBeLessThan(4.0);

    $other = KeyCommand::start('local', 'sleep 5', 'X', sys_get_temp_dir(), 60, passStderr: false);
    $other->stop();

    expect($other->running())->toBeFalse();
});

// A fixed key (43 base64 characters + padding) and variants of it: leading slash, '+' inside.
const KEY_A = 'ERERERERERERERERERERERERERERERERERERERERER8=';
const KEY_SLASH = '/RERERERERERERERERERERERERERERERERERERERER8=';

/** @return list<string> the stderr lines of a failed command */
function failedStderr(string $command, int $timeout = 10): array
{
    $c = KeyCommand::start('local', $command, 'X', sys_get_temp_dir(), $timeout, passStderr: false);
    $c->wait();

    try {
        $c->output(true);
    } catch (VaultException $e) {
        return $e->detail();
    }

    throw new RuntimeException('expected a failure');
}

it('keeps long paths in stderr and redacts only a standalone key-shaped token', function (): void {
    $path = 'age: error: open /Users/someone/Projects/my-application-name/vault/production.decrypt.key.age';
    $key = KEY_A;
    $command = KeyCommand::start('local', 'echo '.escapeshellarg($path).' >&2; echo '.escapeshellarg('bad key '.$key.' given').' >&2; echo ab >&2; echo 1234 pin 1 >&2; exit 1', 'X', sys_get_temp_dir(), 10, passStderr: false);
    $command->redact('1');
    $command->redact('1234');
    $command->wait();

    expect($command->stderrLines())->toBe([$path, 'bad key [redacted] given', 'ab', '[redacted] pin 1']);
});

it('redacts a key that starts with a slash, and one preceded by = or :', function (string $line, string $expected): void {
    expect(failedStderr('echo '.escapeshellarg($line).' >&2; exit 1'))->toBe([$expected]);
})->with([
    'slash key' => ['bad key '.KEY_SLASH.' given', 'bad key [redacted] given'],
    'plain key' => ['bad key '.KEY_A.' given', 'bad key [redacted] given'],
    'NAME=key' => ['VAULT_DECRYPTION_KEY='.KEY_A, 'VAULT_DECRYPTION_KEY=[redacted]'],
    'NAME=slash key' => ['VAULT_DECRYPTION_KEY='.KEY_SLASH, 'VAULT_DECRYPTION_KEY=[redacted]'],
    'colon' => ['key:'.KEY_A, 'key:[redacted]'],
    'quoted' => ["key '".KEY_A."'", "key '[redacted]'"],
    'unpadded' => ['key '.rtrim(KEY_A, '=').' x', 'key [redacted] x'],
]);

it('keeps the key out of an xtrace of the command', function (): void {
    $lines = failedStderr("sh -xc 'KEY=".KEY_A."; exit 3'");

    expect(implode("\n", $lines))->not->toContain('ERERERERERER')->toContain('KEY=[redacted]')->toContain('exit 3');
});

it('keeps a key that straddles the shown-size cut out of the lines', function (): void {
    foreach (range(4000, 4100, 7) as $pad) { // the key lands on either side of the cut for some of these
        $lines = failedStderr('{ head -c 20 /dev/zero | tr "\\0" a; echo; printf "%s " '.escapeshellarg(KEY_A).'; head -c '.$pad.' /dev/zero | tr "\\0" x; } >&2; exit 1');

        expect(implode("\n", $lines))->not->toContain('ERERERER');
    }
    // the same with the key at the very start of an over-long stream (cut of the raw buffer)
    $lines = failedStderr('{ printf "%s " '.escapeshellarg(KEY_A).'; head -c 16350 /dev/zero | tr "\\0" x; } >&2; exit 1');
    $lines = array_merge($lines, failedStderr('{ printf "%s\n" '.escapeshellarg('k '.KEY_A).'; head -c 16370 /dev/zero | tr "\\0" x; } >&2; exit 1'));

    expect(implode("\n", $lines))->not->toContain('ERERERER');
});

it('drops the partial first line after a cut', function (): void {
    $lines = failedStderr('{ head -c 3000 /dev/zero | tr "\\0" a; echo; head -c 3000 /dev/zero | tr "\\0" b; echo; echo last; } >&2; exit 1');

    expect($lines)->toBe([str_repeat('b', 3000), 'last']);
});

it('does not replace a short stdout in the stderr lines', function (): void {
    expect(failedStderr("echo 0; echo 'code 0 of 10 recipients' >&2; exit 1"))->toBe(['code 0 of 10 recipients']);
});

it('redacts the stdout of a failed command when it is long enough', function (): void {
    expect(failedStderr("echo secret-token; echo 'oops secret-token here' >&2; exit 1"))->toBe(['oops [redacted] here']);
});

it('treats a timeout of 0 as no timeout', function (): void {
    $command = KeyCommand::start('local', 'sleep 1; printf done', 'X', sys_get_temp_dir(), 0, passStderr: false);
    $command->wait();

    expect($command->output())->toBe('done');
});

it('stops the whole process tree of a key command', function (string $shell): void {
    $marker = '30.'.random_int(100000, 999999); // a unique sleep duration identifies the orphan
    $command = KeyCommand::start('local', str_replace('30', $marker, $shell), 'X', sys_get_temp_dir(), 60, passStderr: false);
    $alive = static function () use ($marker): bool {
        exec('ps -A -o args=', $out);

        return array_filter($out, static fn (string $l): bool => str_ends_with(trim($l), 'sleep '.$marker)) !== [];
    };
    $deadline = microtime(true) + 5;

    while (! $alive() && microtime(true) < $deadline) {
        usleep(50_000);
    }

    expect($alive())->toBeTrue();

    $command->stop();
    $deadline = microtime(true) + 5;

    while ($alive() && microtime(true) < $deadline) {
        usleep(50_000);
    }

    expect($alive())->toBeFalse();
})->with([
    'pipeline' => ['sleep 30 | cat'],
    'nested shell' => ["sh -c 'sleep 30; true'"],
]);

it('adds noted lines to the stderr lines in order, once, even when the client prints them too', function (): void {
    $command = KeyCommand::start('local', "echo before >&2; sleep 0.3; echo 'age-plugin-x: hello 123456' >&2; sleep 0.3; echo after >&2; exit 1", 'X', sys_get_temp_dir(), 10, passStderr: false);
    $command->redact('123456');
    usleep(150_000);
    $command->running(); // reads what the command wrote so far
    $command->note("age-plugin-x: hello 123456\x1b[0m");
    $command->wait();

    expect($command->stderrLines())->toBe(['before', 'age-plugin-x: hello [redacted]', 'after']);
});

/** Runs startAsync() of a key command that writes to stderr in a child PHP process; returns [what the child wrote to its STDERR, the command's stderrLines()]. */
function startAsyncInChild(string $root, string $dir, string $secretKey, bool $passStderr): array
{
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $script = $root.'/child.php';
    file_put_contents($script, '<?php
require '.var_export($autoload, true).';
$resolver = new KDuma\ConfigVault\KeyResolver('.var_export($dir, true).', fn (string $k): ?string => $k === "VAULT_DECRYPTION_KEY_COMMAND_LOCAL" ? '.var_export("printf '\\033[?1049l\\033[?1000ltouch now, key %s\\n' ".escapeshellarg($secretKey).' >&2; printf %s '.escapeshellarg($secretKey), true).' : null);
$command = $resolver->startAsync("local", [], '.($passStderr ? 'true' : 'false').');
$command->wait();
echo json_encode($command->stderrLines());
');
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' 2>'.escapeshellarg($root.'/child.err'), $out);

    return [(string) file_get_contents($root.'/child.err'), json_decode(implode('', $out), true)];
}

it('does not copy the stderr of an async key command to STDERR when asked not to, and still collects it redacted', function (): void {
    [$raw, $lines] = startAsyncInChild($this->root, $this->dir, $this->pair->secretKey(), false);

    expect($raw)->toBe('')->and($lines)->toBe(['touch now, key [redacted]']);

    // the default is unchanged: the raw bytes reach STDERR
    [$raw, $lines] = startAsyncInChild($this->root, $this->dir, $this->pair->secretKey(), true);

    expect($raw)->toContain("\e[?1049l")->toContain('touch now')->and($lines)->toBe(['touch now, key [redacted]']);
});

it('hands the stderr switch of startAsync() to the envelope', function (): void {
    file_put_contents($this->dir.'/local.public.key', $this->pair->publicKey()."\n");
    file_put_contents($this->dir.'/local.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope($envelope = new FakeKeyEnvelope($this->dir, $this->pair->secretKey()));

    $resolver->startAsync('local')->wait();
    expect($envelope->passStderr)->toBeTrue();

    $resolver->startAsync('local', [], false)->wait();
    expect($envelope->passStderr)->toBeFalse();
});

it('treats the signing key variables as key variables, but not the public key list', function (): void {
    expect(KeyResolver::isKeyVariable('VAULT_SIGNING_KEY'))->toBeTrue()
        ->and(KeyResolver::isKeyVariable('VAULT_SIGNING_KEY_COMMAND'))->toBeTrue()
        ->and(KeyResolver::isKeyVariable('VAULT_DECRYPTION_KEY_WEB'))->toBeTrue()
        ->and(KeyResolver::isKeyVariable('VAULT_SIGNING_PUBLIC_KEYS'))->toBeFalse()
        ->and(KeyResolver::isKeyVariable('VAULT_SIGNATURE_MODE'))->toBeFalse()
        ->and(PublicReferences::isKeyName('VAULT_SIGNING_KEY'))->toBeTrue();
});

describe('live stderr', function (): void {
    $key = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCdE'; // 43 characters, as the vault key

    it('redacts key material in the pass-through, also split across chunks', function () use ($key): void {
        $shown = '';
        $command = KeyCommand::start('local', '{ printf "seed is %s" '.escapeshellarg(substr($key, 0, 20)).'; sleep 0.1; printf "%s and AGE-SECRET-KEY-1QQQQQQQQQQQQQQ done\n" '.escapeshellarg(substr($key, 20)).'; printf "tail %s" '.escapeshellarg($key).'; } >&2', 'X', sys_get_temp_dir(), 10, stderrSink: function (string $text) use (&$shown): void {
            $shown .= $text;
        });
        $command->wait();

        expect(strlen($key))->toBe(43)
            ->and($shown)->not->toContain(substr($key, 0, 20))->not->toContain(substr($key, 20))->not->toContain('QQQQQQ')
            ->and($shown)->toContain('seed is [redacted] and [redacted] done')->toEndWith('tail [redacted]');
    });

    it('never lets a key stalled past the hold time appear whole in the combined output', function () use ($key): void {
        $shown = '';
        $command = KeyCommand::start('local', '{ printf "seed "; printf "%s" '.escapeshellarg(substr($key, 0, 25)).'; sleep 1; printf "%s done\n" '.escapeshellarg(substr($key, 25)).'; } >&2', 'X', sys_get_temp_dir(), 10, stderrSink: function (string $text) use (&$shown): void {
            $shown .= $text;
        });

        while ($command->running()) {
            usleep(20_000);
        }

        expect($shown)->not->toContain(substr($key, 0, 12))->not->toContain(substr($key, 25))
            ->and(str_replace('[redacted]', '', $shown))->not->toContain($key)
            ->and($shown)->toContain('[redacted]')->toContain('done');
    });

    it('shows a prompt without a newline promptly, also one that ends in a word', function (): void {
        $shown = '';
        $command = KeyCommand::start('local', '{ printf "Enter PIN: "; sleep 1; printf "Touch key"; sleep 2; } >&2', 'X', sys_get_temp_dir(), 10, stderrSink: function (string $text) use (&$shown): void {
            $shown .= $text;
        });

        $deadline = microtime(true) + 0.7;

        while (microtime(true) < $deadline) {
            $command->running();
            usleep(20_000);
        }

        expect($shown)->toBe('Enter PIN: '); // shown while the command still waits, not at its end

        $deadline = microtime(true) + 1.0;

        while (microtime(true) < $deadline) {
            $command->running();
            usleep(20_000);
        }

        expect($shown)->toBe('Enter PIN: Touch key'); // held for a moment, then shown
        $command->stop();
    });
});
