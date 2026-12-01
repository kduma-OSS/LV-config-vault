<?php

declare(strict_types=1);

use App\Keys\AgeEnvelope;
use App\Keys\AgeIdentities;
use App\Keys\SigningKeyResolver;
use App\Keys\UserConfig;
use KDuma\ConfigVault\Signing\SigningKey;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-signing-resolver-'.bin2hex(random_bytes(4));
    $this->dir = $this->root.'/vault';
    $this->bin = $this->root.'/bin';
    mkdir($this->dir, 0777, true);
    mkdir($this->bin);
    mkdir($this->root.'/xdg/config-vault', 0777, true);
    $this->path = (string) getenv('PATH');
    $this->key = SigningKey::generate();
    $this->other = SigningKey::generate();
    $this->resolver = function (array $env = [], bool $envelope = true, int $timeout = 120): SigningKeyResolver {
        $age = $envelope ? new AgeEnvelope($this->dir, new AgeIdentities(new UserConfig(fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $this->root.'/xdg' : null)), $timeout) : null;

        return new SigningKeyResolver($this->dir, $age, fn (string $k): ?string => $env[$k] ?? null, $timeout);
    };
    // a fake age that logs its arguments and prints the seed of $this->key
    $this->fakeAge = function (?string $seed = null): void {
        file_put_contents($this->root.'/seed', ($seed ?? $this->key->seed())."\n");
        file_put_contents($this->bin.'/age', "#!/bin/sh\necho \"\$@\" >> {$this->bin}/calls\ncat {$this->root}/seed\n");
        chmod($this->bin.'/age', 0755);
        putenv('PATH='.$this->bin.':'.$this->path);
        file_put_contents($this->root.'/xdg/config-vault/identities.txt', "# name: test\nAGE-SECRET-KEY-1ABC\n");
        file_put_contents($this->dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    };
    $this->calls = fn (): int => is_file($this->bin.'/calls') ? count(file($this->bin.'/calls')) : 0;
});

afterEach(function (): void {
    putenv('PATH='.$this->path);
    $remove = function (string $path) use (&$remove): void {
        foreach (glob($path.'/{*,.[!.]*}', GLOB_BRACE) ?: [] as $entry) {
            is_dir($entry) ? $remove($entry) : unlink($entry);
        }

        rmdir($path);
    };
    $remove($this->root);
});

it('finds nothing without a source and does not prompt', function (): void {
    $resolver = ($this->resolver)();

    expect($resolver->available())->toBeFalse()
        ->and($resolver->resolve())->toBeNull()
        ->and($resolver->mayPrompt())->toBeFalse()
        ->and($resolver->promptsThrough())->toBeNull()
        ->and($resolver->needsUnlock())->toBeFalse()
        ->and($resolver->isResolved())->toBeFalse();
});

it('takes the sources in order: variable, command, file, envelope', function (): void {
    ($this->fakeAge)($this->other->seed());
    file_put_contents($this->dir.'/signing.key', $this->key->seed()."\n");
    $env = [
        'VAULT_SIGNING_KEY' => ' '.SigningKey::generate()->seed().' ',
        'VAULT_SIGNING_KEY_COMMAND' => 'echo '.$this->other->seed(),
    ];
    $first = SigningKey::fromSeed(trim($env['VAULT_SIGNING_KEY']));

    expect(($this->resolver)($env)->resolve()?->keyId())->toBe($first->keyId());

    unset($env['VAULT_SIGNING_KEY']);

    expect(($this->resolver)($env)->resolve()?->keyId())->toBe($this->other->keyId());

    unset($env['VAULT_SIGNING_KEY_COMMAND']);

    expect(($this->resolver)($env)->resolve()?->keyId())->toBe($this->key->keyId())
        ->and(($this->calls)())->toBe(0);

    unlink($this->dir.'/signing.key');
    ($this->fakeAge)($this->other->seed());

    expect(($this->resolver)($env)->resolve()?->keyId())->toBe($this->other->keyId())
        ->and(trim(file_get_contents($this->bin.'/calls')))->toBe('-d -i '.$this->root.'/xdg/config-vault/identities.txt '.$this->dir.'/signing.key.age');
});

it('reports which sources may prompt, without running them', function (): void {
    expect(($this->resolver)(['VAULT_SIGNING_KEY' => $this->key->seed(), 'VAULT_SIGNING_KEY_COMMAND' => 'false'])->promptsThrough())->toBeNull();

    $command = ($this->resolver)(['VAULT_SIGNING_KEY_COMMAND' => 'exit 9']);
    expect($command->available())->toBeTrue()
        ->and($command->promptsThrough())->toBe('command')
        ->and($command->mayPrompt())->toBeTrue()
        ->and($command->needsUnlock())->toBeTrue();

    file_put_contents($this->dir.'/signing.key', $this->key->seed()."\n");
    expect(($this->resolver)()->promptsThrough())->toBeNull();
    unlink($this->dir.'/signing.key');

    ($this->fakeAge)();
    $envelope = ($this->resolver)();
    expect($envelope->available())->toBeTrue()
        ->and($envelope->promptsThrough())->toBe('envelope')
        ->and($envelope->needsUnlock())->toBeTrue()
        ->and(($this->calls)())->toBe(0); // available() and the questions never run age
});

