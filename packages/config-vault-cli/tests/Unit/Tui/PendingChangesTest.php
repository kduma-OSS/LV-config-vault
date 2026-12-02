<?php

declare(strict_types=1);

use App\Editor\ChangeSet;
use App\Editor\SavePlan;
use App\Matrix\Matrix;
use App\Matrix\VaultMatrix;
use App\Tui\Navigation;
use App\Tui\PendingChanges;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Structure\StructureWriter;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;
use Tests\Tui\TuiVault;

/**
 * A vault with default.env, staging.env, staging.web.env and a missing production.env (only its key exists).
 *
 * default:     APP (section App), DB, 123
 * staging:     DB (override), SECRET (encrypted), MAIL_HOST (section Mail), an empty section "Empty"
 * staging.web: WEB
 */
function pendingVault(string $dir): Vault
{
    $pair = KeyPair::generate();
    $vault = new Vault($dir);
    file_put_contents($dir.'/staging.public.key', $pair->publicKey());
    file_put_contents($dir.'/production.public.key', $pair->publicKey());
    $secret = $vault->encrypt('staging', 'SECRET', 'hunter2');
    file_put_contents($dir.'/default.env', "# == App ==\nAPP=a\nDB=base\n123=x\n");
    file_put_contents($dir.'/staging.env', "DB=over\nSECRET=$secret\n# == Mail ==\nMAIL_HOST=smtp\n# == Empty ==\n");
    file_put_contents($dir.'/staging.web.env', "WEB=1\n");

    return $vault;
}

function pendingMatrix(string $dir): Matrix
{
    return VaultMatrix::build(new Vault($dir));
}

function setChange(string $column, string $name, string $value = 'v', string $mode = 'literal', ?string $section = null): array
{
    return ['op' => 'set', 'column' => $column, 'name' => $name, 'value' => $value, 'mode' => $mode] + ($section !== null ? ['section' => $section] : []);
}

function removeChange(string $column, string $name): array
{
    return ['op' => 'remove', 'column' => $column, 'name' => $name];
}

function commentChange(string $column, string $name, ?string $comment): array
{
    return ['op' => 'comment', 'column' => $column, 'name' => $name, 'comment' => $comment];
}

/**
 * A fresh vault, its matrix and an empty queue; the directory is removed by afterEach().
 *
 * @return array{0: string, 1: Matrix, 2: PendingChanges}
 */
function pendingFixture(): array
{
    $dir = sys_get_temp_dir().'/vault-pending-'.bin2hex(random_bytes(4));
    mkdir($dir);
    pendingVault($dir);
    $GLOBALS['pending_dirs'][] = $dir;

    return [$dir, pendingMatrix($dir), new PendingChanges];
}

