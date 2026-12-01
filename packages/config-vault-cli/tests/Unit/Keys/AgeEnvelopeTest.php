<?php

declare(strict_types=1);

use App\Keys\AgeEnvelope;
use App\Keys\AgeIdentities;
use App\Keys\UserConfig;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\VaultException;
use Symfony\Component\Process\ExecutableFinder;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-age-envelope-'.bin2hex(random_bytes(4));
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

beforeEach(function (): void {
    $this->bin = $this->root.'/bin';
    mkdir($this->bin);
    $this->path = (string) getenv('PATH');
    file_put_contents($this->dir.'/local.public.key', $this->pair->publicKey()."\n");
    file_put_contents($this->dir.'/local.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    file_put_contents($this->root.'/secret.txt', $this->pair->secretKey()."\n");
    // a fake age: logs its arguments, prints the "decrypted" key, behaviour tuned by FAKE_AGE_MODE in the script
    $this->fakeAge = function (string $body = 'cat '.'SECRET') {
        file_put_contents($this->bin.'/age', "#!/bin/sh\necho \"\$@\" >> ".$this->bin."/calls\n".str_replace('SECRET', $this->root.'/secret.txt', $body)."\n");
        chmod($this->bin.'/age', 0755);
        putenv('PATH='.$this->bin.':'.$this->path);
    };
    mkdir($this->root.'/xdg/config-vault', 0777, true);
    $this->envelope = function (bool $identities = true, int $timeout = 120): AgeEnvelope {
        if ($identities) {
            file_put_contents($this->root.'/xdg/config-vault/identities.txt', "# name: test\nAGE-SECRET-KEY-1ABC\n");
        }

        return new AgeEnvelope($this->dir, new AgeIdentities(new UserConfig(fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $this->root.'/xdg' : null)), $timeout);
    };
    $this->calls = fn (): int => is_file($this->bin.'/calls') ? count(file($this->bin.'/calls')) : 0;
});

afterEach(fn () => putenv('PATH='.$this->path));

it('reads the key through the envelope and passes an argument array to age', function (): void {
    ($this->fakeAge)();
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope(($this->envelope)());

    expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey())
        ->and(trim(file_get_contents($this->bin.'/calls')))->toBe('-d -i '.$this->root.'/xdg/config-vault/identities.txt '.$this->dir.'/local.decrypt.key.age');
});

it('does not run age without identities and points to the setup', function (): void {
    ($this->fakeAge)();
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope(($this->envelope)(identities: false));

    expect($resolver->resolve('local'))->toBeNull()
        ->and(($this->calls)())->toBe(0)
        ->and($resolver->envelopeNeedsSetup('local'))->toBeTrue()
        ->and($resolver->envelopeHint('local'))->toContain('no age identity is set up')->toContain('config-vault yubikey setup')
        ->not->toContain('php artisan');
});

it('fails clearly without the age binary', function (): void {
    putenv('PATH='.$this->bin);
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope(($this->envelope)());

    expect(fn () => $resolver->resolve('local'))->toThrow(VaultException::class, '"age" binary is not installed');
});

it('fails on a non-zero exit code without echoing the output', function (): void {
    ($this->fakeAge)('echo TOPSECRET; exit 4');
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope(($this->envelope)());

    try {
        $resolver->resolve('local');
        $this->fail('expected an exception');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('(exit code 4)')->not->toContain('TOPSECRET');
    }
});

it('fails on empty output and on a timeout', function (): void {
    ($this->fakeAge)('true');
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope(($this->envelope)());
    expect(fn () => $resolver->resolve('local'))->toThrow(VaultException::class, 'empty output');

    ($this->fakeAge)('sleep 5');
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope(($this->envelope)(timeout: 1));
    expect(fn () => $resolver->resolve('local'))->toThrow(VaultException::class, 'timed out after 1s');
});

it('does not hand VAULT_DECRYPTION_KEY* variables to age, whichever way they entered the process', function (): void {
    ($this->fakeAge)('env > '.$this->root.'/child-env; cat '.$this->root.'/secret.txt');
    $names = ['VAULT_DECRYPTION_KEY', 'VAULT_DECRYPTION_KEY_LOCAL', 'VAULT_DECRYPTION_KEY_COMMAND_LOCAL'];

    foreach ($names as $name) {
        putenv($name.'=leak-'.$name);
        $_SERVER[$name] = $_ENV[$name] = 'leak-'.$name;
    }

    try {
        $resolver = new KeyResolver($this->dir, ($this->reader)([]));
        $resolver->useEnvelope(($this->envelope)());

        expect($resolver->resolve('local')?->publicKey())->toBe($this->pair->publicKey());
    } finally {
        foreach ($names as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }
    }

    $childEnv = (string) file_get_contents($this->root.'/child-env');

    expect($childEnv)->toContain('PATH=')->not->toContain('VAULT_DECRYPTION_KEY')->not->toContain('leak-');
});

