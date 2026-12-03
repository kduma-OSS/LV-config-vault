<?php

declare(strict_types=1);

use App\Editor\ChangeSet;
use App\Editor\SaveConflict;
use App\Editor\SavePlan;
use App\Editor\SaveRejected;
use App\Matrix\CellState;
use App\Matrix\VaultMatrix;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Structure\StructureWriter;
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

    expect(array_column($result->files, 'file'))->toBe(['production.env', 'default.env'])
        ->and($result->problems)->toBe([]);
});

it('requires an etag for every touched file', function (): void {
    expect(fn () => $this->plan->preview([], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']])))
        ->toThrow(VaultException::class);
});

it('reports conflicts and leaves no temporary directory behind', function (): void {
    $before = glob(sys_get_temp_dir().'/vault-edit-*') ?: [];

    try {
        $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => str_repeat('0', 64)], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));
        $this->fail('expected a conflict');
    } catch (SaveConflict $e) {
        expect($e->files)->toBe(['production.env']);
    }

    $this->plan->preview(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));

    expect(glob(sys_get_temp_dir().'/vault-edit-*') ?: [])->toBe($before)
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("B=2\n");
});

it('saves despite a problem that exists already and reports it in the preview', function (): void {
    file_put_contents($this->dir.'/default.env', "A=1\nA=2\n");
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $changes = ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]);
    $preview = $this->plan->preview($etags, $changes);

    expect(implode("\n", $preview->problems))->toContain('more than once')
        ->and($preview->newProblems)->toBe([])
        ->and($this->plan->save($etags, $changes)->saved)->toBe(['production.env', 'default.env'])
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("B=2\nC=3\n");
});

it('rejects a save that introduces a problem and writes nothing', function (): void {
    $plan = new SavePlan($this->vault, fn (Vault $v): array => str_contains((string) file_get_contents($v->directory().'/production.env'), 'C=3') ? ['Vault: boom (in production.env)'] : []);
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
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
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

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
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $changes = ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'TOKEN', 'value' => 'fresh', 'mode' => 'secret']]);

    expect($this->vault->check())->not->toBe([])
        ->and($this->plan->preview($etags, $changes)->problems)->toBe([]);

    $this->plan->save($etags, $changes);

    expect($this->vault->check())->toBe([]);
});

it('never copies private keys to the checked copy', function (): void {
    file_put_contents($this->dir.'/production.decrypt.key', $this->pair->secretKey());
    $result = $this->plan->preview(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));
    unlink($this->dir.'/production.decrypt.key');

    expect($result->problems)->toBe([]);
});

it('creates a variant file that exists only through its column', function (): void {
    file_put_contents($this->dir.'/production.web.env', "W=1\n");
    $result = $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.web.env' => ($this->etag)('production.web.env')], ($this->changes)([['op' => 'set', 'column' => 'production.web', 'name' => 'S', 'value' => 'x', 'mode' => 'secret']]));

    expect($result->saved)->toBe(['production.web.env', 'default.env'])
        ->and(file_get_contents($this->dir.'/production.web.env'))->toContain("W=1\nS=vault:v1:");
});

it('serialises saves with an exclusive lock and rejects the second writer with a conflict', function (): void {
    $held = null;
    $plan = new SavePlan($this->vault, null, function () use (&$held): void {
        $other = fopen($this->dir.'/.vault-lock', 'c');
        $held = ! flock($other, LOCK_EX | LOCK_NB); // a second writer cannot get in while the first one writes
        fclose($other);
    });
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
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
        $result = $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));
    } finally {
        unlink($this->dir.'/.gitignore');
        unlink($real);
    }

    expect($result->saved)->toBe(['production.env', 'default.env']);
});

it('is not confused by a symbolic link at another layer file', function (): void {
    $real = sys_get_temp_dir().'/vault-sp-ln-'.bin2hex(random_bytes(4));
    rename($this->dir.'/default.env', $real);
    symlink($real, $this->dir.'/default.env');

    try {
        $result = $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));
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
        expect(fn () => $plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']])))->toThrow(SaveRejected::class);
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
        $result = $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'S', 'value' => 'x', 'mode' => 'secret']]));
    } finally {
        unlink($this->dir.'/production.public.key');
        unlink($real);
    }

    expect($result->saved)->toBe(['production.env', 'default.env'])
        ->and(file_get_contents($this->dir.'/production.env'))->toContain('S=vault:v1:');
});

it('keeps unsectioned keys in queue order in an empty layer even when a section is added between them', function (): void {
    file_put_contents($this->dir.'/staging.env', '');
    $result = $this->plan->save(['default.env' => ($this->etag)('default.env'), 'staging.env' => ($this->etag)('staging.env')], ($this->changes)([
        ['op' => 'set', 'column' => 'staging', 'name' => 'N1', 'value' => '1'],
        ['op' => 'set', 'column' => 'staging', 'name' => 'S1', 'value' => '2', 'section' => 'Sec'],
        ['op' => 'set', 'column' => 'staging', 'name' => 'N2', 'value' => '${N1}'],
    ]));
    $content = (string) file_get_contents($this->dir.'/staging.env');

    expect($result->saved)->toBe(['staging.env', 'default.env'])
        ->and(strpos($content, 'N1=1'))->toBeLessThan((int) strpos($content, 'N2='))
        ->and(strpos($content, 'N2='))->toBeLessThan((int) strpos($content, 'S1=2'));
});