afterEach(function (): void {
    foreach ($GLOBALS['pending_dirs'] ?? [] as $dir) {
        array_map(unlink(...), array_filter(glob($dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
        @rmdir($dir);
    }

    $GLOBALS['pending_dirs'] = [];
});

it('starts empty and appends changes at the end in order', function (): void {
    [$_, $_, $queue] = pendingFixture();
    expect($queue->isEmpty())->toBeTrue()->and($queue->count())->toBe(0)->and($queue->all())->toBe([]);

    $queue->enqueue(setChange('staging', 'A'));
    $queue->enqueue(removeChange('staging', 'DB'));
    $queue->enqueue(commentChange('staging', 'A', 'c'));

    expect($queue->isEmpty())->toBeFalse()
        ->and($queue->count())->toBe(3)
        ->and(array_column($queue->all(), 'op'))->toBe(['set', 'remove', 'comment']);
});

it('replaces a set by a later set of the same variable and moves it to the end', function (): void {
    [$_, $_, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'A', 'one'));
    $queue->enqueue(setChange('staging', 'B'));
    $queue->enqueue(setChange('staging', 'A', 'two'));

    expect(array_column($queue->all(), 'name'))->toBe(['B', 'A'])
        ->and($queue->pending('staging', 'A')['value'])->toBe('two')
        ->and(array_is_list($queue->all()))->toBeTrue();
});

it('replaces a set by a remove and a remove by a set of the same variable', function (): void {
    [$_, $_, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'DB', 'x'));
    $queue->enqueue(removeChange('staging', 'DB'));

    expect($queue->all())->toBe([removeChange('staging', 'DB')]);

    $queue->enqueue(setChange('staging', 'DB', 'y'));

    expect($queue->all())->toBe([setChange('staging', 'DB', 'y')]);
});

it('replaces a comment by a later comment of the same cell, also a removal of the comment', function (): void {
    [$_, $_, $queue] = pendingFixture();
    $queue->enqueue(commentChange('staging', 'DB', 'one'));
    $queue->enqueue(commentChange('staging', 'DB', null));

    expect($queue->all())->toBe([commentChange('staging', 'DB', null)])
        ->and($queue->pendingComment('staging', 'DB'))->toBe(commentChange('staging', 'DB', null));
});

it('drops the pending comment when the variable is queued for removal, but not a set', function (): void {
    [$_, $_, $queue] = pendingFixture();
    $queue->enqueue(commentChange('staging', 'MAIL_HOST', 'tell-nobody'));
    $queue->enqueue(setChange('staging', 'MAIL_HOST', 'h'));

    expect(array_column($queue->all(), 'op'))->toBe(['comment', 'set']);

    $queue->enqueue(removeChange('staging', 'MAIL_HOST'));

    expect($queue->all())->toBe([removeChange('staging', 'MAIL_HOST')])
        ->and(serialize($queue))->not->toContain('tell-nobody');
});

it('leaves changes of other cells and other kinds alone', function (): void {
    [$_, $_, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'DB'));
    $queue->enqueue(setChange('default', 'DB'));
    $queue->enqueue(setChange('staging', 'OTHER'));
    $queue->enqueue(commentChange('staging', 'DB', 'c'));
    $queue->enqueue(['op' => 'add-section', 'column' => 'staging', 'name' => 'DB']);
    $queue->enqueue(['op' => 'remove-section', 'column' => 'staging', 'name' => 'DB']);

    expect($queue->count())->toBe(6);

    $queue->enqueue(['op' => 'add-section', 'column' => 'staging', 'name' => 'DB']);

    expect($queue->count())->toBe(6)->and($queue->all()[5]['op'])->toBe('add-section');
});

it('does not hold on to the secret value of a replaced, undone or discarded change', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'S', 'secret-one', 'secret'));
    $queue->enqueue(setChange('staging', 'S', 'secret-two', 'secret'));

    expect(serialize($queue->all()))->not->toContain('secret-one')->toContain('secret-two');

    $queue->enqueue(removeChange('staging', 'S'));

    expect(serialize($queue))->not->toContain('secret-two');

    $queue->enqueue(setChange('staging', 'T', 'secret-three', 'secret'));
    $queue->undo($matrix, 'staging', 'T');

    expect(serialize($queue))->not->toContain('secret-three');

    $queue->enqueue(setChange('staging', 'U', 'secret-four', 'secret'));
    $queue->discard();

    expect($queue->all())->toBe([])->and($queue->isEmpty())->toBeTrue()->and(serialize($queue))->not->toContain('secret-four');
});

it('finds the pending set or remove of a cell, and only that', function (): void {
    [$_, $_, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'A'));
    $queue->enqueue(removeChange('staging', 'DB'));
    $queue->enqueue(commentChange('staging', 'APP', 'c'));

    expect($queue->pending('staging', 'A')['op'])->toBe('set')
        ->and($queue->pending('staging', 'DB')['op'])->toBe('remove')
        ->and($queue->pending('staging', 'APP'))->toBeNull()
        ->and($queue->pending('default', 'A'))->toBeNull()
        ->and($queue->pendingComment('staging', 'APP')['comment'])->toBe('c')
        ->and($queue->pendingComment('staging', 'A'))->toBeNull();
});

it('undoes a set or remove and a comment separately', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'DB', 'x'));
    $queue->enqueue(commentChange('staging', 'DB', 'c'));
    $queue->undoComment('staging', 'DB');

    expect(array_column($queue->all(), 'op'))->toBe(['set']);

    $queue->enqueue(commentChange('staging', 'DB', 'c'));
    $queue->undo($matrix, 'staging', 'DB');

    // DB is plain in staging: its comment stays
    expect(array_column($queue->all(), 'op'))->toBe(['comment']);

    $queue->undo($matrix, 'staging', 'NOPE');
    $queue->undoComment('staging', 'NOPE');

    expect($queue->count())->toBe(1);
});

