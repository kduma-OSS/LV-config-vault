<?php

declare(strict_types=1);

use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\YubikeyPlugin;

function yubikeyBlock(int $serial, int $slot, string $identity, string $recipient, string $extra = ''): string
{
    return "#       Serial: {$serial}, Slot: {$slot}\n#         Name: age identity 1a2b3c4d\n#      Created: Mon, 01 Jan 2024 00:00:00 +0000\n#   PIN policy: Once   (A PIN is required once per session, if set)\n# Touch policy: Always (A physical touch is required for every decryption)\n#    Recipient: {$recipient}\n{$extra}{$identity}\n\n";
}

it('parses one identity', function (): void {
    $identities = YubikeyPlugin::parse(yubikeyBlock(12345678, 1, 'AGE-PLUGIN-YUBIKEY-1ABC', 'age1yubikey1qxyz'));

    expect($identities)->toHaveCount(1);
    $one = $identities[0];
    expect($one->serial)->toBe(12345678)
        ->and($one->slot)->toBe(1)
        ->and($one->name)->toBe('age identity 1a2b3c4d')
        ->and($one->created)->toBe('Mon, 01 Jan 2024 00:00:00 +0000')
        ->and($one->pinPolicy)->toBe('Once')
        ->and($one->touchPolicy)->toBe('Always')
        ->and($one->recipient)->toBe('age1yubikey1qxyz')
        ->and($one->identity)->toBe('AGE-PLUGIN-YUBIKEY-1ABC')
        ->and($one->legacyRecipient)->toBeNull()
        ->and($one->label())->toBe('yubikey-12345678-slot1');
});

it('parses two identities and does not leak metadata from one block to the next', function (): void {
    $output = yubikeyBlock(1, 1, 'AGE-PLUGIN-YUBIKEY-1AAA', 'age1yubikey1qa')."\r\n".preg_replace('/^# +Name:.*\n/m', '', yubikeyBlock(2, 5, 'AGE-PLUGIN-YUBIKEY-1BBB', 'age1yubikey1qb'));
    $identities = YubikeyPlugin::parse($output);

    expect($identities)->toHaveCount(2)
        ->and($identities[0]->serial)->toBe(1)
        ->and($identities[1]->serial)->toBe(2)
        ->and($identities[1]->slot)->toBe(5)
        ->and($identities[1]->name)->toBeNull()
        ->and($identities[1]->recipient)->toBe('age1yubikey1qb');
});

it('does not leak a header-only block into the next block', function (): void {
    // serial 1 has a header but no identity line, serial 2 follows directly (no blank line) or after a blank line
    $header = "#       Serial: 1, Slot: 1\n#         Name: orphan\n#    Recipient: age1yubikey1qorphan\n";
    $next = "#       Serial: 2, Slot: 2\n#    Recipient: age1yubikey1qtwo\nAGE-PLUGIN-YUBIKEY-1TWO\n";

    foreach ([$header.$next, $header."\n".$next] as $output) {
        $identities = YubikeyPlugin::parse($output);

        expect($identities)->toHaveCount(1)
            ->and($identities[0]->serial)->toBe(2)
            ->and($identities[0]->recipient)->toBe('age1yubikey1qtwo')
            ->and($identities[0]->name)->toBeNull();
    }

    // a header without its own Serial line must not borrow the previous header's
    expect(YubikeyPlugin::parse($header."\n#    Recipient: age1yubikey1qx\nAGE-PLUGIN-YUBIKEY-1X\n"))->toBe([]);
});

it('tolerates the legacy recipient line and unknown comments', function (): void {
    $output = yubikeyBlock(7, 3, 'AGE-PLUGIN-YUBIKEY-1OLD', 'age1yubikey1qnew', "# Legacy recipient: age1yubikey1qold\n# Some future field: whatever\n");
    $identities = YubikeyPlugin::parse($output);

    expect($identities)->toHaveCount(1)
        ->and($identities[0]->legacyRecipient)->toBe('age1yubikey1qold')
        ->and($identities[0]->recipient)->toBe('age1yubikey1qnew');
});