it('hints at the missing age-plugin-yubikey when a YubiKey identity is stored', function (): void {
    ($this->fakeAge)('exit 1');
    $envelope = ($this->envelope)();
    file_put_contents($this->root.'/xdg/config-vault/identities.txt', "AGE-PLUGIN-YUBIKEY-1ABC\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope($envelope);

    // only the fake bin and the directory of sh (the ExecutableFinder fallback runs `command -v`): a real
    // age-plugin-yubikey installed on the machine must not make the test pass or fail
    $sh = (new ExecutableFinder)->find('sh') ?? '/bin/sh';
    putenv('PATH='.$this->bin.':'.dirname($sh)); // afterEach restores PATH, also when this expectation fails

    expect(fn () => $resolver->resolve('local'))->toThrow(VaultException::class, 'age-plugin-yubikey is not installed');
});

it('reports an async envelope failure as an envelope error with the stderr lines as detail', function (): void {
    ($this->fakeAge)('echo "Invalid PIN (2 tries remaining)" >&2; echo TOPSECRET; exit 1');
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope(($this->envelope)());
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

it('adds the plugin hint to an async failure', function (): void {
    ($this->fakeAge)('exit 1');
    $envelope = ($this->envelope)();
    file_put_contents($this->root.'/xdg/config-vault/identities.txt', "AGE-PLUGIN-YUBIKEY-1ABC\n");
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope($envelope);
    putenv('PATH='.$this->bin.':'.dirname((new ExecutableFinder)->find('sh') ?? '/bin/sh')); // age-plugin-yubikey may be installed on the machine running the tests (e.g. Homebrew)
    $command = $resolver->startAsync('local');
    $command->wait();

    expect(fn () => $resolver->complete('local', $command))->toThrow(VaultException::class, 'age-plugin-yubikey is not installed');
});

it('fails immediately when age is missing for an async start', function (): void {
    putenv('PATH='.$this->bin);
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope(($this->envelope)());

    expect(fn () => $resolver->startAsync('local'))->toThrow(VaultException::class, '"age" binary is not installed');
});

it('times out and reports empty output of an async envelope', function (): void {
    ($this->fakeAge)('exec sleep 5');
    $resolver = new KeyResolver($this->dir, ($this->reader)([]));
    $resolver->useEnvelope(($this->envelope)(timeout: 1));
    $command = $resolver->startAsync('local');
    $command->wait();
    expect(fn () => $resolver->complete('local', $command))->toThrow(VaultException::class, 'timed out after 1s');

    ($this->fakeAge)('true');
    $command = $resolver->startAsync('local');
    $command->wait();
    expect(fn () => $resolver->complete('local', $command))->toThrow(VaultException::class, 'empty output');
});

it('reads the signing key envelope signing.key.age for the label signing.key', function (): void {
    ($this->fakeAge)();
    file_put_contents($this->dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    $envelope = ($this->envelope)();

    expect($envelope->path('signing.key'))->toBe($this->dir.'/signing.key.age')
        ->and($envelope->path('local'))->toBe($this->dir.'/local.decrypt.key.age')
        ->and($envelope->usable('signing.key'))->toBeTrue()
        ->and($envelope->decrypt('signing.key'))->toBe($this->pair->secretKey());

    $command = $envelope->start('signing.key');
    $command->wait();

    expect($command->source())->toBe('signing.key.age')
        ->and(trim(file_get_contents($this->bin.'/calls')))->toContain($this->dir.'/signing.key.age');
});

it('words the failures for the signing key without an environment', function (): void {
    file_put_contents($this->dir.'/signing.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    ($this->fakeAge)('exit 4');
    $envelope = ($this->envelope)();

    expect(fn () => $envelope->decrypt('signing.key'))
        ->toThrow(VaultException::class, 'Vault: reading signing.key.age with your age identities for the signing key failed (exit code 4).')
        ->and($envelope->setupHint('signing.key'))->toContain('vault/signing.key.age exists but cannot be read here');

    putenv('PATH='.$this->dir);

    expect(fn () => ($this->envelope)()->decrypt('signing.key'))->toThrow(VaultException::class, 'the signing key failed: the "age" binary is not installed');
});

it('keeps the failure message of an environment byte-identical', function (): void {
    ($this->fakeAge)('exit 4');

    expect(fn () => ($this->envelope)()->decrypt('local'))
        ->toThrow(VaultException::class, 'Vault: reading local.decrypt.key.age with your age identities for environment "local" failed (exit code 4).')
        ->and(($this->envelope)()->setupHint('local'))->toBe(' vault/local.decrypt.key.age exists but cannot be read here: no age identity is set up. Run `config-vault yubikey setup` (or add your age identity to identities.txt) and retry.');
});