it('drops the pending comment too when undoing a set on a cell the layer does not define', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    // APP is only in default: inherited in staging
    $queue->enqueue(setChange('staging', 'APP'));
    $queue->enqueue(commentChange('staging', 'APP', 'c'));
    $queue->enqueue(commentChange('staging', 'DB', 'keep'));
    $queue->dropAt(0, $matrix);

    expect($queue->all())->toBe([commentChange('staging', 'DB', 'keep')]);

    // a name that exists nowhere
    $queue->enqueue(setChange('staging', 'NEW'));
    $queue->enqueue(commentChange('staging', 'NEW', 'c'));
    $queue->undo($matrix, 'staging', 'NEW');

    expect($queue->all())->toBe([commentChange('staging', 'DB', 'keep')]);
});

it('keeps the pending comment when undoing a set on a plain or encrypted cell', function (): void {
    [$_, $matrix] = pendingFixture();

    foreach (['DB', 'SECRET'] as $name) {
        $other = new PendingChanges;
        $other->enqueue(setChange('staging', $name, 'x'));
        $other->enqueue(commentChange('staging', $name, 'c'));
        $other->dropAt(0, $matrix);

        expect($other->all())->toBe([commentChange('staging', $name, 'c')]);
    }
});

it('keeps the pending comment when undoing a remove', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(commentChange('staging', 'APP', 'c'));
    $queue->enqueue(removeChange('staging', 'APP'));

    // the remove replaced the pending comment; a comment queued after it is not tied to the remove
    $queue->enqueue(commentChange('staging', 'APP', 'again'));
    $queue->dropAt(0, $matrix);

    expect($queue->all())->toBe([commentChange('staging', 'APP', 'again')]);
});

it('ignores an index that is not in the queue', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'A'));
    $queue->dropAt(5, $matrix);

    expect($queue->count())->toBe(1);
});

it('walks the inheritance chain variant, env, default', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    expect($queue->inheritanceChain($matrix, 'default'))->toBe(['default'])
        ->and($queue->inheritanceChain($matrix, 'staging'))->toBe(['staging', 'default'])
        ->and($queue->inheritanceChain($matrix, 'staging.web'))->toBe(['staging.web', 'staging', 'default'])
        ->and($queue->inheritanceChain($matrix, 'unknown'))->toBe(['unknown']);
});

it('tells a missing variable from one defined somewhere in the chain', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    expect($queue->isMissing($matrix, 'WEB', 'default'))->toBeTrue()
        ->and($queue->isMissing($matrix, 'WEB', 'staging'))->toBeTrue()
        ->and($queue->isMissing($matrix, 'WEB', 'staging.web'))->toBeFalse()
        ->and($queue->isMissing($matrix, 'MAIL_HOST', 'staging'))->toBeFalse()
        ->and($queue->isMissing($matrix, 'MAIL_HOST', 'staging.web'))->toBeFalse()
        ->and($queue->isMissing($matrix, 'SECRET', 'staging.web'))->toBeFalse()
        ->and($queue->isMissing($matrix, 'MAIL_HOST', 'default'))->toBeTrue()
        ->and($queue->isMissing($matrix, 'APP', 'production'))->toBeFalse()
        ->and($queue->isMissing($matrix, 'NOPE', 'staging.web'))->toBeTrue();
});

it('counts a pending set as present at any layer of the chain', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(setChange('default', 'NOPE'));

    expect($queue->isMissing($matrix, 'NOPE', 'staging.web'))->toBeFalse();

    $other = new PendingChanges;
    $other->enqueue(setChange('staging', 'WEB'));

    expect($other->isMissing($matrix, 'WEB', 'staging'))->toBeFalse()
        ->and($other->isMissing($matrix, 'WEB', 'default'))->toBeTrue();
});

it('does not count a removed override as missing while an ancestor still defines it', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(removeChange('staging', 'DB'));

    // DB is defined in default as well
    expect($queue->isMissing($matrix, 'DB', 'staging'))->toBeFalse();

    // removing it from the layer that defines it too leaves nothing
    $queue->enqueue(removeChange('default', 'DB'));

    expect($queue->isMissing($matrix, 'DB', 'staging'))->toBeTrue()
        ->and($queue->isMissing($matrix, 'DB', 'default'))->toBeTrue();
});