it('does not count an envelope that cannot be read here as a source and says why', function (): void {
    file_put_contents($this->dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    $resolver = ($this->resolver)();

    expect($resolver->available())->toBeFalse()
        ->and($resolver->resolve())->toBeNull()
        ->and($resolver->envelopeHint())->toContain('vault/signing.key.age exists but cannot be read here')
        ->and(($this->resolver)(envelope: false)->envelopeHint())->toBeNull();
});

it('memoizes the key until forget()', function (): void {
    ($this->fakeAge)();
    $resolver = ($this->resolver)();

    $resolver->resolve();
    $resolver->resolve();

    expect(($this->calls)())->toBe(1)
        ->and($resolver->isResolved())->toBeTrue()
        ->and($resolver->needsUnlock())->toBeFalse()
        ->and($resolver->startAsync())->toBeNull();

    $resolver->forget();
    expect($resolver->isResolved())->toBeFalse()
        ->and($resolver->needsUnlock())->toBeTrue();

    $resolver->resolve();
    expect(($this->calls)())->toBe(2);
});

it('gives a signing-specific message when the command fails', function (): void {
    $seed = $this->key->seed();
    $resolver = ($this->resolver)(['VAULT_SIGNING_KEY_COMMAND' => 'echo "PIN wrong" >&2; exit 3']);

    try {
        $resolver->resolve();
        throw new LogicException('expected a failure');
    } catch (VaultException $e) {
        expect($e->getMessage())->toBe('Vault: VAULT_SIGNING_KEY_COMMAND (the command that prints the signing key) failed (exit code 3).')
            ->and($e->getMessage())->not->toContain('environment')->not->toContain($seed);
    }

    expect($resolver->isResolved())->toBeFalse();
});

it('redacts the seed from the stderr of an asynchronous key command', function (): void {
    $seed = $this->key->seed();
    $resolver = ($this->resolver)(['VAULT_SIGNING_KEY_COMMAND' => "echo 'touch your key, leaking $seed' >&2; exit 4"]);
    $command = $resolver->startAsync(passStderr: false);

    expect($command)->not->toBeNull();
    $command->wait();

    try {
        $resolver->complete($command);
        throw new LogicException('expected a failure');
    } catch (VaultException $e) {
        expect(implode("\n", $e->detail()))->toContain('touch your key')->not->toContain($seed)->toContain('[redacted]')
            ->and($e->getMessage())->not->toContain($seed);
    }

    expect($resolver->isResolved())->toBeFalse();
});

it('completes an asynchronous command and memoizes the key', function (): void {
    $resolver = ($this->resolver)(['VAULT_SIGNING_KEY_COMMAND' => 'echo '.$this->key->seed()]);
    $command = $resolver->startAsync(passStderr: false);
    $command->wait();

    expect($resolver->complete($command)->keyId())->toBe($this->key->keyId())
        ->and($resolver->isResolved())->toBeTrue()
        ->and($resolver->resolve()?->keyId())->toBe($this->key->keyId());
});

it('starts the envelope asynchronously and runs the command in the project directory', function (): void {
    ($this->fakeAge)();
    $resolver = ($this->resolver)();
    $command = $resolver->startAsync(passStderr: false);
    $command->wait();

    expect($command->source())->toBe('signing.key.age')
        ->and($resolver->complete($command)->keyId())->toBe($this->key->keyId());

    $pwd = ($this->resolver)(['VAULT_SIGNING_KEY_COMMAND' => 'echo $(pwd) > '.$this->root.'/cwd; echo '.$this->key->seed()]);
    $pwd->resolve();
    expect(trim(file_get_contents($this->root.'/cwd')))->toBe(realpath($this->root));
});

it('rejects a malformed key without echoing it', function (string $source, string $bad): void {
    $env = [];

    if ($source === 'file') {
        file_put_contents($this->dir.'/signing.key', $bad."\n");
    } else {
        $env['VAULT_SIGNING_KEY'] = $bad;
    }

    try {
        ($this->resolver)($env)->resolve();
        throw new LogicException('expected a failure');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('not a valid key')->toContain('base64 of 32 bytes')->not->toContain($bad);
    }
})->with([
    'variable' => ['variable', 'definitely-not-a-seed-0123456789abcdefghij'],
    'file' => ['file', 'aGVsbG8gd29ybGQgdGhpcyBpcyBub3QgMzIgYnl0ZQ=='],
]);

it('scrubs the seed from the output of age through the envelope too', function (): void {
    file_put_contents($this->dir.'/signing.key.age', "x\n");
    file_put_contents($this->root.'/xdg/config-vault/identities.txt', "AGE-SECRET-KEY-1ABC\n");
    file_put_contents($this->bin.'/age', "#!/bin/sh\necho 'PIN prompt, here is {$this->key->seed()}' >&2\nexit 2\n");
    chmod($this->bin.'/age', 0755);
    putenv('PATH='.$this->bin.':'.$this->path);
    $command = ($this->resolver)()->startAsync(passStderr: false);
    $command->wait();

    expect(implode("\n", $command->stderrLines()))->not->toContain($this->key->seed());
});
