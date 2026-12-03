<?php

declare(strict_types=1);

use KDuma\ConfigVault\KeyPair;

// Helpers of the age envelope tests; they build on vaultTestDir() and vaultTestSetup() of the command test case.

/**
 * Puts a fake `age` first on PATH (it logs every call to {dir}-bin/calls and prints the private key of $pair),
 * writes {env}.decrypt.key.age and an identities.txt into the isolated user config directory.
 */
function vaultTestEnvelope(string $env, KeyPair $pair, bool $identities = true): void
{
    $bin = vaultTestDir().'-bin';
    mkdir($bin, 0777, true);
    file_put_contents($bin.'/secret', $pair->secretKey()."\n");
    file_put_contents($bin.'/age', "#!/bin/sh\necho \"\$@\" >> {$bin}/calls\ncat {$bin}/secret\n");
    chmod($bin.'/age', 0755);
    putenv('PATH='.$bin.':'.getenv('PATH'));
    file_put_contents(vaultTestDir().'/'.$env.'.decrypt.key.age', "-----BEGIN AGE ENCRYPTED FILE-----\n");

    if ($identities) {
        $config = $GLOBALS['vault_test_isolation']['config'].'/config-vault';
        mkdir($config, 0700, true);
        file_put_contents($config.'/identities.txt', "# name: test\nAGE-SECRET-KEY-1TEST\n");
    }
}

/** How many times the fake age of vaultTestEnvelope() ran. */
function vaultTestAgeCalls(): int
{
    $log = vaultTestDir().'-bin/calls';

    return is_file($log) ? count(file($log)) : 0;
}

/**
 * A fake `age` first on PATH that serves both directions for the signing key: `age -d` prints $seed (the "decrypted" signing key),
 * `age -e` records its stdin in {dir}-bin/stdin and prints an armored header and its arguments (so an envelope shows its recipients).
 * It logs every call to {dir}-bin/calls. Writes an identities.txt into the isolated user config directory.
 */
function vaultTestSigningAge(string $seed = ''): void
{
    $bin = vaultTestDir().'-bin';
    is_dir($bin) || mkdir($bin, 0777, true);
    file_put_contents($bin.'/secret', $seed."\n");
    file_put_contents($bin.'/age', "#!/bin/sh\necho \"\$@\" >> {$bin}/calls\nif [ \"\$1\" = \"-d\" ]; then cat {$bin}/secret; exit 0; fi\nif [ -f {$bin}/fail ]; then cat >/dev/null; echo boom >&2; exit 1; fi\ncat > {$bin}/stdin\necho '-----BEGIN AGE ENCRYPTED FILE-----'\necho \"\$@\"\n");
    chmod($bin.'/age', 0755);
    putenv('PATH='.$bin.':'.getenv('PATH'));

    $config = $GLOBALS['vault_test_isolation']['config'].'/config-vault';
    is_dir($config) || mkdir($config, 0700, true);
    file_put_contents($config.'/identities.txt', "# name: test\nAGE-SECRET-KEY-1TEST\n");
}