it('judges public names by the prefixes of vault/config.json, in the checked copy too', function (): void {
    file_put_contents($this->dir.'/config.json', '{"public": {"prefixes": ["PUSHER_"]}}');
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $set = fn () => ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'PUSHER_KEY', 'value' => '${APP_NAME}', 'mode' => 'expression']]);

    try {
        $this->plan->save($etags, $set());
        $this->fail('expected a rejection');
    } catch (SaveRejected $e) {
        expect(implode("\n", $e->messages))->toContain('PUSHER_KEY -> APP_NAME is neither exported nor allowed');
    }
});

it('saves a layer note without any private key and leaves the value alone', function (): void {
    $cipher = KeyPair::seal('production', 'T', 'secret', $this->pair->publicKey());
    file_put_contents($this->dir.'/production.env', "B=2\nT={$cipher}\n");
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

    $this->plan->save($etags, ($this->changes)([
        ['op' => 'comment', 'column' => 'production', 'name' => 'T', 'comment' => 'api token'],
        ['op' => 'comment', 'column' => 'production', 'name' => 'B', 'comment' => 'mine'],
    ]));

    expect(file_get_contents($this->dir.'/production.env'))->toBe("B=2 # mine\nT={$cipher} # api token\n");
});

it('puts comment edits after the other edits of the file, whatever the order of the changes', function (): void {
    $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([
        ['op' => 'comment', 'column' => 'production', 'name' => 'NEW', 'comment' => 'fresh'],
        ['op' => 'set', 'column' => 'production', 'name' => 'NEW', 'value' => 'v'],
    ]));

    expect(file_get_contents($this->dir.'/production.env'))->toBe("B=2\nNEW=v # fresh\n");
});

it('rejects a comment on a key that does not exist', function (): void {
    expect(fn () => $this->plan->preview(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'comment', 'column' => 'production', 'name' => 'NOPE', 'comment' => 'x']])))
        ->toThrow(VaultException::class, 'NOPE is not defined');
});

it('removes the comment lines with a removed key and refuses remove plus comment of the same key', function (): void {
    file_put_contents($this->dir.'/production.env', "# about B\nB=2\n# about C\nC=3\n");
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

    $this->plan->save($etags, ($this->changes)([['op' => 'remove', 'column' => 'production', 'name' => 'B']]));

    expect(file_get_contents($this->dir.'/production.env'))->toBe("# about C\nC=3\n");

    expect(fn () => $this->plan->preview(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([
        ['op' => 'comment', 'column' => 'production', 'name' => 'C', 'comment' => 'x'],
        ['op' => 'remove', 'column' => 'production', 'name' => 'C'],
    ])))->toThrow(VaultException::class, 'removed and commented');
});

function savePlanDocument(): array
{
    return ['version' => 1, 'sections' => [
        ['name' => 'Mail', 'note' => 'Outgoing **mail**', 'items' => [['key' => 'A', 'description' => "Sender\nof all mail"]]],
        ['name' => 'Storage', 'items' => [['key' => 'B', 'description' => 'Bucket'], ['group' => 'FTP', 'items' => []]]],
    ]];
}

it('writes the structure into every layer, byte for byte the same values, and previews the same files', function (): void {
    $tags = fn (): array => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $changes = ($this->changes)([['op' => 'layout', 'document' => savePlanDocument()]]);
    $preview = $this->plan->preview($tags(), $changes);

    expect(array_column($preview->files, 'file'))->toBe(['default.env', 'production.env'])
        ->and(file_get_contents($this->dir.'/default.env'))->toBe("A=1\n");

    $saved = $this->plan->save($tags(), $changes)->saved;
    $default = (string) file_get_contents($this->dir.'/default.env');
    $production = (string) file_get_contents($this->dir.'/production.env');

    expect($saved)->toBe(['default.env', 'production.env'])
        ->and($default)->toContain("# Outgoing **mail**\n\n# Sender\n# of all mail\nA=1\n")
        ->and($default)->toContain('######## Storage')
        ->and($default)->toContain('FTP')
        ->and($production)->not->toContain('Mail')
        ->and($production)->toContain("# Bucket\nB=2\n")
        ->and($this->vault->readLayer($this->dir.'/default.env')['A']->rawValue)->toBe('1')
        ->and($this->vault->readLayer($this->dir.'/production.env')['B']->rawValue)->toBe('2')
        ->and($this->vault->structure()->drift())->toBe([])
        ->and($this->vault->structure()->document())->toBe(savePlanDocument())
        ->and(VaultMatrix::build($this->vault)->layout()['document'])->toBe(savePlanDocument());

    // a second save of the same document changes nothing
    expect($this->plan->save($tags(), $changes)->saved)->toBe([]);
});

