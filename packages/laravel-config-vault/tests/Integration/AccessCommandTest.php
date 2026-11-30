<?php

declare(strict_types=1);

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Recipients;
use KDuma\ConfigVault\RecipientsEditor;
use KDuma\ConfigVault\Vault;

require_once __DIR__.'/VaultCommandTestCase.php';

function accessRead(string $file): string
{
    return (string) file_get_contents(vaultTestDir().'/'.$file);
}

beforeEach(function (): void {
    vaultTestSetup();
    $this->dir = vaultTestDir();
    $this->pair = vaultTestKeys('staging'); // public key + plain decrypt.key
    file_put_contents($this->dir.'/staging.env', "APP_NAME=Staging\nDB=".KeyPair::seal('staging', 'DB', 'hunter', $this->pair->publicKey())."\n");
    // an "age" that records its arguments and wraps nothing: the envelope shows the recipients it was made for
    $this->bin = $this->dir.'-bin';
    mkdir($this->bin);
    file_put_contents($this->bin.'/age', "#!/bin/sh\ncat >/dev/null\nif [ -f {$this->bin}/fail ]; then echo boom >&2; exit 1; fi\necho '-----BEGIN AGE ENCRYPTED FILE-----'\necho \"\$@\"\n");
    chmod($this->bin.'/age', 0755);
    putenv('PATH='.$this->bin.':'.getenv('PATH'));
    $this->layers = fn (): array => [accessRead('staging.env'), accessRead('staging.public.key')];
    $this->managed = function (array $map = ['alice' => 'age1aaa', 'bob' => 'age1bbb']): void {
        $envelope = "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n";
        file_put_contents($this->dir.'/staging.decrypt.key.age', $envelope);
        file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap($map), $envelope));
    };
    $this->state = fn (): array => [accessRead('staging.decrypt.key.age'), accessRead('staging.recipients.json')];
});
afterEach(fn () => vaultTestTeardown());

const ACCESS_PROBLEM_QUESTION = 'The problem above exists. I reviewed vault/staging.recipients.json and want to re-wrap the private key of "staging" for exactly these 2 recipient(s) anyway?';
const ACCESS_QUESTION_2 = 'Re-wrap the private key of "staging" for exactly these 2 recipient(s)?';