it('continues past a pending remove only to the next layer, not back to the removed one', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(removeChange('staging', 'MAIL_HOST'));

    expect($queue->isMissing($matrix, 'MAIL_HOST', 'staging'))->toBeTrue()
        ->and($queue->isMissing($matrix, 'MAIL_HOST', 'staging.web'))->toBeTrue()
        ->and($queue->isMissing($matrix, 'MAIL_HOST', 'default'))->toBeTrue();
});

it('lists the names of the matrix, then those that only exist in the queue with their section', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'NEW', 'v', 'literal', 'Queue'));
    $queue->enqueue(setChange('staging', 'PLAIN'));
    $queue->enqueue(setChange('staging', 'DB', 'x', 'literal', 'Ignored'));
    $queue->enqueue(removeChange('staging', 'GONE'));

    $names = $queue->names($matrix);

    expect(array_map('strval', array_keys($names)))->toBe(['WEB', 'SECRET', 'MAIL_HOST', 'APP', 'DB', '123', 'NEW', 'PLAIN'])
        ->and($names['APP'])->toBe('App')
        ->and($names['MAIL_HOST'])->toBe('Mail')
        ->and($names['NEW'])->toBe('Queue')
        ->and($names['PLAIN'])->toBeNull()
        ->and($names['DB'])->toBe('App');
});

it('keeps all-digit variable names as strings once cast back', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(setChange('default', '456', 'y'));

    $names = array_map('strval', array_keys($queue->names($matrix)));

    expect($names)->toContain('123', '456')
        ->and($names)->each->toBeString()
        ->and($queue->isMissing($matrix, '123', 'default'))->toBeFalse()
        ->and($queue->isMissing($matrix, '456', 'staging'))->toBeFalse();

    $queue->enqueue(setChange('default', '123', 'z'));
    expect($queue->pending('default', '123')['value'])->toBe('z');
});

it('labels every operation without values or note text', function (): void {
    [$_, $_, $queue] = pendingFixture();
    expect($queue->label(setChange('staging', 'A', 'secret-value')))->toBe('Set A in staging')
        ->and($queue->label(setChange('staging', 'A', 'secret-value', 'secret')))->toBe('Set a secret A in staging')
        ->and($queue->label(removeChange('staging', 'A')))->toBe('Remove A from staging')
        ->and($queue->label(commentChange('staging', 'A', 'tell-nobody')))->toBe('Layer note on A in staging')
        ->and($queue->label(commentChange('staging', 'A', null)))->toBe('Remove the layer note on A in staging')
        ->and($queue->label(['op' => 'add-section', 'column' => 'staging', 'name' => 'Q']))->toBe('Add section Q in staging')
        ->and($queue->label(['op' => 'remove-section', 'column' => 'staging', 'name' => 'Q']))->toBe('Remove section Q from staging')
        ->and($queue->label(['op' => 'other', 'column' => 'staging', 'name' => 'Q']))->toBe('other');
});

it('collects the etags of the touched columns only', function (): void {
    [$dir, $matrix, $queue] = pendingFixture();
    expect($queue->etags($matrix))->toBe([]);

    $queue->enqueue(setChange('staging', 'A'));
    $queue->enqueue(removeChange('staging', 'DB'));
    $queue->enqueue(setChange('production', 'A'));

    $etags = $queue->etags($matrix);

    expect($etags)->toBe([
        'staging.env' => hash('sha256', (string) file_get_contents($dir.'/staging.env')),
        'production.env' => null,
        'default.env' => hash('sha256', (string) file_get_contents($dir.'/default.env')), // a set may add a placeholder there
    ]);
});

it('refuses etags for a column the matrix does not have', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $queue->enqueue(setChange('nowhere', 'A'));

    $queue->etags($matrix);
})->throws(VaultException::class, 'unknown column');

it('works against a replaced matrix', function (): void {
    [$dir, $matrix, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'DB', 'x'));
    $before = $queue->etags($matrix);

    file_put_contents($dir.'/staging.env', "DB=changed\n");
    $fresh = pendingMatrix($dir);

    expect($queue->etags($fresh))->not->toBe($before)
        ->and($queue->isMissing($fresh, 'SECRET', 'staging'))->toBeTrue();
});