it('creates default.env with the skeleton when it is missing', function (): void {
    unlink($this->dir.'/default.env');
    $document = ['version' => 1, 'sections' => [['name' => 'Storage', 'items' => [['key' => 'B']]]]];
    $result = $this->plan->save(['default.env' => null, 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'layout', 'document' => $document]]));

    expect($result->saved)->toBe(['default.env', 'production.env'])
        ->and(file_get_contents($this->dir.'/default.env'))->toContain('Storage');
});

it('requires the etag of every layer file for a structure save and reports every mismatch', function (): void {
    $changes = ($this->changes)([['op' => 'layout', 'document' => savePlanDocument()]]);

    expect(fn () => $this->plan->preview(['production.env' => ($this->etag)('production.env')], $changes))->toThrow(VaultException::class, 'the etag of default.env is missing');

    file_put_contents($this->dir.'/staging.env', "S=1\n");

    try {
        $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => str_repeat('0', 64), 'staging.env' => ($this->etag)('staging.env')], ($this->changes)([['op' => 'layout', 'document' => ['version' => 1, 'sections' => [['name' => 'S', 'items' => [['key' => 'A'], ['key' => 'B'], ['key' => 'S']]]]]]]));
        $this->fail('expected a conflict');
    } catch (SaveConflict $e) {
        expect($e->files)->toBe(['production.env']);
    }

    expect(file_get_contents($this->dir.'/default.env'))->toBe("A=1\n");
});

it('refuses the retired layout.json etag', function (): void {
    expect(fn () => $this->plan->preview(['layout.json' => null, 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']])))
        ->toThrow(VaultException::class, 'layout.json is no longer used');
});

it('makes the structure read-only when a layer cannot be rewritten and refuses the layout operation', function (): void {
    file_put_contents($this->dir.'/production.env', "B=2\nB=3\n");
    $tags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $layout = VaultMatrix::build($this->vault)->layout();

    expect($layout['writable'])->toBeFalse()
        ->and($layout['reason'])->toContain('production.env')
        ->and(fn () => $this->plan->preview($tags, ($this->changes)([['op' => 'layout', 'document' => savePlanDocument()]])))->toThrow(VaultException::class, 'read-only');
});

it('puts a new key in its canonical slot with the shared description and creates the banners with their notes', function (): void {
    file_put_contents($this->dir.'/default.env', "M1=1\nM2=2\nB=2\nH=h\n");
    file_put_contents($this->dir.'/production.env', "B=2\n");
    $document = ['version' => 1, 'sections' => [
        ['name' => 'Mail', 'note' => 'Outgoing', 'items' => [['key' => 'M1', 'description' => 'First'], ['key' => 'M2', 'description' => "Second\nline"]]],
        ['name' => 'Storage', 'items' => [['key' => 'B', 'description' => 'Bucket'], ['group' => 'FTP', 'note' => 'Import', 'items' => [['key' => 'H', 'description' => 'Host']]]]],
    ]];
    $tags = fn (): array => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $this->plan->save($tags(), ($this->changes)([['op' => 'layout', 'document' => $document]]));
    $skeleton = (string) file_get_contents($this->dir.'/production.env');

    expect($skeleton)->not->toContain('Mail')->and($skeleton)->not->toContain('FTP');

    $this->plan->save($tags(), ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'M2', 'value' => 'mine']]));
    $banners = (string) file_get_contents($this->dir.'/production.env');

    expect($banners)->toContain("# Outgoing\n\n# Second\n# line\nM2=mine\n")
        ->and(strpos($banners, 'Mail'))->toBeLessThan((int) strpos($banners, 'Storage'));

    $this->plan->save($tags(), ($this->changes)([
        ['op' => 'set', 'column' => 'production', 'name' => 'H', 'value' => 'ftp.example'],
        ['op' => 'set', 'column' => 'production', 'name' => 'M1', 'value' => 'first'],
    ]));
    $after = (string) file_get_contents($this->dir.'/production.env');

    expect($after)->toContain("# First\nM1=first\n# Second\n# line\nM2=mine\n")
        ->and($after)->toContain("# Import\n\n# Host\nH=ftp.example\n")
        ->and(strpos($after, '# Bucket'))->toBeLessThan((int) strpos($after, 'FTP'))
        ->and($this->vault->structure()->drift())->toBe([])
        ->and($this->vault->structure()->document())->toBe($document);
});

it('places new keys after the nearest preceding key of the group and at the start of the group', function (): void {
    file_put_contents($this->dir.'/default.env', "# == Storage ==\n# Driver\nDRIVER=s3\nBUCKET=b\nREGION=r\n");
    file_put_contents($this->dir.'/production.env', "# == Storage ==\nDRIVER=file\nREGION=eu\n");
    $tags = fn (): array => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

    $this->plan->save($tags(), ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'BUCKET', 'value' => 'mine']]));

    expect(file_get_contents($this->dir.'/production.env'))->toContain("DRIVER=file\nBUCKET=mine\nREGION=eu\n");

    file_put_contents($this->dir.'/production.env', "# == Storage ==\nREGION=eu\n");
    $this->plan->save($tags(), ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'DRIVER', 'value' => 'ftp']]));
    $content = (string) file_get_contents($this->dir.'/production.env');

    expect($content)->toContain("# Driver\nDRIVER=ftp\nREGION=eu\n")
        ->and(substr_count($content, 'Storage'))->toBe(1);
});

