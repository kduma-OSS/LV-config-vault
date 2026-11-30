<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use KDuma\ConfigVault\KeyPair;

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(function (): void {
    vaultTestSetup();
    $this->pair = vaultTestKeys('staging', withSecretFile: false);
    $dir = vaultTestDir();
    file_put_contents($dir.'/staging.env', "APP_NAME=Staging\nDB_PASSWORD=".KeyPair::seal('staging', 'DB_PASSWORD', 'hunter 2', $this->pair->publicKey())."\n");

    // Only the envelope holds the private key, there is an identities file, and a fake age that logs every call.
    $bin = $dir.'-bin';
    mkdir($bin, 0777, true);
    file_put_contents($bin.'/age', "#!/bin/sh\necho \"\$@\" >> {$bin}/calls\necho '{$this->pair->secretKey()}'\n");
    chmod($bin.'/age', 0755);
    putenv('PATH='.$bin.':'.getenv('PATH'));
    file_put_contents($dir.'/staging.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");
    $config = $GLOBALS['vault_test_isolation']['config'].'/config-vault';
    mkdir($config, 0700, true);
    file_put_contents($config.'/identities.txt', "# name: test\nAGE-SECRET-KEY-1TEST\n");

    $this->ageCalls = function () use ($bin): int {
        $log = $bin.'/calls';

        return is_file($log) ? count(file($log)) : 0;
    };
});
afterEach(fn () => vaultTestTeardown());

it('does not read the age envelope for list --reveal, export or check --decrypt, and points to the CLI', function (string $command, array $arguments): void {
    $this->artisan($command, ['env' => 'staging', ...$arguments])
        ->expectsOutputToContain('only the standalone CLI (`config-vault`) reads it')
        ->assertFailed();

    expect(($this->ageCalls)())->toBe(0);
})->with([
    'list --reveal' => ['vault:list', ['--reveal' => true]],
    'export' => ['vault:export', []],
    'check --decrypt' => ['vault:check', ['--decrypt' => true]],
]);

it('registers none of the key management or editor commands', function (): void {
    $names = array_keys(Artisan::all());

    foreach (['vault:keys', 'vault:access', 'vault:yubikey', 'vault:edit', 'vault:tui'] as $removed) {
        expect($names)->not->toContain($removed);
    }

    expect($names)->toContain('vault:list', 'vault:export', 'vault:check', 'vault:set', 'vault:comment', 'vault:remove');
});