it('migrates an existing envelope with init after confirming the full list', function (): void {
    file_put_contents($this->dir.'/staging.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\nold\n");
    $before = ($this->layers)();

    $this->artisan('vault:access', ['action' => 'init', 'env' => 'staging', 'args' => ['bob=age1bbb', 'alice=age1aaa']])
        ->expectsOutputToContain('Recipients that will be able to read the private key of "staging" (2)')
        ->expectsOutputToContain('alice  age1aaa')
        ->expectsOutputToContain('bob    age1bbb')
        ->expectsConfirmation(ACCESS_QUESTION_2, 'yes')
        ->expectsOutputToContain('still exists in plain text')
        ->assertSuccessful();

    $manifest = Recipients::read($this->dir.'/staging.recipients.json');

    expect($manifest->all())->toBe(['alice' => 'age1aaa', 'bob' => 'age1bbb'])
        ->and($manifest->envelopeSha256())->toBe(Recipients::hashOf(accessRead('staging.decrypt.key.age')))
        ->and(accessRead('staging.decrypt.key.age'))->toContain('-r age1aaa -r age1bbb')
        ->and(($this->layers)())->toBe($before)
        ->and(accessRead('staging.decrypt.key'))->toBe($this->pair->secretKey()."\n")
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('adds a recipient, showing the complete resulting list', function (): void {
    ($this->managed)();
    $before = ($this->layers)();

    $this->artisan('vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol-backup', 'age1ccc']])
        ->expectsOutputToContain('(3)')
        ->expectsOutputToContain('alice         age1aaa')
        ->expectsOutputToContain('bob           age1bbb')
        ->expectsOutputToContain('carol-backup  age1ccc')
        ->expectsConfirmation('Re-wrap the private key of "staging" for exactly these 3 recipient(s)?', 'yes')
        ->assertSuccessful();

    expect(array_keys(Recipients::read($this->dir.'/staging.recipients.json')->all()))->toBe(['alice', 'bob', 'carol-backup'])
        ->and(accessRead('staging.decrypt.key.age'))->toContain('-r age1aaa -r age1bbb -r age1ccc')
        ->and(($this->layers)())->toBe($before)
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('removes a recipient and reminds that this does not revoke', function (): void {
    ($this->managed)(['alice' => 'age1aaa', 'bob' => 'age1bbb', 'carol' => 'age1ccc']);

    $this->artisan('vault:access', ['action' => 'remove', 'env' => 'staging', 'args' => ['bob']])
        ->expectsOutputToContain('alice  age1aaa')
        ->expectsConfirmation(ACCESS_QUESTION_2, 'yes')
        ->expectsOutputToContain('does not revoke')
        ->assertSuccessful();

    expect(array_keys(Recipients::read($this->dir.'/staging.recipients.json')->all()))->toBe(['alice', 'carol'])
        ->and(accessRead('staging.decrypt.key.age'))->not->toContain('age1bbb');
});

it('warns when one recipient is left and refuses to remove the last one', function (): void {
    ($this->managed)();

    $this->artisan('vault:access', ['action' => 'remove', 'env' => 'staging', 'args' => ['bob']])
        ->expectsOutputToContain('Only one recipient is left')
        ->expectsConfirmation('Re-wrap the private key of "staging" for exactly these 1 recipient(s)?', 'yes')
        ->assertSuccessful();

    $state = ($this->state)();

    $this->artisan('vault:access', ['action' => 'remove', 'env' => 'staging', 'args' => ['alice'], '--force' => true])
        ->expectsOutputToContain('cannot remove the last recipient')
        ->assertFailed();

    expect(($this->state)())->toBe($state);
});

it('rejects a duplicate name or recipient, an unknown name and bad arguments', function (array $arguments, string $message): void {
    ($this->managed)();
    $state = ($this->state)();

    $this->artisan('vault:access', ['env' => 'staging', '--force' => true, ...$arguments])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(($this->state)())->toBe($state);
})->with([
    'duplicate name' => [['action' => 'add', 'args' => ['alice', 'age1ccc']], 'already exists'],
    'duplicate recipient' => [['action' => 'add', 'args' => ['carol', 'age1aaa']], 'already listed as "alice"'],
    'bad name' => [['action' => 'add', 'args' => ['Carol', 'age1ccc']], 'invalid recipient name'],
    'bad recipient' => [['action' => 'add', 'args' => ['carol', 'nope']], 'Invalid age recipient'],
    'unknown name' => [['action' => 'remove', 'args' => ['zed']], 'no recipient named'],
    'missing argument' => [['action' => 'add', 'args' => ['carol']], 'Usage: vault:access add'],
    'unknown action' => [['action' => 'grant', 'args' => []], 'Unknown action'],
]);

it('writes nothing when the confirmation is declined', function (): void {
    ($this->managed)();
    $state = ($this->state)();

    $this->artisan('vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol', 'age1ccc']])
        ->expectsConfirmation('Re-wrap the private key of "staging" for exactly these 3 recipient(s)?', 'no')
        ->expectsOutputToContain('Aborted, nothing was written')
        ->assertFailed();

    expect(($this->state)())->toBe($state);
});

it('refuses with --no-interaction unless --force is given', function (): void {
    ($this->managed)();
    $state = ($this->state)();

    $this->artisan('vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol', 'age1ccc'], '--no-interaction' => true])
        ->expectsOutputToContain('carol  age1ccc')
        ->expectsOutputToContain('pass --force')
        ->assertFailed();

    expect(($this->state)())->toBe($state);

    $this->artisan('vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol', 'age1ccc'], '--no-interaction' => true, '--force' => true])
        ->expectsOutputToContain('carol  age1ccc')
        ->assertSuccessful();

    expect(($this->state)())->not->toBe($state);
});

