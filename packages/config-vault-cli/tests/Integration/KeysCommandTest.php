<?php

declare(strict_types=1);

use App\Keys\KeyManager;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(fn () => vaultTestSetup());
afterEach(fn () => vaultTestTeardown());

it('generates a key pair with the right permissions', function (): void {
    $this->artisan('keys', ['env' => 'staging'])
        ->expectsOutputToContain('Private key')
        ->assertSuccessful();

    $dir = vaultTestDir();
    expect(fileperms($dir.'/staging.public.key') & 0777)->toBe(0644)
        ->and(fileperms($dir.'/staging.decrypt.key') & 0777)->toBe(0600);

    $pair = KeyPair::fromSecretKey(file_get_contents($dir.'/staging.decrypt.key'));
    expect(file_get_contents($dir.'/staging.public.key'))->toBe($pair->publicKey()."\n");
});

it('refuses to overwrite an existing key pair', function (): void {
    $pair = vaultTestKeys('staging');

    $this->artisan('keys', ['env' => 'staging'])->assertFailed();

    expect(trim(file_get_contents(vaultTestDir().'/staging.public.key')))->toBe($pair->publicKey());
});

it('overwrites with --force after confirmation', function (): void {
    $pair = vaultTestKeys('staging');

    $this->artisan('keys', ['env' => 'staging', '--force' => true])
        ->expectsConfirmation('Overwriting the key pair makes every existing encrypted value of this environment unreadable. Continue?', 'yes')
        ->assertSuccessful();

    expect(trim(file_get_contents(vaultTestDir().'/staging.public.key')))->not->toBe($pair->publicKey());
});

it('rejects the default environment', function (): void {
    $this->artisan('keys', ['env' => 'default'])->assertFailed();
});

it('rotates keys re-encrypting every layer of the env but leaving others alone', function (): void {
    $old = vaultTestKeys('staging');
    $dir = vaultTestDir();
    $vault = new Vault($dir);
    file_put_contents($dir.'/default.env', "SHARED=plain\n");
    file_put_contents($dir.'/staging.env', "# c\nA=".KeyPair::seal('staging', 'A', 'one', $old->publicKey())."\nB=plain\n");
    file_put_contents($dir.'/staging.web.env', 'C='.KeyPair::seal('staging', 'C', 'two words', $old->publicKey())."\n");
    file_put_contents($dir.'/other.env', 'D='.KeyPair::seal('other', 'D', 'x', $old->publicKey())."\n");
    $otherBefore = file_get_contents($dir.'/other.env');

    $fpBefore = KeyPair::ciphertextFingerprint($vault->entries('staging', null)['A']->rawValue);

    $this->artisan('keys', ['env' => 'staging', '--rotate' => true])->assertSuccessful();

    $new = KeyPair::fromSecretKey(file_get_contents($dir.'/staging.decrypt.key'));
    expect(KeyPair::ciphertextFingerprint($vault->entries('staging', null)['A']->rawValue))->toBe($fpBefore)->toBe(KeyPair::fingerprint('one'));
    expect($new->secretKey())->not->toBe($old->secretKey())
        ->and(trim(file_get_contents($dir.'/staging.public.key')))->toBe($new->publicKey())
        ->and(file_get_contents($dir.'/staging.env'))->toContain('# c')->toContain('B=plain')
        ->and(file_get_contents($dir.'/other.env'))->toBe($otherBefore);

    $entries = $vault->entries('staging', 'web');
    expect($new->open('staging', 'A', $entries['A']->rawValue))->toBe('one')
        ->and($new->open('staging', 'C', $entries['C']->rawValue))->toBe('two words')
        ->and(fn () => $old->open('staging', 'A', $entries['A']->rawValue))->toThrow(VaultException::class)
        ->and(fn () => $old->open('staging', 'C', $entries['C']->rawValue))->toThrow(VaultException::class);
});

