<?php

declare(strict_types=1);

use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Signing\Manifest;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-manifest-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/{,.}[!.]*', GLOB_BRACE) ?: []);
    rmdir($this->dir);
});

it('builds the exact canonical message', function (): void {
    file_put_contents($this->dir.'/default.env', "# comment\n\nA=1\nB\n");
    file_put_contents($this->dir.'/dev.env', "A=\"x \${A}\"\nA=\nC='\${X}'\n");
    file_put_contents($this->dir.'/dev.eu.env', "D=é\n");
    file_put_contents($this->dir.'/dev.public.key', "  pubkey  \n");
    file_put_contents($this->dir.'/config.json', "{}\r\n");

    // A full literal on purpose: the signed bytes are a format, not something to derive from the code under test.
    $expected = "config-vault-manifest\0v1\0"
        .'{"env":"dev","layers":[{"file":"default.env","entries":[["QQ==","MQ==",[]],["Qg==",null]]},'
        .'{"file":"dev.env","entries":[["QQ==","eCAke0F9",[2]],["QQ==","",[]],["Qw==","JHtYfQ==",[]]]},'
        .'{"file":"dev.eu.env","entries":[["RA==","w6k=",[]]]}],'
        .'"config_sha256":"ca3d163bab055381827226140568f3bef7eaac187cebd76878e0b63e9e442356",'
        .'"public_key_sha256":"b84b25628f800e36925811aa24aaf28c9f827333d2df990762b5c3a86eff7c9b",'
        .'"recipients_sha256":null}';

    $message = Manifest::build(new Vault($this->dir), 'dev');

    expect($message)->toBe($expected)
        ->and(Manifest::sha256($message))->toBe(hash('sha256', $message))
        ->and($message)->toStartWith("config-vault-manifest\0v1\0{\"env\":\"dev\",\"layers\":[{\"file\":\"default.env\",\"entries\":[[\"QQ==\",\"MQ==\",[]],[\"Qg==\",null]]}");
});

it('is not changed by a CRLF-only edit of config.json or recipients.json, but sees absent vs empty', function (): void {
    file_put_contents($this->dir.'/dev.env', "A=1\n");
    $vault = new Vault($this->dir);
    $absent = Manifest::build($vault, 'dev');

    file_put_contents($this->dir.'/config.json', "{\n}\n");
    file_put_contents($this->dir.'/dev.recipients.json', "{\n  \"a\": 1\n}\n");
    $lf = Manifest::build($vault, 'dev');

    file_put_contents($this->dir.'/config.json', "{\r\n}\r\n");
    file_put_contents($this->dir.'/dev.recipients.json', "{\r\n  \"a\": 1\r\n}\r\n");

    expect(Manifest::build($vault, 'dev'))->toBe($lf)
        ->and($lf)->not->toBe($absent);

    file_put_contents($this->dir.'/config.json', '{}');
    unlink($this->dir.'/dev.recipients.json');
    $empty = Manifest::build($vault, 'dev');
    unlink($this->dir.'/config.json');

    expect(Manifest::build($vault, 'dev'))->not->toBe($empty);
});

it('encodes non-UTF-8 bytes without failing', function (): void {
    file_put_contents($this->dir.'/dev.env', "A=\"\xff\xfe\"\n");

    expect(Manifest::build(new Vault($this->dir), 'dev'))->toContain(base64_encode("\xff\xfe"));
});

it('throws the loader error for broken layers and invalid names', function (): void {
    file_put_contents($this->dir.'/dev.env', "A=\"unterminated\n");

    $vault = new Vault($this->dir);

    expect(fn () => Manifest::build($vault, 'dev'))->toThrow(VaultException::class, 'dev.env');

    file_put_contents($this->dir.'/dev.env', "A=1\n");

    expect(fn () => Manifest::build($vault, '../x'))->toThrow(VaultException::class, 'invalid environment name')
        ->and(fn () => Manifest::build($vault, 'default'))->toThrow(VaultException::class);
});