it('offers the sections of the column, adjusted by the queue for that column only', function (): void {
    [$_, $matrix, $queue] = pendingFixture();
    $columns = [];

    foreach ($matrix->columns() as $column) {
        $columns[$column->id] = $column;
    }

    expect($queue->sectionsFor($columns['staging']))->toBe(['Mail', 'Empty'])
        ->and($queue->sectionsFor($columns['default']))->toBe(['App']);

    $queue->enqueue(['op' => 'add-section', 'column' => 'staging', 'name' => 'Queue']);
    $queue->enqueue(setChange('staging', 'X', 'v', 'literal', 'Fresh'));
    $queue->enqueue(setChange('staging', 'Y', 'v', 'literal', 'Mail'));
    $queue->enqueue(setChange('staging', 'Z'));
    $queue->enqueue(['op' => 'remove-section', 'column' => 'staging', 'name' => 'Empty']);
    $queue->enqueue(setChange('default', 'W', 'v', 'literal', 'Other'));

    expect($queue->sectionsFor($columns['staging']))->toBe(['Mail', 'Queue', 'Fresh'])
        ->and($queue->sectionsFor($columns['default']))->toBe(['App', 'Other'])
        ->and($queue->sectionsFor($columns['staging.web']))->toBe([]);
});

it('yields a queue the change set accepts', function (): void {
    [$dir, $_, $queue] = pendingFixture();
    $queue->enqueue(setChange('staging', 'PLAIN', 'v', 'literal', 'Mail'));
    $queue->enqueue(setChange('staging', 'TOKEN', 'secret-value', 'secret'));
    $queue->enqueue(setChange('default', 'EXPR', '${APP}/x', 'expression'));
    $queue->enqueue(removeChange('staging', 'DB'));
    $queue->enqueue(commentChange('staging', 'MAIL_HOST', 'about it'));
    $queue->enqueue(commentChange('default', 'APP', null));
    $queue->enqueue(['op' => 'add-section', 'column' => 'staging', 'name' => 'Queue']);
    $queue->enqueue(['op' => 'remove-section', 'column' => 'staging', 'name' => 'Empty']);

    $set = ChangeSet::parse($queue->all(), new Vault($dir));

    expect($set)->toHaveCount(8)
        ->and(array_map(static fn ($c): string => $c->op, $set->all()))->toBe(['set', 'set', 'set', 'remove', 'comment', 'comment', 'add-section', 'remove-section']);
});

it('replays independent edits and drops a description changed by another editor', function (): void {
    [$dir] = pendingFixture();
    $files = ['default.env' => "# == Storage ==\n# Old\nFIRST=one\nSECOND=two\n", 'staging.env' => "# == Storage ==\n# Old\nFIRST=1\n"];
    $write = static function (string $description) use ($dir, $files): void {
        foreach ($files as $file => $content) {
            file_put_contents($dir.'/'.$file, str_replace('Old', $description, $content));
        }
    };
    $write('Old');
    unlink($dir.'/staging.web.env');
    $matrix = TuiVault::matrix($dir);
    $queue = new PendingChanges;
    $queue->enqueue(['op' => 'layout-description', 'name' => 'FIRST', 'text' => 'Mine', 'expected' => 'Old']);
    $queue->enqueue(['op' => 'layout-description', 'name' => 'SECOND', 'text' => 'Another edit', 'expected' => null]);
    $etags = $queue->etags($matrix);

    // the structure is written into every layer: every layer file needs its etag
    expect($etags)->toBe($matrix->layout()['etags'])
        ->and(array_keys($etags))->toBe(['default.env', 'production.env', 'staging.env'])
        ->and($etags)->not->toHaveKey('layout.json');

    $write('Theirs');
    $reloaded = TuiVault::matrix($dir);
    expect($queue->pruneLayout($reloaded))->toBe(['layout-description (This field changed on disk.)'])
        ->and($queue->positions($reloaded)['FIRST']['description'])->toBe('Theirs')
        ->and($queue->positions($reloaded)['SECOND']['description'])->toBe('Another edit');
});

