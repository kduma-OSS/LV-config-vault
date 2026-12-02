<?php

declare(strict_types=1);

use App\Editor\ChangeSet;
use App\Editor\SaveConflict;
use App\Editor\SavePlan;
use App\Editor\SaveRejected;
use App\Matrix\CellState;
use App\Matrix\VaultMatrix;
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

it('judges public references by vault/config.json, before and after the edit', function (): void {
    $set = fn () => ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'VITE_X', 'value' => '${APP_NAME}', 'mode' => 'expression']]);
    $etags = ['production.env' => ($this->etag)('production.env')];

    try {
        $this->plan->save($etags, $set());
        $this->fail('expected a rejection');
    } catch (SaveRejected $e) {
        expect(implode("\n", $e->messages))->toContain('VITE_X -> APP_NAME is neither exported nor allowed');
    }

    file_put_contents($this->dir.'/config.json', '{"public": {"references": ["APP_NAME"]}}');
    $this->plan->save($etags, $set());

    expect(file_get_contents($this->dir.'/production.env'))->toContain('VITE_X=');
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

it('serialises saves with an exclusive lock and rejects the second writer with a conflict', function (): void {
    $held = null;
    $plan = new SavePlan($this->vault, null, function () use (&$held): void {
        $other = fopen($this->dir.'/.vault-lock', 'c');
        $held = ! flock($other, LOCK_EX | LOCK_NB); // a second writer cannot get in while the first one writes
        fclose($other);
    });
    $etags = ['production.env' => ($this->etag)('production.env')];
    $changeA = ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]);
    $changeB = ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'D', 'value' => '4']]);

    $plan->save($etags, $changeA);

    expect($held)->toBeTrue()
        ->and(fn () => $plan->save($etags, $changeB))->toThrow(SaveConflict::class)
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("B=2\nC=3\n")
        ->and(file_exists($this->dir.'/.vault-lock'))->toBeTrue();
});

it('gitignores the lock file', function (): void {
    expect(fnmatch(Vault::GITIGNORE_PATTERNS[2], '.vault-lock'))->toBeTrue()
        ->and($this->vault->missingGitignorePatterns())->toBe([]);
});

it('writes all files or none', function (): void {
    $plan = new SavePlan($this->vault, null, null, function (string $file): void {
        if ($file === 'production.env') {
            unlink($this->dir.'/production.env');
            mkdir($this->dir.'/production.env'); // the rename onto a directory fails
            file_put_contents($this->dir.'/production.env/x', '');
        }
    });
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $changes = ($this->changes)([
        ['op' => 'set', 'column' => 'default', 'name' => 'C', 'value' => '3'],
        ['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3'],
    ]);

    try {
        $plan->save($etags, $changes);
        $this->fail('expected a failure');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('nothing was saved')->not->toContain('C=3');
    }

    expect(file_get_contents($this->dir.'/default.env'))->toBe("A=1\n")
        ->and(glob($this->dir.'/.vault-*') ?: [])->toBe([$this->dir.'/.vault-lock']);

    unlink($this->dir.'/production.env/x');
    rmdir($this->dir.'/production.env');
    file_put_contents($this->dir.'/production.env', "B=2\n");
});

