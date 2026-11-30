<?php

declare(strict_types=1);

use KDuma\ConfigVault\AgeIdentities;
use KDuma\ConfigVault\UserConfig;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/vault-ident-'.bin2hex(random_bytes(4));
    $this->identities = new AgeIdentities(new UserConfig(fn (string $k): ?string => $k === 'XDG_CONFIG_HOME' ? $this->root : null));
    $this->file = $this->root.'/config-vault/identities.txt';
});

afterEach(function (): void {
    foreach ([$this->file, dirname($this->file)] as $path) {
        is_file($path) ? unlink($path) : (is_dir($path) && rmdir($path));
    }
    is_dir($this->root) && rmdir($this->root);
});

it('has no identities without a file, with only comments or blanks', function (): void {
    expect($this->identities->hasIdentities())->toBeFalse();

    mkdir(dirname($this->file), 0700, true);
    file_put_contents($this->file, "# only a comment\n\n   \n");

    expect($this->identities->hasIdentities())->toBeFalse()->and($this->identities->entries())->toBe([]);
});

it('creates the directory (0700) and the file (0600) on the first add', function (): void {
    expect($this->identities->add('AGE-SECRET-KEY-1AAA', 'laptop', 'age1abc'))->toBeTrue()
        ->and(file_get_contents($this->file))->toBe("# name: laptop\n# recipient: age1abc\nAGE-SECRET-KEY-1AAA\n")
        ->and(fileperms($this->file) & 0777)->toBe(0600)
        ->and(fileperms(dirname($this->file)) & 0777)->toBe(0700)
        ->and($this->identities->hasIdentities())->toBeTrue();
});

it('appends after existing content, keeps every comment and skips duplicates', function (): void {
    mkdir(dirname($this->file), 0700, true);
    file_put_contents($this->file, "# created: 2024-01-01\n#       Recipient: age1yubikey1xyz\nAGE-PLUGIN-YUBIKEY-1QQQ");

    expect($this->identities->add('AGE-SECRET-KEY-1BBB', 'backup'))->toBeTrue()
        ->and($this->identities->add(' AGE-PLUGIN-YUBIKEY-1QQQ ', 'again'))->toBeFalse()
        ->and($this->identities->add('AGE-SECRET-KEY-1BBB'))->toBeFalse()
        ->and(file_get_contents($this->file))->toBe("# created: 2024-01-01\n#       Recipient: age1yubikey1xyz\nAGE-PLUGIN-YUBIKEY-1QQQ\n\n# name: backup\nAGE-SECRET-KEY-1BBB\n");

    $entries = $this->identities->entries();

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->identity)->toBe('AGE-PLUGIN-YUBIKEY-1QQQ')
        ->and($entries[0]->recipient)->toBe('age1yubikey1xyz')
        ->and($entries[0]->name)->toBeNull()
        ->and($entries[1]->name)->toBe('backup');
});

it('keeps the mode of the file and rejects malformed identities and an unknown directory', function (): void {
    expect(fn () => $this->identities->add("two\nlines"))->toThrow(VaultException::class, 'invalid age identity')
        ->and(fn () => $this->identities->add('  '))->toThrow(VaultException::class)
        ->and(fn () => (new AgeIdentities(new UserConfig(fn (): ?string => null)))->add('AGE-SECRET-KEY-1X'))->toThrow(VaultException::class, 'user config directory')
        ->and((new AgeIdentities(new UserConfig(fn (): ?string => null)))->hasIdentities())->toBeFalse();
});
