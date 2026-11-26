<?php

declare(strict_types=1);

use KDuma\ConfigVault\Editor\ChangeSet;
use KDuma\ConfigVault\Editor\SaveConflict;
use KDuma\ConfigVault\Editor\SavePlan;
use KDuma\ConfigVault\Editor\SaveRejected;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-sp-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->pair = KeyPair::generate();
    file_put_contents($this->dir.'/.gitignore', implode("\n", Vault::GITIGNORE_PATTERNS)."\n");
    file_put_contents($this->dir.'/default.env', "A=1\n");
    file_put_contents($this->dir.'/production.env', "B=2\n");
    file_put_contents($this->dir.'/production.public.key', $this->pair->publicKey());
    $this->vault = new Vault($this->dir);
    $this->plan = new SavePlan($this->vault);
    $this->etag = fn (string $f): ?string => is_file($this->dir.'/'.$f) ? hash('sha256', (string) file_get_contents($this->dir.'/'.$f)) : null;
    $this->changes = fn (array $c): ChangeSet => ChangeSet::parse($c, $this->vault);
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    rmdir($this->dir);
});

it('previews only changed files, in change order', function (): void {
    $result = $this->plan->preview(
        ['production.env' => ($this->etag)('production.env'), 'default.env' => ($this->etag)('default.env')],
        ($this->changes)([
            ['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3'],
            ['op' => 'set', 'column' => 'default', 'name' => 'A', 'value' => '1'], // unchanged
        ]),
    );

    expect(array_column($result->files, 'file'))->toBe(['production.env'])
        ->and($result->problems)->toBe([]);
});

it('requires an etag for every touched file', function (): void {
    expect(fn () => $this->plan->preview([], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']])))
        ->toThrow(VaultException::class);
});

it('reports conflicts and leaves no temporary directory behind', function (): void {
    $before = glob(sys_get_temp_dir().'/vault-edit-*') ?: [];

    try {
        $this->plan->save(['production.env' => str_repeat('0', 64)], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));
        $this->fail('expected a conflict');
    } catch (SaveConflict $e) {
        expect($e->files)->toBe(['production.env']);
    }

    $this->plan->preview(['production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));

    expect(glob(sys_get_temp_dir().'/vault-edit-*') ?: [])->toBe($before)
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("B=2\n");
});

it('saves despite a problem that exists already and reports it in the preview', function (): void {
    file_put_contents($this->dir.'/default.env', "A=1\nA=2\n");
    $etags = ['production.env' => ($this->etag)('production.env')];
    $changes = ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]);
    $preview = $this->plan->preview($etags, $changes);

    expect(implode("\n", $preview->problems))->toContain('more than once')
        ->and($preview->newProblems)->toBe([])
        ->and($this->plan->save($etags, $changes)->saved)->toBe(['production.env'])
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("B=2\nC=3\n");
});

it('rejects a save that introduces a problem and writes nothing', function (): void {
    $plan = new SavePlan($this->vault, fn (Vault $v): array => str_contains((string) file_get_contents($v->directory().'/production.env'), 'C=3') ? ['Vault: boom (in production.env)'] : []);
    $etags = ['production.env' => ($this->etag)('production.env')];
    $changes = ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]);

    expect($plan->preview($etags, $changes)->newProblems)->toBe(['Vault: boom (in production.env)']);

    try {
        $plan->save($etags, $changes);
        $this->fail('expected a rejection');
    } catch (SaveRejected $e) {
        expect($e->messages)->toBe(['Vault: boom (in production.env)'])
            ->and(file_get_contents($this->dir.'/production.env'))->toBe("B=2\n");
    }
});

it('fixes a problem that exists already', function (): void {
    $old = KeyPair::generate();
    file_put_contents($this->dir.'/production.env', 'TOKEN='.KeyPair::seal('production', 'TOKEN', 'x', $old->publicKey())."\n");
    $etags = ['production.env' => ($this->etag)('production.env')];
    $changes = ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'TOKEN', 'value' => 'fresh', 'mode' => 'secret']]);

    expect($this->vault->check())->not->toBe([])
        ->and($this->plan->preview($etags, $changes)->problems)->toBe([]);

    $this->plan->save($etags, $changes);

    expect($this->vault->check())->toBe([]);
});

it('never copies private keys to the checked copy', function (): void {
    file_put_contents($this->dir.'/production.decrypt.key', $this->pair->secretKey());
    $result = $this->plan->preview(['production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));
    unlink($this->dir.'/production.decrypt.key');

    expect($result->problems)->toBe([]);
});

it('creates a variant file that exists only through its column', function (): void {
    file_put_contents($this->dir.'/production.web.env', "W=1\n");
    $result = $this->plan->save(['production.web.env' => ($this->etag)('production.web.env')], ($this->changes)([['op' => 'set', 'column' => 'production.web', 'name' => 'S', 'value' => 'x', 'mode' => 'secret']]));

    expect($result->saved)->toBe(['production.web.env'])
        ->and(file_get_contents($this->dir.'/production.web.env'))->toContain("W=1\nS=vault:v1:");
});