it('writes nothing when a value cannot be decrypted during rotation', function (): void {
    $old = vaultTestKeys('staging');
    $dir = vaultTestDir();
    $foreign = KeyPair::generate();
    file_put_contents($dir.'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'one', $old->publicKey())."\n");
    file_put_contents($dir.'/staging.web.env', 'B='.KeyPair::seal('staging', 'B', 'two', $foreign->publicKey())."\n");
    $before = [file_get_contents($dir.'/staging.env'), file_get_contents($dir.'/staging.public.key'), file_get_contents($dir.'/staging.decrypt.key')];

    $this->artisan('keys', ['env' => 'staging', '--rotate' => true])->assertFailed();

    expect([file_get_contents($dir.'/staging.env'), file_get_contents($dir.'/staging.public.key'), file_get_contents($dir.'/staging.decrypt.key')])->toBe($before);
});

it('fails rotation without the old key when encrypted values exist', function (): void {
    $old = vaultTestKeys('staging', withSecretFile: false);
    file_put_contents(vaultTestDir().'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'one', $old->publicKey())."\n");

    $this->artisan('keys', ['env' => 'staging', '--rotate' => true])->assertFailed();
});

it('refuses rotation when default.env holds encrypted values', function (): void {
    $old = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/default.env', 'A='.KeyPair::seal('staging', 'A', 'one', $old->publicKey())."\n");

    $this->artisan('keys', ['env' => 'staging', '--rotate' => true])
        ->expectsOutputToContain('plain values only')
        ->assertFailed();
});

it('refuses rotation without an existing public key', function (): void {
    $this->artisan('keys', ['env' => 'staging', '--rotate' => true])->assertFailed();
});

it('fails before generating anything when age is not installed', function (): void {
    $path = getenv('PATH');
    $empty = vaultTestDir();
    putenv('PATH='.$empty);

    try {
        $this->artisan('keys', ['env' => 'staging', '--wrap-age' => ['age1abc']])->assertFailed();
    } finally {
        putenv('PATH='.$path);
    }

    expect(glob(vaultTestDir().'/*'))->toBe([]);
});

it('wraps the private key with age without writing it in plain text', function (): void {
    $dir = vaultTestDir();
    $bin = $dir.'-bin';
    mkdir($bin);
    // fake age: records its arguments and stdin, prints "armored" output
    file_put_contents($bin.'/age', "#!/bin/sh\nprintf '%s ' \"\$@\" > ".$bin."/args\ncat > ".$bin."/stdin\necho '-----BEGIN AGE ENCRYPTED FILE-----'\n");
    chmod($bin.'/age', 0755);
    $path = getenv('PATH');
    putenv('PATH='.$bin.':'.$path);

    try {
        $this->artisan('keys', ['env' => 'staging', '--wrap-age' => ['age1abc', 'age1yubikey1xyz']])
            ->expectsOutputToContain('only encrypted')
            ->assertSuccessful();
    } finally {
        putenv('PATH='.$path);
    }

    $secret = trim(file_get_contents($bin.'/stdin'));
    expect(trim(file_get_contents($bin.'/args')))->toBe('-e -a -r age1abc -r age1yubikey1xyz')
        ->and(is_file($dir.'/staging.decrypt.key'))->toBeFalse()
        ->and(file_get_contents($dir.'/staging.decrypt.key.age'))->toContain('BEGIN AGE')
        ->and(KeyPair::fromSecretKey($secret)->publicKey())->toBe(trim(file_get_contents($dir.'/staging.public.key')));

    foreach (glob($bin.'/*') as $f) {
        unlink($f);
    }
    rmdir($bin);
});

it('wraps with real age when available', function (): void {
    $age = trim((string) shell_exec('command -v age'));
    $dir = vaultTestDir();
    $identity = shell_exec($age.'-keygen 2>/dev/null');
    preg_match('/public key: (age1\w+)/', (string) $identity, $m);

    $this->artisan('keys', ['env' => 'staging', '--wrap-age' => [$m[1]]])->assertSuccessful();

    expect(file_get_contents($dir.'/staging.decrypt.key.age'))->toContain('BEGIN AGE ENCRYPTED FILE');
})->skip(fn () => trim((string) shell_exec('command -v age && command -v age-keygen')) === '', 'age is not installed');

it('refuses rotation without --wrap-age when an age-wrapped key exists', function (): void {
    vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/staging.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    $before = file_get_contents(vaultTestDir().'/staging.public.key');

    $this->artisan('keys', ['env' => 'staging', '--rotate' => true])
        ->expectsOutputToContain('--wrap-age')
        ->assertFailed();

    expect(file_get_contents(vaultTestDir().'/staging.public.key'))->toBe($before);
});

/** Puts a fake "age" first in PATH; returns the bin directory. */
function vaultFakeAge(string $dir, string $script): string
{
    $bin = $dir.'-bin';
    mkdir($bin);
    file_put_contents($bin.'/age', "#!/bin/sh\n".$script."\n");
    chmod($bin.'/age', 0755);
    putenv('PATH='.$bin.':'.getenv('PATH'));

    return $bin;
}

function vaultRemoveFakeAge(string $bin): void
{
    putenv('PATH='.implode(':', array_filter(explode(':', (string) getenv('PATH')), static fn (string $p): bool => $p !== $bin)));
    array_map(unlink(...), glob($bin.'/*') ?: []);
    rmdir($bin);
}

it('does not print the private key unless asked', function (): void {
    $this->artisan('keys', ['env' => 'staging'])
        ->doesntExpectOutputToContain('Private key (printed')
        ->expectsOutputToContain('vault/staging.decrypt.key')
        ->assertSuccessful();

    expect(is_file(vaultTestDir().'/staging.decrypt.key'))->toBeTrue();
});

it('prints the private key with --show', function (): void {
    $this->artisan('keys', ['env' => 'staging', '--show' => true])
        ->expectsOutputToContain('printed only now')
        ->assertSuccessful();
});

it('prints the private key with --wrap-age because servers need it', function (): void {
    $bin = vaultFakeAge(vaultTestDir(), 'cat > /dev/null; echo ARMORED');

    try {
        $this->artisan('keys', ['env' => 'staging', '--wrap-age' => ['age1abc']])
            ->expectsOutputToContain('printed only now')
            ->expectsOutputToContain('VAULT_DECRYPTION_KEY_COMMAND_STAGING')
            ->assertSuccessful();
    } finally {
        vaultRemoveFakeAge($bin);
    }
});

it('removes a stale plain decrypt key with --force --wrap-age', function (): void {
    vaultTestKeys('staging');
    $bin = vaultFakeAge(vaultTestDir(), 'cat > /dev/null; echo ARMORED');

    try {
        $this->artisan('keys', ['env' => 'staging', '--force' => true, '--wrap-age' => ['age1abc']])
            ->expectsConfirmation('Overwriting the key pair makes every existing encrypted value of this environment unreadable. Continue?', 'yes')
            ->assertSuccessful();
    } finally {
        vaultRemoveFakeAge($bin);
    }

    expect(is_file(vaultTestDir().'/staging.decrypt.key'))->toBeFalse()
        ->and(file_get_contents(vaultTestDir().'/staging.decrypt.key.age'))->toBe("ARMORED\n");
});

it('leaves everything untouched when age fails during rotation', function (): void {
    $old = vaultTestKeys('staging');
    $dir = vaultTestDir();
    file_put_contents($dir.'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'one', $old->publicKey())."\n");
    $snapshot = fn (): array => array_map(file_get_contents(...), glob($dir.'/*'));
    $before = $snapshot();
    $bin = vaultFakeAge($dir, 'cat > /dev/null; echo "no luck" >&2; exit 1');

    try {
        $this->artisan('keys', ['env' => 'staging', '--rotate' => true, '--wrap-age' => ['age1abc']])->assertFailed();
    } finally {
        vaultRemoveFakeAge($bin);
    }

    expect($snapshot())->toBe($before)->and(array_values(array_diff(glob($dir.'/.vault-*'), [$dir.'/.vault-lock'])))->toBe([]);
});

it('tells how to recover when writing fails halfway', function (): void {
    $dir = vaultTestDir();
    mkdir($dir.'/staging.public.key'); // generating a pair: the private key is written first, the public key then fails
    file_put_contents($dir.'/staging.decrypt.key', "old\n");

    $this->artisan('keys', ['env' => 'staging'])
        ->expectsOutputToContain('git checkout -- vault/')
        ->assertFailed();

    expect(file_get_contents($dir.'/staging.decrypt.key.bak'))->toBe("old\n");
    rmdir($dir.'/staging.public.key');
});

it('removes the old key backup and leaves no temporary files after a successful rotation', function (): void {
    $old = vaultTestKeys('staging');
    $dir = vaultTestDir();
    file_put_contents($dir.'/staging.env', 'A='.KeyPair::seal('staging', 'A', 'one', $old->publicKey())."\n");

    $this->artisan('keys', ['env' => 'staging', '--rotate' => true])->assertSuccessful();

    expect(file_exists($dir.'/staging.decrypt.key.bak'))->toBeFalse()
        ->and(array_values(array_diff(glob($dir.'/.vault-*'), [$dir.'/.vault-lock'])))->toBe([]);
});

it('rejects an age recipient with a trailing newline', function (): void {
    $this->artisan('keys', ['env' => 'staging', '--wrap-age' => ["age1abc\n"]])
        ->expectsOutputToContain('Invalid age recipient')
        ->assertFailed();
});

it('rejects encrypted values in default.env when reading layers', function (): void {
    $pair = vaultTestKeys('staging');
    file_put_contents(vaultTestDir().'/default.env', 'A='.KeyPair::seal('staging', 'A', 'x', $pair->publicKey())."\n");

    $this->artisan('show', ['env' => 'staging'])->expectsOutputToContain('plain values only')->assertFailed();
});

it('creates vault/.gitignore before the private key is written', function (): void {
    unlink(vaultTestDir().'/.gitignore');
    $this->artisan('keys', ['env' => 'staging'])->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/.gitignore'))->toContain("*.decrypt.key\n", "*.bak\n", ".vault-*\n");
});

it('appends only the missing patterns to an existing vault/.gitignore', function (): void {
    file_put_contents(vaultTestDir().'/.gitignore', "# mine\n*.bak\nfoo");

    $this->artisan('keys', ['env' => 'staging'])->assertSuccessful();

    $content = file_get_contents(vaultTestDir().'/.gitignore');
    expect($content)->toStartWith("# mine\n*.bak\nfoo\n\n#")
        ->and(substr_count($content, '*.bak'))->toBe(1)
        ->and($content)->toContain("*.decrypt.key\n", ".vault-*\n");

    $this->artisan('keys', ['env' => 'staging', '--force' => true])->expectsConfirmation('Overwriting the key pair makes every existing encrypted value of this environment unreadable. Continue?', 'yes')->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/.gitignore'))->toBe($content);
});

it('fails on an empty --wrap-age and writes nothing', function (string $option): void {
    $this->artisan('keys', ['env' => 'staging', '--wrap-age' => [$option]])
        ->expectsOutputToContain('--wrap-age needs an age recipient')
        ->assertFailed();

    expect(glob(vaultTestDir().'/staging.*'))->toBe([]);
})->with(['empty' => [''], 'blank' => ['  ']]);

it('rejects empty age recipients in KeyManager::generate()', function (): void {
    $manager = new KeyManager(app(Vault::class), app(KeyResolver::class), new VaultFileEditor);

    expect(fn () => $manager->generate('staging', false, false, ['']))->toThrow(VaultException::class);
    expect(glob(vaultTestDir().'/staging.*'))->toBe([]);
});

it('re-wraps the private key for new recipients without printing it', function (): void {
    $dir = vaultTestDir();
    $pair = vaultTestKeys('staging');
    file_put_contents($dir.'/staging.decrypt.key', $pair->secretKey()."\n");
    $bin = vaultFakeAge($dir, "printf '%s ' \"\$@\" > ".$dir.'-bin'."/args\ncat > ".$dir.'-bin'."/stdin\necho '-----BEGIN AGE ENCRYPTED FILE-----'");
    $publicBefore = file_get_contents($dir.'/staging.public.key');

    try {
        $this->artisan('keys', ['env' => 'staging', '--rewrap' => true, '--wrap-age' => ['age1abc', 'age1backup']])
            ->expectsOutputToContain('Re-wrapped the private key of "staging" for 2 recipient(s) in vault/staging.decrypt.key.age')
            ->expectsOutputToContain('age1backup')
            ->expectsOutputToContain('does not revoke')
            ->expectsOutputToContain('still exists in plain text')
            ->doesntExpectOutputToContain($pair->secretKey())
            ->assertSuccessful();

        expect(trim(file_get_contents($bin.'/args')))->toBe('-e -a -r age1abc -r age1backup')
            ->and(trim(file_get_contents($bin.'/stdin')))->toBe($pair->secretKey())
            ->and(file_get_contents($dir.'/staging.decrypt.key.age'))->toContain('BEGIN AGE')
            ->and(file_get_contents($dir.'/staging.public.key'))->toBe($publicBefore);
    } finally {
        vaultRemoveFakeAge($bin);
    }
});

it('does not warn about a plain key that does not exist when re-wrapping', function (): void {
    $dir = vaultTestDir();
    $pair = vaultTestKeys('staging');
    @unlink($dir.'/staging.decrypt.key');
    putenv('VAULT_DECRYPTION_KEY_STAGING='.$pair->secretKey());
    $bin = vaultFakeAge($dir, "cat >/dev/null\necho '-----BEGIN AGE ENCRYPTED FILE-----'");

    try {
        $this->artisan('keys', ['env' => 'staging', '--rewrap' => true, '--wrap-age' => ['age1abc']])
            ->doesntExpectOutputToContain('still exists in plain text')
            ->assertSuccessful();
    } finally {
        putenv('VAULT_DECRYPTION_KEY_STAGING');
        vaultRemoveFakeAge($bin);
    }
});

it('refuses --rewrap with incompatible options or without a recipient and writes nothing', function (array $options, string $message): void {
    $dir = vaultTestDir();
    vaultTestKeys('staging');
    $bin = vaultFakeAge($dir, "cat >/dev/null\necho '-----BEGIN AGE ENCRYPTED FILE-----'");

    try {
        $this->artisan('keys', ['env' => 'staging', '--rewrap' => true, ...$options])
            ->expectsOutputToContain($message)
            ->assertFailed();
    } finally {
        vaultRemoveFakeAge($bin);
    }

    expect(is_file($dir.'/staging.decrypt.key.age'))->toBeFalse();
})->with([
    'rotate' => [['--wrap-age' => ['age1abc'], '--rotate' => true], '--rewrap cannot be combined with --rotate'],
    'force' => [['--wrap-age' => ['age1abc'], '--force' => true], '--rewrap cannot be combined with --force'],
    'show' => [['--wrap-age' => ['age1abc'], '--show' => true], '--rewrap cannot be combined with --show'],
    'no recipient' => [[], '--rewrap needs at least one'],
    'empty recipient' => [['--wrap-age' => ['']], '--wrap-age needs an age recipient'],
]);

it('re-wraps to an added recipient with real age', function (): void {
    $dir = vaultTestDir();
    $identities = [];

    foreach ([1, 2] as $n) {
        $file = $dir.'-id'.$n;
        shell_exec('age-keygen -o '.escapeshellarg($file).' 2>/dev/null');
        preg_match('/public key: (age1\w+)/', (string) shell_exec('age-keygen -y '.escapeshellarg($file).' | sed "s/^/public key: /"'), $m);
        $identities[$n] = [$file, $m[1]];
    }

    $this->artisan('keys', ['env' => 'staging', '--wrap-age' => [$identities[1][1]]])->assertSuccessful();
    $publicBefore = file_get_contents($dir.'/staging.public.key');
    $decrypt = fn (string $identity): string => trim((string) shell_exec('age -d -i '.escapeshellarg($identity).' '.escapeshellarg($dir.'/staging.decrypt.key.age').' 2>/dev/null'));
    $original = $decrypt($identities[1][0]);
    expect($decrypt($identities[2][0]))->toBe('');

    putenv('VAULT_DECRYPTION_KEY_COMMAND_STAGING=age -d -i '.$identities[1][0].' '.$dir.'/staging.decrypt.key.age');

    try {
        $this->artisan('keys', ['env' => 'staging', '--rewrap' => true, '--wrap-age' => [$identities[1][1], $identities[2][1]]])
            ->assertSuccessful();
    } finally {
        putenv('VAULT_DECRYPTION_KEY_COMMAND_STAGING');
    }

    expect($decrypt($identities[2][0]))->toBe($original)
        ->and($decrypt($identities[1][0]))->toBe($original)
        ->and(file_get_contents($dir.'/staging.public.key'))->toBe($publicBefore)
        ->and(KeyPair::fromSecretKey($original)->publicKey())->toBe(trim($publicBefore));

    array_map(unlink(...), [$identities[1][0], $identities[2][0]]);
})->skip(fn () => trim((string) shell_exec('command -v age && command -v age-keygen')) === '', 'age is not installed');

it('rotates a disabled ciphertext and decrypts it before and after enabling', function (): void {
    $old = vaultTestKeys('staging');
    $dir = vaultTestDir();
    $vault = new Vault($dir);
    $path = $dir.'/staging.env';
    file_put_contents($path, '#~ export A='.KeyPair::seal('staging', 'A', 'parked', $old->publicKey())." # keep\n");

    $this->artisan('keys', ['env' => 'staging', '--rotate' => true])->assertSuccessful();

    $new = KeyPair::fromSecretKey(file_get_contents($dir.'/staging.decrypt.key'));
    expect($vault->entries('staging', null))->toBe([])
        ->and($new->open('staging', 'A', $vault->readDisabledLayer($path)['A']->rawValue))->toBe('parked')
        ->and(file_get_contents($path))->toEndWith(" # keep\n");

    app()->forgetInstance(KeyResolver::class);
    $this->artisan('check', ['env' => 'staging', '--decrypt' => true])->assertSuccessful();
    $this->artisan('enable', ['env' => 'staging', 'key' => 'A'])->assertSuccessful();
    $this->artisan('check', ['env' => 'staging', '--decrypt' => true])->assertSuccessful();
});

it('leaves keys and layers alone when a parked ciphertext belongs to an older key', function (): void {
    $current = vaultTestKeys('staging');
    $old = KeyPair::generate();
    $dir = vaultTestDir();
    $vault = new Vault($dir);
    $ciphertext = KeyPair::seal('staging', 'TOKEN', 'old-value', $old->publicKey());
    $contents = "#~ TOKEN=$ciphertext\n";
    file_put_contents($dir.'/staging.env', $contents);

    expect(implode("\n", $vault->check('staging')))->toContain('TOKEN in staging.env was encrypted with a different key');
    $this->artisan('keys', ['env' => 'staging', '--rotate' => true])
        ->expectsOutputToContain('encrypted with a different key')
        ->assertFailed();

    expect(file_get_contents($dir.'/staging.env'))->toBe($contents)
        ->and($vault->publicKey('staging'))->toBe($current->publicKey())
        ->and(trim(file_get_contents($dir.'/staging.decrypt.key')))->toBe($current->secretKey());
});