it('never moves existing keys on a value save and does not mind existing drift', function (): void {
    file_put_contents($this->dir.'/default.env', "# == Storage ==\nA=1\nB=2\nC=0\n");
    file_put_contents($this->dir.'/production.env', "# == Storage ==\nB=9\nA=8\n");
    $before = $this->vault->structure()->drift();
    $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));

    expect($before)->not->toBe([])
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("# == Storage ==\nB=9\nC=3\nA=8\n")
        ->and($this->vault->structure()->drift())->toContain('production.env: key order differs');
});

it('writes the comment operation as the inline layer note and refuses several lines', function (): void {
    $tags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $this->plan->save($tags, ($this->changes)([['op' => 'comment', 'column' => 'production', 'name' => 'B', 'comment' => 'mine']]));

    expect(file_get_contents($this->dir.'/production.env'))->toBe("B=2 # mine\n")
        ->and(VaultMatrix::build($this->vault)->cell('B', 'production')->comment)->toBe('mine')
        ->and(fn () => ($this->changes)([['op' => 'comment', 'column' => 'production', 'name' => 'B', 'comment' => "a\nb"]]))->toThrow(VaultException::class, 'single line');

    $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'comment', 'column' => 'production', 'name' => 'B', 'comment' => null]]));

    expect(file_get_contents($this->dir.'/production.env'))->toBe("B=2\n");
});

it('refuses a structure save that cannot keep a differing multi-line comment and names the key and the file', function (): void {
    file_put_contents($this->dir.'/default.env', "A=1\n# Bucket\nB=1\n");
    file_put_contents($this->dir.'/production.env', "# line one\n# line two\nB=2\n");
    $document = ['version' => 1, 'sections' => [['name' => 'Mail', 'items' => [['key' => 'A'], ['key' => 'B', 'description' => 'Bucket']]]]];
    $tags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

    try {
        $this->plan->save($tags, ($this->changes)([['op' => 'layout', 'document' => $document]]));
        $this->fail('expected a conflict');
    } catch (VaultException $e) {
        expect($e->getMessage())->toContain('B')->toContain('production.env');
    }

    expect(file_get_contents($this->dir.'/production.env'))->toBe("# line one\n# line two\nB=2\n");
});

it('applies value edits and the structure of the same request together', function (): void {
    $document = ['version' => 1, 'sections' => [
        ['name' => 'Mail', 'items' => [['key' => 'A'], ['key' => 'NEW', 'description' => 'Fresh']]],
        ['name' => 'Storage', 'items' => []],
    ]];
    $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([
        ['op' => 'set', 'column' => 'production', 'name' => 'NEW', 'value' => 'n'],
        ['op' => 'remove', 'column' => 'production', 'name' => 'B'],
        ['op' => 'comment', 'column' => 'production', 'name' => 'NEW', 'comment' => 'layer'],
        ['op' => 'layout', 'document' => $document],
    ]));

    expect(file_get_contents($this->dir.'/production.env'))->toContain("# Fresh\nNEW=n # layer\n")
        ->and(file_get_contents($this->dir.'/production.env'))->not->toContain('B=2')
        ->and($this->vault->structure()->drift())->toBe([]);
});

it('rolls back a layer change if the combined structure save fails', function (): void {
    $plan = new SavePlan($this->vault, null, null, static function (string $file): void {
        if ($file === 'production.env') {
            throw new RuntimeException('simulated failure');
        }
    });
    $changes = ($this->changes)([
        ['op' => 'set', 'column' => 'default', 'name' => 'C', 'value' => '3'],
        ['op' => 'layout', 'document' => ['version' => 1, 'sections' => [['name' => 'S', 'items' => [['key' => 'A'], ['key' => 'B'], ['key' => 'C']]]]]],
    ]);

    expect(fn () => $plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], $changes))
        ->toThrow(VaultException::class, 'nothing was saved')
        ->and(file_get_contents($this->dir.'/default.env'))->toBe("A=1\n")
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("B=2\n");
});

it('keeps a row with only a disabled definition in the matrix', function (): void {
    $changes = ($this->changes)([['op' => 'disable', 'column' => 'production', 'name' => 'B']]);
    $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], $changes);
    $matrix = VaultMatrix::build($this->vault);

    expect($matrix->cell('B', 'production')->disabled['value'])->toBe('2')
        ->and($matrix->cell('B', 'production')->state)->toBe(CellState::Missing)
        ->and(array_column($matrix->rows(), 'disabledOnly', 'name'))->toMatchArray(['A' => false, 'B' => true]);
});

it('places consecutive new keys after explicit and implicit anchors in queue order', function (): void {
    $changes = ($this->changes)([
        ['op' => 'set', 'column' => 'production', 'name' => 'FIRST', 'value' => '1', 'after' => 'B'],
        ['op' => 'set', 'column' => 'production', 'name' => 'SECOND', 'value' => '2'],
    ]);

    $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], $changes);

    expect(file_get_contents($this->dir.'/production.env'))->toBe("B=2\nFIRST=1\nSECOND=2\n");
});