it('changes nothing when age fails', function (): void {
    ($this->managed)();
    $state = ($this->state)();
    touch($this->bin.'/fail');

    $this->artisan('vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol', 'age1ccc'], '--force' => true])
        ->expectsOutputToContain('age failed to encrypt')
        ->assertFailed();

    expect(($this->state)())->toBe($state);
});

it('lists the recipients and warns about a hash mismatch without any key', function (): void {
    ($this->managed)();
    unlink($this->dir.'/staging.decrypt.key');

    $this->artisan('vault:access', ['action' => 'list', 'env' => 'staging'])
        ->expectsOutputToContain('alice  age1aaa')
        ->doesntExpectOutputToContain('hash mismatch')
        ->assertSuccessful();

    file_put_contents($this->dir.'/staging.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\nreplaced\n");

    $this->artisan('vault:access', ['action' => 'list', 'env' => 'staging'])
        ->expectsOutputToContain('changed outside config-vault access (hash mismatch')
        ->assertSuccessful();

    $this->artisan('vault:check')->expectsOutputToContain('hash mismatch')->assertFailed();
});

it('repairs an interrupted write with sync', function (): void {
    ($this->managed)();
    file_put_contents($this->dir.'/staging.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\nenvelope written, manifest not\n");

    $this->artisan('vault:check')->expectsOutputToContain('hash mismatch')->assertFailed();

    $this->artisan('vault:access', ['action' => 'sync', 'env' => 'staging'])
        ->expectsOutputToContain('The list comes from vault/staging.recipients.json as it is in the working tree')
        ->expectsOutputToContain('hash mismatch')
        ->expectsConfirmation(ACCESS_PROBLEM_QUESTION, 'yes')
        ->assertSuccessful();

    expect(accessRead('staging.decrypt.key.age'))->toContain('-r age1aaa -r age1bbb');
    $this->artisan('vault:check')->assertSuccessful();
});

it('asks for init when the environment has no manifest', function (): void {
    $this->artisan('vault:access', ['action' => 'list', 'env' => 'staging'])
        ->expectsOutputToContain('vault:access init staging')
        ->assertFailed();

    ($this->managed)();
    $this->artisan('vault:access', ['action' => 'init', 'env' => 'staging', 'args' => ['x=age1x'], '--force' => true])
        ->expectsOutputToContain('already exists')
        ->assertFailed();
});

it('generates the key pair with init when the environment has none and prints the private key once', function (): void {
    $this->artisan('vault:access', ['action' => 'init', 'env' => 'prod', 'args' => ['alice=age1aaa', 'bob=age1bbb']])
        ->expectsConfirmation('Re-wrap the private key of "prod" for exactly these 2 recipient(s)?', 'yes')
        ->expectsOutputToContain('Private key (printed only now')
        ->expectsOutputToContain('VAULT_DECRYPTION_KEY')
        ->assertSuccessful();

    $manifest = Recipients::read($this->dir.'/prod.recipients.json');

    expect($manifest->envelopeSha256())->toBe(Recipients::hashOf(accessRead('prod.decrypt.key.age')))
        ->and(is_file($this->dir.'/prod.public.key'))->toBeTrue()
        ->and(is_file($this->dir.'/prod.decrypt.key'))->toBeFalse()
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('does not generate anything when init is declined', function (): void {
    $this->artisan('vault:access', ['action' => 'init', 'env' => 'prod', 'args' => ['alice=age1aaa']])
        ->expectsConfirmation('Re-wrap the private key of "prod" for exactly these 1 recipient(s)?', 'no')
        ->assertFailed();

    expect(glob($this->dir.'/prod.*'))->toBe([]);
});

it('rotates a managed environment with the recipients of the manifest and updates the hash', function (): void {
    ($this->managed)();
    $envBefore = accessRead('staging.env');
    $oldPublic = accessRead('staging.public.key');

    $this->artisan('vault:keys', ['env' => 'staging', '--rotate' => true])
        ->expectsOutputToContain('alice  age1aaa')
        ->expectsOutputToContain('as it is in the working tree; review its git diff')
        ->expectsConfirmation(ACCESS_QUESTION_2, 'yes')
        ->expectsOutputToContain('recipients.json was updated')
        ->assertSuccessful();

    $envelope = accessRead('staging.decrypt.key.age');

    expect($envelope)->toContain('-r age1aaa -r age1bbb')
        ->and(Recipients::read($this->dir.'/staging.recipients.json')->envelopeSha256())->toBe(Recipients::hashOf($envelope))
        ->and(accessRead('staging.public.key'))->not->toBe($oldPublic)
        ->and(accessRead('staging.env'))->not->toBe($envBefore)
        ->and((new Vault($this->dir))->check())->toBe([]);
});

it('does not rotate a managed environment when the list is declined or cannot be confirmed', function (array $extra): void {
    ($this->managed)();
    $state = ($this->state)();
    $before = ($this->layers)();

    $call = $this->artisan('vault:keys', ['env' => 'staging', '--rotate' => true, ...$extra]);
    $extra === [] ? $call->expectsConfirmation(ACCESS_QUESTION_2, 'no') : $call->expectsOutputToContain('run it interactively');
    $call->assertFailed();

    expect(($this->state)())->toBe($state)->and(($this->layers)())->toBe($before);
})->with(['declined' => [[]], 'no interaction' => [['--no-interaction' => true]]]);

it('accepts the manifest set as --wrap-age and refuses a different one pointing to vault:access', function (): void {
    ($this->managed)();
    $state = ($this->state)();
    $before = ($this->layers)();

    $this->artisan('vault:keys', ['env' => 'staging', '--rotate' => true, '--wrap-age' => ['age1bbb', 'age1ccc']])
        ->expectsOutputToContain('differ from vault/staging.recipients.json')
        ->expectsOutputToContain('Change who has access with')
        ->assertFailed();

    $this->artisan('vault:keys', ['env' => 'staging', '--rewrap' => true, '--wrap-age' => ['age1aaa']])
        ->expectsOutputToContain('differ from vault/staging.recipients.json')
        ->assertFailed();

    expect(($this->state)())->toBe($state)->and(($this->layers)())->toBe($before);

    $this->artisan('vault:keys', ['env' => 'staging', '--rewrap' => true, '--wrap-age' => ['age1bbb', 'age1aaa']])
        ->expectsConfirmation(ACCESS_QUESTION_2, 'yes')
        ->expectsOutputToContain('manifest hash updated')
        ->assertSuccessful();

    expect(Recipients::read($this->dir.'/staging.recipients.json')->envelopeSha256())->toBe(Recipients::hashOf(accessRead('staging.decrypt.key.age')))
        ->and(($this->layers)())->toBe($before);
});

it('lets age identities of two real keys read the envelope before add and after remove', function (): void {
    putenv('PATH='.implode(':', array_filter(explode(':', (string) getenv('PATH')), fn (string $p): bool => $p !== $this->bin)));
    $config = $GLOBALS['vault_test_isolation']['config'];
    $identity = fn (string $n): string => $this->dir.'-id'.$n;
    $recipient = function (string $n) use ($identity): string {
        shell_exec('age-keygen -o '.escapeshellarg($identity($n)).' 2>/dev/null');

        return trim((string) shell_exec('age-keygen -y '.escapeshellarg($identity($n))));
    };
    $one = $recipient('1');
    $two = $recipient('2');
    $reads = fn (string $n): string => trim((string) shell_exec('age -d -i '.escapeshellarg($identity($n)).' '.escapeshellarg($this->dir.'/staging.decrypt.key.age').' 2>/dev/null'));
    $before = ($this->layers)();
    mkdir($config.'/config-vault', 0700, true);
    copy($identity('1'), $config.'/config-vault/identities.txt');

    $this->artisan('vault:access', ['action' => 'init', 'env' => 'staging', 'args' => ['one='.$one], '--force' => true])->assertSuccessful();
    expect($reads('1'))->toBe($this->pair->secretKey())->and($reads('2'))->toBe('');

    // from here on the private key is only available through the envelope and the user's identity, like on a developer machine
    unlink($this->dir.'/staging.decrypt.key');

    $this->artisan('vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['two', $two], '--force' => true])->assertSuccessful();
    expect($reads('2'))->toBe($this->pair->secretKey())->and($reads('1'))->toBe($this->pair->secretKey());

    $this->artisan('vault:access', ['action' => 'remove', 'env' => 'staging', 'args' => ['two'], '--force' => true])->assertSuccessful();
    expect($reads('2'))->toBe('')->and($reads('1'))->toBe($this->pair->secretKey())
        ->and(($this->layers)())->toBe($before)
        ->and((new Vault($this->dir))->check())->toBe([]);

    $this->artisan('vault:access', ['action' => 'sync', 'env' => 'staging', '--force' => true])->assertSuccessful();

    array_map(unlink(...), [$identity('1'), $identity('2')]);
})->skip(fn () => trim((string) shell_exec('command -v age && command -v age-keygen')) === '', 'age is not installed');

/** An environment managed with a REAL age envelope for two real identities, and a manifest that was edited to add "mallory" without a re-wrap. */
function accessTamperedManifest(object $test): array
{
    putenv('PATH='.implode(':', array_filter(explode(':', (string) getenv('PATH')), fn (string $p): bool => $p !== $test->bin)));
    $recipient = fn (): string => trim((string) shell_exec('age-keygen 2>&1 | sed -n "s/^# public key: //p"'));
    [$one, $two, $mallory] = [$recipient(), $recipient(), $recipient()];
    $envelope = (string) shell_exec('echo secret | age -e -a -r '.escapeshellarg($one).' -r '.escapeshellarg($two));
    file_put_contents($test->dir.'/staging.decrypt.key.age', $envelope);
    file_put_contents($test->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['one' => $one, 'two' => $two]), $envelope));
    $honest = accessRead('staging.recipients.json');
    file_put_contents($test->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['one' => $one, 'two' => $two, 'mallory' => $mallory]), $envelope));

    return [$one, $two, $mallory, $honest];
}

it('refuses add, remove and rotate while the manifest lists someone the envelope is not wrapped for, even with --force', function (): void {
    [,, $mallory] = accessTamperedManifest($this);
    $state = ($this->state)();
    $before = ($this->layers)();

    foreach ([
        ['vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol', 'age1ccc'], '--force' => true]],
        ['vault:access', ['action' => 'remove', 'env' => 'staging', 'args' => ['two'], '--force' => true]],
        ['vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol', 'age1ccc']]],
        ['vault:keys', ['env' => 'staging', '--rotate' => true]],
        ['vault:keys', ['env' => 'staging', '--rotate' => true, '--force' => true]],
    ] as [$command, $arguments]) {
        $this->artisan($command, $arguments)
            ->expectsOutputToContain($mallory) // the full list is shown, with the attacker's entry in it
            ->expectsOutputToContain('wrapped for 2 recipient(s), but staging.recipients.json lists 3')
            ->expectsOutputToContain('Refusing to re-wrap')
            ->assertFailed();
    }

    $this->artisan('vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol', 'age1ccc'], '--no-interaction' => true])->assertFailed();

    expect(($this->state)())->toBe($state)->and(($this->layers)())->toBe($before);
})->skip(fn () => trim((string) shell_exec('command -v age && command -v age-keygen')) === '', 'age is not installed');