it('hashes the public key, so any bytes work, and ignores whitespace around it', function (): void {
    file_put_contents($this->dir.'/dev.env', "A=1\n");
    file_put_contents($this->dir.'/dev.public.key', "\xff\xfe not base64\n");
    $vault = new Vault($this->dir);
    $message = Manifest::build($vault, 'dev');

    file_put_contents($this->dir.'/dev.public.key', "  \xff\xfe not base64 \r\n\n");

    expect($message)->toContain('"public_key_sha256":"'.hash('sha256', "\xff\xfe not base64").'"')
        ->and(Manifest::build($vault, 'dev'))->toBe($message);
});

it('leaves out layer files that are not valid layer names, whatever their bytes', function (): void {
    file_put_contents($this->dir.'/dev.env', "A=1\n");
    file_put_contents($this->dir.'/dev.eu.env', "B=1\n");
    $vault = new Vault($this->dir);
    $before = Manifest::build($vault, 'dev');

    foreach (["dev.\xFF.env", "dev.\e[2K.env", 'dev.a.b.env', 'dev. .env'] as $name) {
        // APFS (macOS) refuses names that are not valid UTF-8; the other names still prove the rule there
        @file_put_contents($this->dir.'/'.$name, "A=2\n");
    }

    expect(Manifest::build($vault, 'dev'))->toBe($before)
        ->and($vault->environmentLayerPaths('dev'))->toBe([$this->dir.'/dev.env', $this->dir.'/dev.eu.env']);
});

it('puts every layer the loader can load into the manifest, also under a path with glob metacharacters', function (): void {
    $dir = $this->dir.'/[1]';
    mkdir($dir);
    file_put_contents($dir.'/default.env', "A=1\n");
    file_put_contents($dir.'/dev.env', "B=1\n");
    file_put_contents($dir.'/dev.eu.env', "C=1\n");
    file_put_contents($dir.'/dev.us.env', "C=2\n");
    $vault = new Vault($dir);

    foreach ($vault->variants('dev') as $variant) {
        foreach ($vault->layerPaths('dev', $variant) as $path) {
            expect(Manifest::build($vault, 'dev'))->toContain('"file":"'.basename($path).'"');
        }
    }

    expect($vault->variants('dev'))->toBe(['eu', 'us'])
        ->and($vault->environments())->toBe(['dev'])
        ->and($vault->exists())->toBeTrue();

    $before = Manifest::build($vault, 'dev');
    file_put_contents($dir.'/dev.eu.env', "C=tampered\n");

    expect(Manifest::build($vault, 'dev'))->not->toBe($before);

    foreach (array_diff(scandir($dir), ['.', '..']) as $file) {
        unlink($dir.'/'.$file);
    }

    rmdir($dir);
});

it('builds from the frozen bytes whatever happens on disk afterwards, and equals the live manifest', function (): void {
    file_put_contents($this->dir.'/default.env', "A=1\n");
    file_put_contents($this->dir.'/dev.env', "B=old\n");
    file_put_contents($this->dir.'/dev.eu.env', "C=old\n");
    file_put_contents($this->dir.'/dev.public.key', KeyPair::generate()->publicKey()."\n");
    file_put_contents($this->dir.'/config.json', '{}');
    file_put_contents($this->dir.'/dev.decrypt.key', 'private');

    $live = new Vault($this->dir);
    $frozen = $live->frozen();
    $before = Manifest::build($live, 'dev');

    expect(Manifest::build($frozen, 'dev'))->toBe($before)
        ->and($frozen->isFrozen())->toBeTrue()
        ->and($live->isFrozen())->toBeFalse();

    file_put_contents($this->dir.'/dev.env', "B=NEW\n");
    file_put_contents($this->dir.'/dev.us.env', "D=added\n");
    unlink($this->dir.'/dev.eu.env');
    file_put_contents($this->dir.'/config.json', '{"public":{"prefixes":["X_"]}}');
    file_put_contents($this->dir.'/dev.recipients.json', '{}');

    expect(Manifest::build($frozen, 'dev'))->toBe($before)
        ->and(Manifest::build($live, 'dev'))->not->toBe($before)
        ->and($frozen->entries('dev', 'eu')['C']->rawValue)->toBe('old')
        ->and($frozen->entries('dev', null)['B']->rawValue)->toBe('old')
        ->and($frozen->variants('dev'))->toBe(['eu'])
        ->and($frozen->config()->prefixes)->toBe(Vault::PUBLIC_PREFIXES)
        ->and($frozen->publicKey('dev'))->toBe(trim((string) file_get_contents($this->dir.'/dev.public.key')))
        ->and($frozen->readFile($this->dir.'/dev.decrypt.key'))->toBeNull() // private keys are not captured
        ->and($frozen->environments())->toBe(['dev'])
        ->and($frozen->exists())->toBeTrue();
});