it('keeps the inline note of a key that is in one layer through a structure save, and imports it only when it becomes the description', function (): void {
    file_put_contents($this->dir.'/default.env', "A=1 # shared\nB=1 # mine\n");
    file_put_contents($this->dir.'/production.env', "A=2 # shared\nB=2 # other\nC=3 # alone\n");
    $tags = fn (): array => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $document = fn (array $descriptions): array => ['version' => 1, 'sections' => [['name' => 'S', 'items' => array_map(
        static fn (string $key): array => ['key' => $key] + (isset($descriptions[$key]) ? ['description' => $descriptions[$key]] : []),
        ['A', 'B', 'C'],
    )]]];
    $layout = VaultMatrix::build($this->vault)->layout();

    expect($layout['inlineCandidates'])->toBe(['A' => 'shared', 'C' => 'alone'])
        ->and($layout['drift'])->toBe(['C is missing from default.env']);

    $this->plan->save($tags(), ($this->changes)([['op' => 'layout', 'document' => $document([])]]));

    expect(file_get_contents($this->dir.'/production.env'))->toContain("A=2 # shared\nB=2 # other\nC=3 # alone\n")
        ->and(file_get_contents($this->dir.'/default.env'))->toContain("A=1 # shared\nB=1 # mine\n");

    // the import: the description becomes the inline text, identical copies are dropped in every layer
    $this->plan->save($tags(), ($this->changes)([['op' => 'layout', 'document' => $document(['A' => 'shared', 'C' => 'alone'])]]));
    $default = (string) file_get_contents($this->dir.'/default.env');
    $production = (string) file_get_contents($this->dir.'/production.env');

    expect($default)->toContain("# shared\nA=1\nB=1 # mine\n")
        ->and($production)->toContain("# shared\nA=2\nB=2 # other\n# alone\nC=3\n")
        ->and($this->vault->structure()->drift())->toBe([])
        ->and($this->vault->structure()->descriptions())->toBe(['A' => 'shared', 'C' => 'alone']);
});

it('keeps keys the document does not list unassigned and rejects a section named Unassigned', function (): void {
    $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([
        ['op' => 'layout', 'document' => ['version' => 1, 'sections' => [['name' => 'S', 'items' => [['key' => 'A']]]]]],
    ]));

    expect(file_get_contents($this->dir.'/production.env'))->toBe("B=2\n")
        ->and($this->vault->structure()->unassigned())->toBe(['B'])
        ->and(fn () => ($this->changes)([['op' => 'layout', 'document' => ['version' => 1, 'sections' => [['name' => 'Unassigned', 'items' => []]]]]]))->toThrow(VaultException::class, 'reserved');
});

/** The emSzmal example as a structure document (fictional values live in the layer files). */
function headingDocument(): array
{
    return ['version' => 1, 'sections' => [['name' => 'Integrations', 'items' => [
        ['group' => 'emSzmal API', 'items' => [
            ['key' => 'EMSZMAL_API_ID'], ['key' => 'EMSZMAL_API_KEY'],
            ['heading' => 'Dane logowania do banku', 'note' => 'Login of the **bank**'],
            ['key' => 'EMSZMAL_BANK_PROVIDER_ID'], ['key' => 'EMSZMAL_BANK_LOGIN'], ['key' => 'EMSZMAL_BANK_PASSWORD'], ['key' => 'EMSZMAL_BANK_LOGIN2'], ['key' => 'EMSZMAL_BANK_PASSWORD2'],
            ['separator' => true],
            ['heading' => 'Numery Kont Bankowych'],
            ['key' => 'EMSZMAL_MAIN_ACCOUNT'], ['key' => 'EMSZMAL_ADDITIONAL_ACCOUNT'],
        ]],
    ]]]];
}