it('lets only an interactive, explicitly confirmed sync repair a tampered manifest', function (): void {
    [, , $mallory, $honest] = accessTamperedManifest($this);
    $state = ($this->state)();
    $question = 'The problem above exists. I reviewed vault/staging.recipients.json and want to re-wrap the private key of "staging" for exactly these 3 recipient(s) anyway?';

    $this->artisan('vault:access', ['action' => 'sync', 'env' => 'staging', '--force' => true])
        ->expectsOutputToContain('--force and --no-interaction do not apply')
        ->assertFailed();
    $this->artisan('vault:access', ['action' => 'sync', 'env' => 'staging', '--no-interaction' => true])->assertFailed();
    $this->artisan('vault:keys', ['env' => 'staging', '--rewrap' => true, '--no-interaction' => true])->assertFailed();

    $this->artisan('vault:access', ['action' => 'sync', 'env' => 'staging'])
        ->expectsOutputToContain($mallory)
        ->expectsConfirmation($question, 'no')
        ->expectsOutputToContain('Aborted, nothing was written.')
        ->assertFailed();

    expect(($this->state)())->toBe($state);

    // the reviewer reverts the manifest instead: consistent again, add works
    file_put_contents($this->dir.'/staging.recipients.json', $honest);
    $this->artisan('vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol', $mallory], '--force' => true])->assertSuccessful();
})->skip(fn () => trim((string) shell_exec('command -v age && command -v age-keygen')) === '', 'age is not installed');