it('refuses to write through a frozen vault', function (): void {
    file_put_contents($this->dir.'/dev.env', "A=1\n");
    $frozen = (new Vault($this->dir))->frozen();

    expect(fn () => $frozen->ensureGitignore())->toThrow(LogicException::class)
        ->and(file_exists($this->dir.'/.gitignore'))->toBeFalse();
});

describe('frozen snapshot rules', function (): void {
    beforeEach(function (): void {
        foreach (['default.env', 'dev.env', 'dev.eu.env', 'prod.env', 'prod.us.env'] as $f) {
            file_put_contents($this->dir.'/'.$f, "A=1\n");
        }
        foreach (['dev.public.key', 'prod.public.key', 'dev.recipients.json', 'prod.recipients.json', 'dev.sig', 'prod.sig', 'config.json', 'signing.key.age', 'signing.key.recipients.json', 'dev.decrypt.key.age'] as $f) {
            file_put_contents($this->dir.'/'.$f, 'x');
        }
        foreach (['dev.decrypt.key', 'signing.key', 'dev.decrypt.key.bak', 'dev.env.bak', '.hidden', 'notes.txt', 'Bad Name.env'] as $f) {
            file_put_contents($this->dir.'/'.$f, 'secret');
        }
        $dir = $this->dir;
        $this->captured = fn (Vault $vault, array $names): array => array_values(array_filter($names, static fn (string $n): bool => $vault->readFile($dir.'/'.$n) !== null));
    });

    it('returns the same instance when frozen again, so files deleted since vanish nowhere', function (): void {
        $frozen = (new Vault($this->dir))->frozen();
        unlink($this->dir.'/dev.env');

        expect($frozen->frozen())->toBe($frozen)
            ->and($frozen->frozen('prod'))->toBe($frozen)
            ->and($frozen->readFile($this->dir.'/dev.env'))->toBe("A=1\n");
    });

    it('captures the whole vault but no private keys, backups, dot files or foreign files', function (): void {
        $frozen = (new Vault($this->dir))->frozen();
        $all = ['default.env', 'dev.env', 'dev.eu.env', 'prod.env', 'prod.us.env', 'dev.public.key', 'prod.recipients.json', 'dev.sig', 'config.json', 'signing.key.age', 'signing.key.recipients.json'];
        $never = ['dev.decrypt.key', 'signing.key', 'dev.decrypt.key.bak', 'dev.env.bak', '.hidden', 'notes.txt', 'Bad Name.env', 'dev.decrypt.key.age'];

        expect(($this->captured)($frozen, [...$all, ...$never]))->toBe($all);
    });

    it('captures only what one environment needs with frozen($env)', function (): void {
        $frozen = (new Vault($this->dir))->frozen('dev');
        $names = ['default.env', 'dev.env', 'dev.eu.env', 'dev.public.key', 'dev.recipients.json', 'dev.sig', 'config.json', 'prod.env', 'prod.us.env', 'prod.public.key', 'prod.sig', 'prod.recipients.json', 'signing.key.age', 'dev.decrypt.key'];

        expect(($this->captured)($frozen, $names))->toBe(['default.env', 'dev.env', 'dev.eu.env', 'dev.public.key', 'dev.recipients.json', 'dev.sig', 'config.json']);
    });

    it('does not read files above the size cap and throws when they are read', function (): void {
        file_put_contents($this->dir.'/dev.eu.env', str_repeat('A', Vault::MAX_SNAPSHOT_BYTES + 1));
        $frozen = (new Vault($this->dir))->frozen();

        expect(fn () => $frozen->readFile($this->dir.'/dev.eu.env'))->toThrow(VaultException::class, 'larger than')
            ->and($frozen->readFile($this->dir.'/dev.env'))->toBe("A=1\n");
    });
});