it('writes headings and separators into every layer by the rule: a heading needs a key of its run in the layer', function (): void {
    $keys = array_values(array_filter(array_column(array_merge(...array_column(headingDocument()['sections'][0]['items'], 'items')), 'key')));
    file_put_contents($this->dir.'/default.env', implode('', array_map(static fn (string $key): string => $key."=1\n", $keys)));
    file_put_contents($this->dir.'/production.env', "EMSZMAL_MAIN_ACCOUNT=9\nEMSZMAL_BANK_LOGIN=x\n");
    $tags = fn (): array => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

    $this->plan->save($tags(), ($this->changes)([['op' => 'layout', 'document' => headingDocument()]]));
    $default = (string) file_get_contents($this->dir.'/default.env');
    $production = (string) file_get_contents($this->dir.'/production.env');
    $rule = str_repeat('#', 60);
    $head = fn (string $title): string => (new StructureWriter)->heading($title)."\n";

    expect($default)->toContain("EMSZMAL_API_KEY=1\n\n".$head('Dane logowania do banku')."# Login of the **bank**\n\nEMSZMAL_BANK_PROVIDER_ID=1\n")
        ->and($default)->toContain("EMSZMAL_BANK_PASSWORD2=1\n\n".$rule."\n\n".$head('Numery Kont Bankowych')."EMSZMAL_MAIN_ACCOUNT=1\n")
        ->and($production)->toContain("\n".$head('Dane logowania do banku')."# Login of the **bank**\n\nEMSZMAL_BANK_LOGIN=x\n")
        ->and($production)->toContain("EMSZMAL_BANK_LOGIN=x\n\n".$head('Numery Kont Bankowych')."EMSZMAL_MAIN_ACCOUNT=9\n") // its separator has no key of its own run: the heading comes next to it
        ->and($this->vault->structure()->drift())->toBe([])
        ->and($this->vault->structure()->document())->toBe(headingDocument());

    expect($this->plan->save($tags(), ($this->changes)([['op' => 'layout', 'document' => headingDocument()]]))->saved)->toBe([]);

    $rows = VaultMatrix::build($this->vault)->rows();
    $headings = array_column(array_map(static fn ($row): array => ['name' => $row->name, 'heading' => $row->heading], $rows), 'heading', 'name');

    expect($headings)->toBe([
        'EMSZMAL_API_ID' => null, 'EMSZMAL_API_KEY' => null,
        'EMSZMAL_BANK_PROVIDER_ID' => 'Dane logowania do banku', 'EMSZMAL_BANK_LOGIN' => 'Dane logowania do banku', 'EMSZMAL_BANK_PASSWORD' => 'Dane logowania do banku',
        'EMSZMAL_BANK_LOGIN2' => 'Dane logowania do banku', 'EMSZMAL_BANK_PASSWORD2' => 'Dane logowania do banku',
        'EMSZMAL_MAIN_ACCOUNT' => 'Numery Kont Bankowych', 'EMSZMAL_ADDITIONAL_ACCOUNT' => 'Numery Kont Bankowych',
    ]);
});

it('writes the heading with its note when a new key lands in a layer that lacks the heading', function (): void {
    $head = fn (string $title): string => (new StructureWriter)->heading($title)."\n";
    $keys = array_values(array_filter(array_column(array_merge(...array_column(headingDocument()['sections'][0]['items'], 'items')), 'key')));
    file_put_contents($this->dir.'/default.env', implode('', array_map(static fn (string $key): string => $key."=1\n", $keys)));
    file_put_contents($this->dir.'/production.env', "EMSZMAL_API_ID=9\n");
    $tags = fn (): array => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $this->plan->save($tags(), ($this->changes)([['op' => 'layout', 'document' => headingDocument()]]));

    $this->plan->save($tags(), ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'EMSZMAL_BANK_LOGIN', 'value' => 'me']]));
    $after = (string) file_get_contents($this->dir.'/production.env');

    expect($after)->toContain("EMSZMAL_API_ID=9\n\n".$head('Dane logowania do banku')."# Login of the **bank**\n\nEMSZMAL_BANK_LOGIN=me\n")
        ->and($this->vault->structure()->drift())->toBe([]);

    // a second key of the same run goes after the first one, under the heading that exists now
    $this->plan->save($tags(), ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'EMSZMAL_BANK_PROVIDER_ID', 'value' => 'p']]));
    $again = (string) file_get_contents($this->dir.'/production.env');

    expect($again)->toContain("# Login of the **bank**\n\nEMSZMAL_BANK_PROVIDER_ID=p\nEMSZMAL_BANK_LOGIN=me\n")
        ->and(substr_count($again, 'Dane logowania'))->toBe(1);

    // a key of the next run: its heading comes after the keys that are there
    $this->plan->save($tags(), ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'EMSZMAL_MAIN_ACCOUNT', 'value' => 'acc']]));
    $last = (string) file_get_contents($this->dir.'/production.env');

    expect($last)->toContain("EMSZMAL_BANK_LOGIN=me\n\n".$head('Numery Kont Bankowych')."EMSZMAL_MAIN_ACCOUNT=acc\n")
        ->and($this->vault->structure()->drift())->toBe([])
        ->and(substr_count($last, '## Dane') + substr_count($last, '## Numery'))->toBe(2);
});

it('creates the group and then the heading for a new key in a layer without them', function (): void {
    $head = fn (string $title): string => (new StructureWriter)->heading($title)."\n";
    $keys = array_values(array_filter(array_column(array_merge(...array_column(headingDocument()['sections'][0]['items'], 'items')), 'key')));
    file_put_contents($this->dir.'/default.env', implode('', array_map(static fn (string $key): string => $key."=1\n", $keys)));
    file_put_contents($this->dir.'/production.env', "OTHER=1\n");
    $tags = fn (): array => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $this->plan->save($tags(), ($this->changes)([['op' => 'layout', 'document' => headingDocument()]]));
    file_put_contents($this->dir.'/production.env', "OTHER=1\n");

    $this->plan->save($tags(), ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'EMSZMAL_ADDITIONAL_ACCOUNT', 'value' => 'acc']]));
    $after = (string) file_get_contents($this->dir.'/production.env');

    expect($after)->toContain('emSzmal API ')
        ->and($after)->toContain("\n".$head('Numery Kont Bankowych')."EMSZMAL_ADDITIONAL_ACCOUNT=acc\n")
        ->and($after)->not->toContain('Dane logowania')
        ->and($this->vault->structure()->drift())->toBe([]);
});