it('is not confused by a symbolic link at .gitignore', function (): void {
    $real = sys_get_temp_dir().'/vault-sp-gi-'.bin2hex(random_bytes(4));
    rename($this->dir.'/.gitignore', $real);
    symlink($real, $this->dir.'/.gitignore');

    try {
        $result = $this->plan->save(['production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));
    } finally {
        unlink($this->dir.'/.gitignore');
        unlink($real);
    }

    expect($result->saved)->toBe(['production.env']);
});

it('is not confused by a symbolic link at another layer file', function (): void {
    $real = sys_get_temp_dir().'/vault-sp-ln-'.bin2hex(random_bytes(4));
    rename($this->dir.'/default.env', $real);
    symlink($real, $this->dir.'/default.env');

    try {
        $result = $this->plan->save(['production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));
    } finally {
        unlink($this->dir.'/default.env');
        unlink($real);
    }

    expect($result->saved)->toBe(['production.env']);
});

it('still blocks a real new problem when .gitignore is a link', function (): void {
    $real = sys_get_temp_dir().'/vault-sp-gi-'.bin2hex(random_bytes(4));
    rename($this->dir.'/.gitignore', $real);
    symlink($real, $this->dir.'/.gitignore');
    $plan = new SavePlan($this->vault, fn (Vault $v): array => str_contains((string) file_get_contents($v->directory().'/production.env'), 'C=3') ? ['Vault: boom'] : []);

    try {
        expect(fn () => $plan->save(['production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']])))->toThrow(SaveRejected::class);
    } finally {
        unlink($this->dir.'/.gitignore');
        unlink($real);
    }
});

it('saves the first secret of an environment whose public key is a symbolic link', function (): void {
    $real = sys_get_temp_dir().'/vault-sp-pk-'.bin2hex(random_bytes(4));
    rename($this->dir.'/production.public.key', $real);
    symlink($real, $this->dir.'/production.public.key');

    try {
        $result = $this->plan->save(['production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'S', 'value' => 'x', 'mode' => 'secret']]));
    } finally {
        unlink($this->dir.'/production.public.key');
        unlink($real);
    }

    expect($result->saved)->toBe(['production.env'])
        ->and(file_get_contents($this->dir.'/production.env'))->toContain('S=vault:v1:');
});

it('keeps unsectioned keys in queue order in an empty layer even when a section is added between them', function (): void {
    file_put_contents($this->dir.'/staging.env', '');
    $result = $this->plan->save(['staging.env' => ($this->etag)('staging.env')], ($this->changes)([
        ['op' => 'set', 'column' => 'staging', 'name' => 'A', 'value' => '1'],
        ['op' => 'set', 'column' => 'staging', 'name' => 'S1', 'value' => '2', 'section' => 'Sec'],
        ['op' => 'set', 'column' => 'staging', 'name' => 'B', 'value' => '${A}'],
    ]));
    $content = (string) file_get_contents($this->dir.'/staging.env');

    expect($result->saved)->toBe(['staging.env'])
        ->and(strpos($content, 'A=1'))->toBeLessThan((int) strpos($content, 'B='))
        ->and(strpos($content, 'B='))->toBeLessThan((int) strpos($content, 'S1=2'));
});

it('judges public names by the prefixes of vault/config.json, in the checked copy too', function (): void {
    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["PUSHER_"]}}');
    $etags = ['production.env' => ($this->etag)('production.env')];
    $set = fn () => ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'PUSHER_KEY', 'value' => '${APP_NAME}', 'mode' => 'expression']]);

    try {
        $this->plan->save($etags, $set());
        $this->fail('expected a rejection');
    } catch (SaveRejected $e) {
        expect(implode("\n", $e->messages))->toContain('PUSHER_KEY -> APP_NAME is neither exported nor allowed');
    }
});

it('saves a comment without any private key and leaves the value alone', function (): void {
    $cipher = KeyPair::seal('production', 'T', 'secret', $this->pair->publicKey());
    file_put_contents($this->dir.'/production.env', "B=2\nT={$cipher}\n");
    $etags = ['production.env' => ($this->etag)('production.env')];

    $this->plan->save($etags, ($this->changes)([
        ['op' => 'comment', 'column' => 'production', 'name' => 'T', 'comment' => 'api token'],
        ['op' => 'comment', 'column' => 'production', 'name' => 'B', 'comment' => "a\nb"],
    ]));

    expect(file_get_contents($this->dir.'/production.env'))->toBe("# a\n# b\nB=2\nT={$cipher} # api token\n");
});

it('puts comment edits after the other edits of the file, whatever the order of the changes', function (): void {
    $this->plan->save(['production.env' => ($this->etag)('production.env')], ($this->changes)([
        ['op' => 'comment', 'column' => 'production', 'name' => 'NEW', 'comment' => 'fresh'],
        ['op' => 'set', 'column' => 'production', 'name' => 'NEW', 'value' => 'v'],
    ]));

    expect(file_get_contents($this->dir.'/production.env'))->toBe("B=2\nNEW=v # fresh\n");
});

