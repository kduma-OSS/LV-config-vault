<?php

declare(strict_types=1);

use KDuma\ConfigVault\Layer\AddSection;
use KDuma\ConfigVault\Layer\Position;
use KDuma\ConfigVault\Layer\RemoveSection;
use KDuma\ConfigVault\Layer\SetDescription;
use KDuma\ConfigVault\Layer\SetNote;
use KDuma\ConfigVault\Layer\SetValue;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use KDuma\ConfigVault\VaultFileEditor;
use KDuma\ConfigVault\VaultWriter;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-describe-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->file = $this->dir.'/production.env';
    $this->editor = new VaultFileEditor;
    $this->render = function (string $content, array $edits) {
        file_put_contents($this->file, $content);

        return $this->editor->renderEdits($this->file, $edits);
    };
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    @rmdir($this->dir);
});

it('sets, replaces and removes a description and keeps the layer note, candidates and free comments', function (): void {
    $render = $this->render;

    expect($render("A=1 # mine\n", [new SetDescription('A', "one\ntwo")]))->toBe("# one\n# two\nA=1 # mine\n")
        ->and($render("# OLD=1\n# old\nA=1\n", [new SetDescription('A', 'new')]))->toBe("# OLD=1\n# new\nA=1\n")
        ->and($render("# remark\n\nA=1\n", [new SetDescription('A', 'new')]))->toBe("# remark\n\n# new\nA=1\n")
        ->and($render("# old\nA=1\n", [new SetDescription('A', null)]))->toBe("A=1\n")
        ->and($render("# same\nA=1\n", [new SetDescription('A', 'same')]))->toBe("# same\nA=1\n")
        ->and($render("# == S ==\n# note\n\n#~ A=1\n", [new SetDescription('A', 'for the disabled one')]))->toBe("# == S ==\n# note\n\n# for the disabled one\n#~ A=1\n")
        ->and($render("A=1\r\nB=2\r\n", [new SetDescription('B', 'x')]))->toBe("A=1\r\n# x\r\nB=2\r\n");
});

it('refuses a description that is not valid or a key that is not defined', function (): void {
    $render = $this->render;

    expect(fn () => $render("A=1\n", [new SetDescription('A', 'KEY=value')]))->toThrow(VaultException::class, 'commented-out variable')
        ->and(fn () => $render("A=1\n", [new SetDescription('B', 'x')]))->toThrow(VaultException::class, 'B is not defined')
        ->and(fn () => $render("A=1\nA=2\n", [new SetDescription('A', 'x')]))->not->toThrow(VaultException::class);
});

it('sets and removes the layer note without touching the value or the description', function (): void {
    $render = $this->render;
    $secret = 'vault:v1:abcdef01:12345678:QUJD';

    expect($render("# d\nA=1\n", [new SetNote('A', 'note')]))->toBe("# d\nA=1 # note\n")
        ->and($render("A=\"x # y\" #old\n", [new SetNote('A', 'new')]))->toBe("A=\"x # y\" # new\n")
        ->and($render("A=1 # old\n", [new SetNote('A', null)]))->toBe("A=1\n")
        ->and($render("TOKEN=$secret\n", [new SetNote('TOKEN', 'rotated')]))->toBe("TOKEN=$secret # rotated\n")
        ->and($render("#~ A=1 # x\n", [new SetNote('A', 'y')]))->toBe("#~ A=1 # y\n")
        ->and(fn () => $render("A=1\n", [new SetNote('A', "a\nb")]))->toThrow(VaultException::class, 'single line')
        ->and(fn () => $render("A=1\n", [new SetNote('B', 'x')]))->toThrow(VaultException::class, 'not defined');
});

it('adds a key to the keys of a section before its subsections and after the note', function (): void {
    $render = $this->render;

    expect($render("# == S ==\nA=1\n\n# -- T --\nB=2\n", [new SetValue('N', 'x', position: Position::inSection('S'))]))->toBe("# == S ==\nA=1\nN=x\n\n# -- T --\nB=2\n")
        ->and($render("# == S ==\n# the note\n\n# -- T --\nB=2\n", [new SetValue('N', 'x', position: Position::inSection('S'))]))->toBe("# == S ==\n# the note\n\nN=x\n# -- T --\nB=2\n");
});

it('keeps the preamble on top when a key is added at the start, and finds banner headers', function (): void {
    $render = $this->render;
    $banner = str_repeat('#', 12);

    expect($render("# preamble\n\nA=1\n", [new SetValue('N', 'x', position: Position::start())]))->toBe("# preamble\n\nN=x\nA=1\n")
        ->and($render("$banner\n$banner\n### Mail ###\n$banner\n$banner\nA=1\n", [new AddSection('New', 'Mail')]))->toBe("# == New ==\n\n$banner\n$banner\n### Mail ###\n$banner\n$banner\nA=1\n");
});

it('removes a whole banner header with its note', function (): void {
    $render = $this->render;
    $banner = str_repeat('#', 12);

    expect($render("A=1\n\n$banner\n$banner\n### Mail ###\n$banner\n$banner\n# note\n\n", [new RemoveSection('Mail')]))->toBe("A=1\n");
});

it('describes a key in every layer file and sets a layer note through the writer', function (): void {
    file_put_contents($this->dir.'/default.env', "A=0\n");
    file_put_contents($this->dir.'/production.env', "# stale\nA=1\n");
    file_put_contents($this->dir.'/staging.env', "B=1\n");
    $writer = new VaultWriter(new Vault($this->dir));

    expect($writer->describe('A', 'Shared'))->toHaveCount(2)
        ->and(file_get_contents($this->dir.'/default.env'))->toBe("# Shared\nA=0\n")
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("# Shared\nA=1\n")
        ->and(file_get_contents($this->dir.'/staging.env'))->toBe("B=1\n")
        ->and($writer->describe('A', 'Shared'))->toBe([])
        ->and(fn () => $writer->describe('NOPE', 'x'))->toThrow(VaultException::class, 'not defined in any layer')
        ->and(basename($writer->note('production', 'A', 'only here')))->toBe('production.env')
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("# Shared\nA=1 # only here\n")
        ->and(fn () => $writer->note('default.x.y', 'A', 'x'))->toThrow(VaultException::class)
        ->and(fn () => $writer->note('prod', 'A', 'x'))->toThrow(VaultException::class, 'does not exist');
});