it('replaces the placeholder of default.env with a value set there, in place, keeping the description', function (): void {
    file_put_contents($this->dir.'/default.env', "# The b\n# B=\nA=1\n");
    file_put_contents($this->dir.'/production.env', "B=2\n");

    $this->plan->save(['default.env' => ($this->etag)('default.env')], ($this->changes)([['op' => 'set', 'column' => 'default', 'name' => 'B', 'value' => '5']]));

    expect(file_get_contents($this->dir.'/default.env'))->toBe("# The b\nB=5\nA=1\n");
});

it('turns the removed default definition of a key that stays defined elsewhere back into a placeholder, in place', function (): void {
    file_put_contents($this->dir.'/default.env', "# The a\nA=1\nZ=9\n");
    file_put_contents($this->dir.'/production.env', "A=2\n");

    $this->plan->save(['default.env' => ($this->etag)('default.env')], ($this->changes)([['op' => 'remove', 'column' => 'default', 'name' => 'A']]));

    expect(file_get_contents($this->dir.'/default.env'))->toBe("# The a\n# A=\nZ=9\n")
        ->and(VaultMatrix::build($this->vault)->cell('A', 'default')->state)->toBe(CellState::Missing);

    // defined nowhere else: the variable disappears with its description
    file_put_contents($this->dir.'/default.env', "# The z\nZ=9\nA=1\n");
    file_put_contents($this->dir.'/production.env', "B=2\n");
    $this->plan->save(['default.env' => ($this->etag)('default.env')], ($this->changes)([['op' => 'remove', 'column' => 'default', 'name' => 'Z']]));

    expect(file_get_contents($this->dir.'/default.env'))->toBe("A=1\n");
});

it('gives a new key whose first value goes to a layer its placeholder in default.env and needs the etag of that file', function (): void {
    file_put_contents($this->dir.'/default.env', "# == S ==\nA=1\n\n\n# == T ==\nD=1\n");
    file_put_contents($this->dir.'/production.env', "# == S ==\nA=2\n");
    $change = fn (array $extra = []): ChangeSet => ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3', 'after' => 'A'] + $extra]);

    expect(fn () => $this->plan->save(['production.env' => ($this->etag)('production.env')], $change()))->toThrow(VaultException::class, 'the etag of default.env is missing')
        ->and(fn () => $this->plan->save(['default.env' => str_repeat('0', 64), 'production.env' => ($this->etag)('production.env')], $change()))->toThrow(SaveConflict::class)
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("# == S ==\nA=2\n");

    $result = $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], $change());

    expect($result->saved)->toContain('default.env')->toContain('production.env')
        ->and(file_get_contents($this->dir.'/production.env'))->toBe("# == S ==\nA=2\nC=3\n")
        ->and(file_get_contents($this->dir.'/default.env'))->toBe("# == S ==\nA=1\n# C=\n\n\n# == T ==\nD=1\n");
});