it('rejects a comment on a key that does not exist', function (): void {
    expect(fn () => $this->plan->preview(['production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'comment', 'column' => 'production', 'name' => 'NOPE', 'comment' => 'x']])))
        ->toThrow(VaultException::class, 'NOPE is not defined');
});

it('removes the comment lines with a removed key and refuses remove plus comment of the same key', function (): void {
    file_put_contents($this->dir.'/production.env', "# about B\nB=2\n# about C\nC=3\n");
    $etags = ['production.env' => ($this->etag)('production.env')];

    $this->plan->save($etags, ($this->changes)([['op' => 'remove', 'column' => 'production', 'name' => 'B']]));

    expect(file_get_contents($this->dir.'/production.env'))->toBe("# about C\nC=3\n");

    expect(fn () => $this->plan->preview(['production.env' => ($this->etag)('production.env')], ($this->changes)([
        ['op' => 'comment', 'column' => 'production', 'name' => 'C', 'comment' => 'x'],
        ['op' => 'remove', 'column' => 'production', 'name' => 'C'],
    ])))->toThrow(VaultException::class, 'removed and commented');
});

it('previews and materializes layout without changing layers and rejects a stale first creation', function (): void {
    $changes = ($this->changes)([['op' => 'layout', 'document' => [
        'version' => 1,
        'sections' => [['name' => 'Storage', 'items' => [
            ['group' => 'FTP', 'items' => [['key' => 'B', 'description' => 'Host']]],
        ]]],
    ]]]);

    $tags = ['layout.json' => null];
    $files = $this->plan->preview($tags, $changes)->files;
    expect(array_column($files, 'file'))->toBe(['layout.json'])
        ->and($files[0]['diff'])->toStartWith("--- /dev/null\n+++ b/layout.json\n")
        ->and(is_file($this->dir.'/layout.json'))->toBeFalse()
        ->and($this->plan->save($tags, $changes)->saved)->toBe(['layout.json'])
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("B=2\n")
        ->and($this->vault->layout()->positions()['B'])->toBe([
            'section' => 'Storage', 'subsection' => 'FTP', 'description' => 'Host',
        ])
        ->and(fn () => $this->plan->save($tags, $changes))->toThrow(SaveConflict::class);
});

it('writes only layout.json for a layout-only save that reorders several keys across groups', function (): void {
    file_put_contents($this->dir.'/default.env', "A=1\nC=3\nD=4\n");
    file_put_contents($this->dir.'/layout.json', json_encode(['version' => 1, 'sections' => [
        ['name' => 'Mail', 'items' => [['group' => 'Delivery', 'items' => [['key' => 'A'], ['key' => 'B']]]]],
        ['name' => 'Storage', 'items' => [['key' => 'C'], ['group' => 'Images', 'items' => [['key' => 'D']]]]],
    ]], JSON_PRETTY_PRINT));
    $files = ['default.env', 'production.env', 'production.public.key', '.gitignore'];
    $before = array_map(fn (string $file): string => (string) file_get_contents($this->dir.'/'.$file), array_combine($files, $files));

    // A and D leave their groups together and land before C, in document order
    $changes = ($this->changes)([['op' => 'layout', 'document' => ['version' => 1, 'sections' => [
        ['name' => 'Mail', 'items' => [['group' => 'Delivery', 'items' => [['key' => 'B']]]]],
        ['name' => 'Storage', 'items' => [['key' => 'A'], ['key' => 'D'], ['key' => 'C'], ['group' => 'Images', 'items' => []]]],
    ]]]]);
    $tags = ['layout.json' => ($this->etag)('layout.json')];

    expect(array_column($this->plan->preview($tags, $changes)->files, 'file'))->toBe(['layout.json'])
        ->and($this->plan->save($tags, $changes)->saved)->toBe(['layout.json'])
        ->and(array_map(fn (string $file): string => (string) file_get_contents($this->dir.'/'.$file), array_combine($files, $files)))->toBe($before)
        ->and($this->vault->layout()->positions())->toHaveKeys(['A', 'B', 'C', 'D'])
        ->and($this->vault->layout()->positions()['A']['section'])->toBe('Storage')
        ->and($this->vault->layout()->positions()['D'])->toMatchArray(['section' => 'Storage', 'subsection' => null])
        ->and(array_keys($this->vault->layout()->positions()))->toBe(['B', 'A', 'D', 'C']);
});

it('keeps a row with only a disabled definition in the matrix', function (): void {
    $changes = ($this->changes)([['op' => 'disable', 'column' => 'production', 'name' => 'B']]);
    $this->plan->save(['production.env' => ($this->etag)('production.env')], $changes);
    $matrix = VaultMatrix::build($this->vault);

    expect($matrix->cell('B', 'production')->disabled['value'])->toBe('2')
        ->and($matrix->cell('B', 'production')->state)->toBe(CellState::Missing)
        ->and($matrix->layout()['unassigned'])->toContain('B');
});

it('rolls back a layer change if the combined layout save fails', function (): void {
    $plan = new SavePlan($this->vault, null, null, static function (string $file): void {
        if ($file === 'layout.json') {
            throw new RuntimeException('simulated failure');
        }
    });
    $changes = ($this->changes)([
        ['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3'],
        ['op' => 'layout', 'document' => ['version' => 1, 'sections' => []]],
    ]);

    expect(fn () => $plan->save(['production.env' => ($this->etag)('production.env'), 'layout.json' => null], $changes))
        ->toThrow(VaultException::class, 'nothing was saved')
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("B=2\n")
        ->and(is_file($this->dir.'/layout.json'))->toBeFalse();
});

it('places consecutive new keys after explicit and implicit anchors in queue order', function (): void {
    $changes = ($this->changes)([
        ['op' => 'set', 'column' => 'production', 'name' => 'FIRST', 'value' => '1', 'after' => 'B'],
        ['op' => 'set', 'column' => 'production', 'name' => 'SECOND', 'value' => '2'],
    ]);

    $this->plan->save(['production.env' => ($this->etag)('production.env')], $changes);

    expect(file_get_contents($this->dir.'/production.env'))->toBe("B=2\nFIRST=1\nSECOND=2\n");
});