it('returns nothing for empty output, garbage and identities without a header', function (): void {
    expect(YubikeyPlugin::parse(''))->toBe([])
        ->and(YubikeyPlugin::parse("\n\n"))->toBe([])
        ->and(YubikeyPlugin::parse("Error: something\nnot an identity\n# Serial: x, Slot: y\n"))->toBe([])
        ->and(YubikeyPlugin::parse("AGE-PLUGIN-YUBIKEY-1LONELY\n"))->toBe([])
        ->and(YubikeyPlugin::parse("# Serial: 1, Slot: 1\nAGE-SECRET-KEY-1NOTMINE\n"))->toBe([])
        ->and(YubikeyPlugin::parse("# Serial: 1, Slot: 1\nAGE-PLUGIN-YUBIKEY-1 two words\n"))->toBe([]);
});

describe('with a fake binary', function (): void {
    beforeEach(function (): void {
        $this->bin = sys_get_temp_dir().'/vault-yk-'.bin2hex(random_bytes(4));
        mkdir($this->bin);
        $this->path = getenv('PATH');
        putenv('PATH='.$this->bin.':'.$this->path);
    });
    afterEach(function (): void {
        putenv('PATH='.$this->path);

        foreach (glob($this->bin.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->bin);
    });

    function fakePlugin(string $dir, string $body): void
    {
        file_put_contents($dir.'/age-plugin-yubikey', "#!/bin/sh\n".$body."\n");
        chmod($dir.'/age-plugin-yubikey', 0755);
    }

    it('runs --identity with serial and slot and parses stdout only', function (): void {
        fakePlugin($this->bin, 'echo "$@" > '.$this->bin.'/args; echo "noise on stderr" >&2; printf %s '.escapeshellarg(yubikeyBlock(9, 2, 'AGE-PLUGIN-YUBIKEY-1ZZZ', 'age1yubikey1qz')));

        $identities = (new YubikeyPlugin)->identities(9, 2);

        expect($identities)->toHaveCount(1)
            ->and(trim((string) file_get_contents($this->bin.'/args')))->toBe('--identity --serial 9 --slot 2');
    });

    it('passes LANG to the plugin when the macOS locale workaround applies', function (): void {
        fakePlugin($this->bin, 'echo "${LANG-unset}" > '.$this->bin.'/lang; exit 0');

        (new YubikeyPlugin(60, 'Darwin', static fn (string $name): false => false))->identities();
        expect(trim((string) file_get_contents($this->bin.'/lang')))->toBe('en_US.UTF-8');
    });

    it('treats no output and exit code 0 as no device', function (): void {
        fakePlugin($this->bin, 'exit 0');

        expect((new YubikeyPlugin)->identities())->toBe([]);
    });

    it('turns a failure into a one-line VaultException with the stderr', function (): void {
        fakePlugin($this->bin, 'printf "Error: Slot 3 does not\n\tcontain \033[31man age identity\n" >&2; exit 1');

        expect(fn () => (new YubikeyPlugin)->identities(null, 3))->toThrow(VaultException::class, 'age-plugin-yubikey failed: Error: Slot 3 does not contain an age identity.');
    });

    it('times out', function (): void {
        fakePlugin($this->bin, 'sleep 5');

        expect(fn () => (new YubikeyPlugin(1))->identities())->toThrow(VaultException::class, 'did not answer within 1 seconds');
    });

    it('refuses an interactive setup without a terminal', function (): void {
        fakePlugin($this->bin, 'exit 0');

        if (YubikeyPlugin::canRunInteractively()) {
            $this->markTestSkipped('a terminal is available');
        }

        expect(fn () => (new YubikeyPlugin)->interactiveSetup())->toThrow(VaultException::class, 'Run `age-plugin-yubikey` yourself in a terminal');
    });

    it('is not found when absent from PATH', function (): void {
        putenv('PATH='.$this->bin);

        expect(YubikeyPlugin::find())->toBeNull()
            ->and(fn () => (new YubikeyPlugin)->identities())->toThrow(VaultException::class, 'age-plugin-yubikey is not installed');
    });
});