it('does not touch default.env for a key it lists as a placeholder or defines, nor for a vault without one', function (): void {
    file_put_contents($this->dir.'/default.env', "# C=\nA=1\n");
    $result = $this->plan->save(['production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'C', 'value' => '3']]));

    expect($result->saved)->toBe(['production.env']);

    unlink($this->dir.'/default.env');
    $result = $this->plan->save(['production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'D', 'value' => '4']]));

    expect($result->saved)->toBe(['production.env'])
        ->and(is_file($this->dir.'/default.env'))->toBeFalse();
});

it('removes the placeholder of a key when its last definition goes, but not while another layer defines it', function (): void {
    file_put_contents($this->dir.'/default.env', "# The b\n# B=\nA=1\n");
    file_put_contents($this->dir.'/production.env', "B=2\n");
    file_put_contents($this->dir.'/staging.env', "B=3\n");
    $tags = fn (): array => ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env'), 'staging.env' => ($this->etag)('staging.env')];

    $this->plan->save($tags(), ($this->changes)([['op' => 'remove', 'column' => 'production', 'name' => 'B']]));

    expect(file_get_contents($this->dir.'/default.env'))->toBe("# The b\n# B=\nA=1\n");

    $this->plan->save($tags(), ($this->changes)([['op' => 'remove', 'column' => 'staging', 'name' => 'B']]));

    expect(file_get_contents($this->dir.'/default.env'))->toBe("A=1\n")
        ->and(array_column(VaultMatrix::build($this->vault)->toArray()['rows'], 'name'))->toBe(['A']);
});

it('removes the placeholder with a layout that still lists the key when the request removes its last definition', function (): void {
    file_put_contents($this->dir.'/default.env', "# == S ==\n# B=\nA=1\n");
    file_put_contents($this->dir.'/production.env', "# == S ==\nB=2\n");
    $document = ['version' => 1, 'sections' => [['name' => 'S', 'items' => [['key' => 'B'], ['key' => 'A']]]]];

    $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([
        ['op' => 'remove', 'column' => 'production', 'name' => 'B'],
        ['op' => 'layout', 'document' => $document],
    ]));

    expect(file_get_contents($this->dir.'/default.env'))->toBe(implode("\n", (new StructureWriter)->banner('S', true))."\nA=1\n");
});

it('removes a variable that only has a placeholder with a remove of its default cell', function (): void {
    file_put_contents($this->dir.'/default.env', "# B=\nA=1\n");
    file_put_contents($this->dir.'/production.env', "A=2\n");
    $matrix = VaultMatrix::build($this->vault);

    expect(array_column($matrix->toArray()['rows'], 'name'))->toBe(['B', 'A'])
        ->and($matrix->cell('B', 'default')->state)->toBe(CellState::Missing)
        ->and($matrix->cell('B', 'default')->commentedCandidate)->toBeFalse();

    $this->plan->save(['default.env' => ($this->etag)('default.env')], ($this->changes)([['op' => 'remove', 'column' => 'default', 'name' => 'B']]));

    expect(file_get_contents($this->dir.'/default.env'))->toBe("A=1\n");
});

it('keeps a plain remove-disabled when an active definition of the key remains in the same layer', function (): void {
    file_put_contents($this->dir.'/default.env', "A=1\n#~ A=old\nB=2\n");
    file_put_contents($this->dir.'/production.env', "A=3\n");
    $etags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];
    $changes = ($this->changes)([['op' => 'remove-disabled', 'column' => 'default', 'name' => 'A']]);

    $preview = $this->plan->preview($etags, $changes);

    expect(array_column($preview->files, 'file'))->toBe(['default.env']);

    $this->plan->save($etags, $changes);

    expect(file_get_contents($this->dir.'/default.env'))->toBe("A=1\nB=2\n");
});

it('does not create a heading for a new key when a separator lies between the heading and the key', function (): void {
    $writer = new StructureWriter;
    $rule = $writer->separator();
    file_put_contents($this->dir.'/default.env', "# == Mail ==\n\n".$writer->heading('Early')."\nA=1\n\n".$rule."\nB=2\n");
    file_put_contents($this->dir.'/production.env', '');
    $tags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

    $this->plan->save($tags, ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'B', 'value' => 'mine']]));
    $production = (string) file_get_contents($this->dir.'/production.env');

    expect($production)->toContain("B=mine\n")->not->toContain('Early');

    $this->plan->save(['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')], ($this->changes)([['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => 'mine']]));

    expect((string) file_get_contents($this->dir.'/production.env'))->toContain('Early')
        ->and($this->vault->structure()->drift())->toBe([]);
});

it('rewrites and checks an environment file that the same save creates', function (): void {
    $writer = new StructureWriter;
    file_put_contents($this->dir.'/default.env', "# == Mail ==\nA=1\n\n".$writer->separator()."\nB=2\n");
    unlink($this->dir.'/production.env');
    $tags = ['default.env' => ($this->etag)('default.env'), 'production.env' => null];
    $document = $this->vault->structure()->document();

    $this->plan->save($tags, ($this->changes)([
        ['op' => 'set', 'column' => 'production', 'name' => 'A', 'value' => 'a'],
        ['op' => 'set', 'column' => 'production', 'name' => 'B', 'value' => 'b'],
        ['op' => 'layout', 'document' => $document],
    ]));

    expect(file_get_contents($this->dir.'/production.env'))->toContain("A=a\n\n".$writer->separator()."\nB=b\n")
        ->and($this->vault->structure()->drift())->toBe([]);
});

it('does not read layers that are symbolic links when it decides about a placeholder', function (): void {
    $outside = sys_get_temp_dir().'/vault-sp-outside-'.bin2hex(random_bytes(4)).'.env';
    file_put_contents($outside, "A=9\n");
    symlink($outside, $this->dir.'/staging.env');
    file_put_contents($this->dir.'/default.env', "A=1\n");
    file_put_contents($this->dir.'/production.env', "A=2\n");
    $tags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env')];

    try {
        $this->plan->save($tags, ($this->changes)([
            ['op' => 'remove', 'column' => 'default', 'name' => 'A'],
            ['op' => 'remove', 'column' => 'production', 'name' => 'A'],
        ]));

        expect(file_get_contents($this->dir.'/default.env'))->not->toContain('A')
            ->and(file_get_contents($this->dir.'/production.env'))->not->toContain('A');
    } finally {
        unlink($this->dir.'/staging.env');
        unlink($outside);
    }
});

it('reports a conflict for a layer that was deleted after the editor opened', function (): void {
    file_put_contents($this->dir.'/default.env', "# == Mail ==\nA=1\n");
    file_put_contents($this->dir.'/staging.env', "# == Mail ==\nA=1\nONLY_STAGING=1\n");
    $tags = ['default.env' => ($this->etag)('default.env'), 'production.env' => ($this->etag)('production.env'), 'staging.env' => ($this->etag)('staging.env')];
    unlink($this->dir.'/staging.env');
    $changes = ($this->changes)([['op' => 'layout', 'document' => $this->vault->structure()->document()]]);

    foreach (['preview', 'save'] as $method) {
        try {
            $this->plan->{$method}($tags, $changes);
            $this->fail('expected a conflict');
        } catch (SaveConflict $e) {
            expect($e->files)->toBe(['staging.env']);
        }
    }

    expect(file_get_contents($this->dir.'/default.env'))->toBe("# == Mail ==\nA=1\n");
});