it('marks entries that differ from the committed manifest, including a recipient swapped under an existing name', function (): void {
    ($this->managed)();
    $git = fn (string $args) => shell_exec('cd '.escapeshellarg($this->dir).' && git -c user.email=t@t -c user.name=t -c commit.gpgsign=false '.$args.' 2>&1');
    $git('init -q');
    $git('add staging.recipients.json');
    $git('commit -q -m manifest');

    // an attacker's change in the working tree: bob's key replaced, a new entry added
    file_put_contents($this->dir.'/staging.recipients.json', RecipientsEditor::render(Recipients::fromMap(['alice' => 'age1aaa', 'bob' => 'age1evil', 'dave' => 'age1ddd']), "-----BEGIN AGE ENCRYPTED FILE-----\nseed\n"));

    $this->artisan('vault:access', ['action' => 'add', 'env' => 'staging', 'args' => ['carol', 'age1ccc'], '--force' => true])
        ->expectsOutputToContain('bob    age1evil  <- CHANGED since the committed manifest (was age1bbb)')
        ->expectsOutputToContain('dave   age1ddd  <- NEW since the committed manifest')
        ->expectsOutputToContain('carol  age1ccc  <- NEW since the committed manifest')
        ->assertSuccessful();

    // outside git nothing is marked and nothing fails
    shell_exec('rm -rf '.escapeshellarg($this->dir.'/.git'));
    $this->artisan('vault:access', ['action' => 'remove', 'env' => 'staging', 'args' => ['carol'], '--force' => true])
        ->doesntExpectOutputToContain('since the committed manifest')
        ->assertSuccessful();
})->skip(fn () => trim((string) shell_exec('command -v git')) === '', 'git is not installed');

it('refuses init in generate mode next to a stale plain decrypt.key and keeps it', function (): void {
    unlink($this->dir.'/staging.public.key'); // a plain key without its public key: the resolver would prefer it over a new envelope
    $plain = accessRead('staging.decrypt.key');

    $this->artisan('vault:access', ['action' => 'init', 'env' => 'staging', 'args' => ['one=age1aaa'], '--force' => true])
        ->expectsOutputToContain('would be shadowed')
        ->assertFailed();

    expect(accessRead('staging.decrypt.key'))->toBe($plain)
        ->and(is_file($this->dir.'/staging.recipients.json'))->toBeFalse()
        ->and(is_file($this->dir.'/staging.decrypt.key.age'))->toBeFalse();
});