it('carries notes and multi-line descriptions through an edit and sends every layer etag with the structure', function (): void {
    [$dir] = pendingFixture();
    file_put_contents($dir.'/default.env', "# == Storage ==\n# Where **files** go\n\n# One\n# Two\nFIRST=1\n\n# -- FTP --\n# Import\n\nSECOND=2\n");
    file_put_contents($dir.'/staging.env', '');
    unlink($dir.'/staging.web.env');
    $matrix = TuiVault::matrix($dir);
    $queue = new PendingChanges;
    $queue->enqueue(['op' => 'layout-add', 'id' => 'new:1', 'text' => 'Mail', 'parent' => '', 'label' => 'Add']);
    $queue->enqueue(setChange('staging', 'NEWKEY'));
    $payload = $queue->payload($matrix);
    $layout = array_values(array_filter($payload, static fn (array $c): bool => $c['op'] === 'layout'))[0]['document'];

    expect(array_column($layout['sections'], 'name'))->toBe(['Storage', 'Mail'])
        ->and($layout['sections'][0]['note'])->toBe('Where **files** go')
        ->and($layout['sections'][0]['items'][0])->toBe(['key' => 'FIRST', 'description' => "One\nTwo"])
        ->and($layout['sections'][0]['items'][1]['note'])->toBe('Import')
        ->and($queue->etags($matrix))->toBe($matrix->layout()['etags']);
});

it('anchors a later addition to a pending definition and skips a pending removal', function (): void {
    [$dir, , $queue] = pendingFixture();
    file_put_contents($dir.'/default.env', "BASE=one\nGONE=two\n");
    $matrix = TuiVault::matrix($dir);
    $queue->enqueue(setChange('default', 'FIRST', 'one'));
    $queue->enqueue(setChange('default', 'SECOND', 'two'));
    $queue->enqueue(removeChange('default', 'GONE'));

    expect(array_column($queue->payload($matrix), 'after', 'name'))->toBe(['FIRST' => 'BASE', 'SECOND' => 'FIRST']);
});

it('keeps headings and separators in the payload when a variable is moved, and the saved layers keep them', function (): void {
    [$dir] = pendingFixture();
    $rule = str_repeat('#', 60);
    $heading = fn (string $title): string => (new StructureWriter)->heading($title)."\n";
    file_put_contents($dir.'/default.env', "# == Mail ==\nA=1\n\n".$heading('Login')."B=2\nC=3\n\n".$rule."\nD=4\n# == App ==\nE=5\n");
    file_put_contents($dir.'/staging.env', "# == Mail ==\n".$heading('Login')."B=2\n");
    unlink($dir.'/staging.web.env');
    $matrix = TuiVault::matrix($dir);
    $queue = new PendingChanges;
    $queue->enqueue(['op' => 'layout-move', 'name' => 'C', 'id' => 'section:App', 'parent' => '', 'text' => '', 'before' => null, 'label' => 'Move C']);
    $payload = $queue->payload($matrix);
    $document = end($payload)['document'];

    expect($document['sections'][0]['items'])->toBe([['key' => 'A'], ['heading' => 'Login'], ['key' => 'B'], ['separator' => true], ['key' => 'D']])
        ->and($document['sections'][1]['items'])->toBe([['key' => 'E'], ['key' => 'C']]);

    $vault = new Vault($dir);
    $etags = $matrix->layout()['etags'];
    (new SavePlan($vault))->save($etags, ChangeSet::parse($payload, $vault));

    expect(file_get_contents($dir.'/default.env'))->toContain("A=1\n\n".$heading('Login')."B=2\n\n".$rule."\nD=4\n")
        ->and(file_get_contents($dir.'/staging.env'))->toContain($heading('Login')."B=2\n")
        ->and($vault->structure()->drift())->toBe([])
        ->and($vault->structure()->document()['sections'][0]['items'])->toBe($document['sections'][0]['items']);
});

it('lists headings and separators as rows without a cursor stop, in front of the first variable of their run', function (): void {
    $dir = TuiVault::make(['default.env' => "# == Mail ==\nA=1\n\n".(new StructureWriter)->heading('Login')."\nB=2\n\n".str_repeat('#', 60)."\nC=3\n"]);
    $matrix = TuiVault::matrix($dir);
    $navigation = new Navigation;
    $rows = $navigation->rows($matrix, new PendingChanges);

    expect(array_map(static fn (array $row): string => ($row['header'] ? (isset($row['heading']) ? '·' : (isset($row['separator']) ? '-' : '§')) : '').$row['name'], $rows))->toBe(['§Mail', 'A', '·Login', 'B', '-', 'C'])
        ->and($navigation->names($matrix, new PendingChanges))->toBe(['A', 'B', 'C']);
});
