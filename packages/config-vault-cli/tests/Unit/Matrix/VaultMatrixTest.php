<?php

declare(strict_types=1);

use App\Matrix\CellState;
use App\Matrix\VaultMatrix;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\Structure\StructureWriter;
use KDuma\ConfigVault\Vault;
use KDuma\ConfigVault\VaultException;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/vault-matrix-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
    $this->pair = KeyPair::generate();
    $this->write = fn (string $file, string $content) => file_put_contents($this->dir.'/'.$file, $content);
    $this->vault = new Vault($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], is_file(...)));
    @rmdir($this->dir);
});

it('lists columns and shows unassigned rows before the sections of the structure', function (): void {
    ($this->write)('default.env', "# == Core ==\n# the name\nAPP=a\nZED=z\n");
    ($this->write)('production.env', "EXTRA=1\nAPP=b\n");
    ($this->write)('production.web.env', "WEB=1\nEXTRA=2\n");
    ($this->write)('production.app.env', "APPONLY=1\n");
    ($this->write)('staging.env', "STAGE=1\n");
    ($this->write)('staging.public.key', $this->pair->publicKey());
    ($this->write)('qa.public.key', $this->pair->publicKey());

    $matrix = VaultMatrix::build($this->vault);

    expect(array_map(static fn ($c): string => $c->id, $matrix->columns()))->toBe(['default', 'production', 'production.app', 'production.web', 'qa', 'staging'])
        ->and(array_map(static fn ($r): string => $r->name, $matrix->rows()))->toBe(['STAGE', 'WEB', 'APPONLY', 'EXTRA', 'APP', 'ZED'])
        ->and($matrix->rows()[4]->section)->toBe('Core')
        ->and($matrix->rows()[4]->description)->toBe('the name')
        ->and($matrix->rows()[0]->section)->toBeNull()
        ->and($matrix->sections())->toBe([null, 'Core']);

    $qa = $matrix->columns()[4];

    expect($qa->exists)->toBeFalse()
        ->and($qa->etag)->toBeNull()
        ->and($qa->editable)->toBeTrue()
        ->and($qa->file)->toBe('qa.env')
        ->and($matrix->columns()[1]->etag)->toBe(hash('sha256', "EXTRA=1\nAPP=b\n"))
        ->and($matrix->columns()[0]->env)->toBeNull()
        ->and($matrix->columns()[3]->variant)->toBe('web');
});

it('takes the section and the shared description from the structure of the layers', function (): void {
    ($this->write)('default.env', "A=1\n");
    ($this->write)('production.env', "# == Prod ==\n# about b\nB=1\nA=2\n");

    $rows = VaultMatrix::build($this->vault)->rows();

    expect($rows[0]->name)->toBe('A')
        ->and($rows[0]->section)->toBeNull()
        ->and($rows[1]->section)->toBe('Prod')
        ->and($rows[1]->description)->toBe('about b');
});

it('describes plain, encrypted, inherited and missing cells', function (): void {
    ($this->write)('production.public.key', $this->pair->publicKey());
    $secret = $this->vault->encrypt('production', 'SECRET', 'hunter2');
    ($this->write)('default.env', "BASE=base\nEXPR=\"\${BASE}/x\"\nOVER=d\n");
    ($this->write)('production.env', "SECRET=$secret\nOVER=p\n");
    ($this->write)('production.web.env', "SECRET=plain-now\n");
    ($this->write)('staging.env', "STAGE=1\n");

    $matrix = VaultMatrix::build($this->vault);

    $base = $matrix->cell('BASE', 'default');
    expect($base->state)->toBe(CellState::Plain)
        ->and($base->value)->toBe('base')
        ->and($base->fingerprint)->toBe(KeyPair::fingerprint('base'))
        ->and($base->expression)->toBeFalse()
        ->and($base->inheritedFrom)->toBeNull()
        ->and($matrix->cell('EXPR', 'default')->expression)->toBeTrue();

    $inheritedPlain = $matrix->cell('BASE', 'production.web');
    expect($inheritedPlain->state)->toBe(CellState::Inherited)
        ->and($inheritedPlain->inheritedFrom)->toBe('default')
        ->and($inheritedPlain->value)->toBe('base')
        ->and($inheritedPlain->fingerprint)->toBe(KeyPair::fingerprint('base'));

    $encrypted = $matrix->cell('SECRET', 'production');
    expect($encrypted->state)->toBe(CellState::Encrypted)
        ->and($encrypted->value)->toBeNull()
        ->and($encrypted->kid)->toBe(KeyPair::keyId($this->pair->publicKey()))
        ->and($encrypted->fingerprint)->toBe(KeyPair::fingerprint('hunter2'))
        ->and($matrix->cell('SECRET', 'production.web')->state)->toBe(CellState::Plain)
        ->and($matrix->cell('SECRET', 'staging')->state)->toBe(CellState::Missing)
        ->and($matrix->cell('SECRET', 'default')->state)->toBe(CellState::Missing);

    // variant -> env -> default
    expect($matrix->cell('OVER', 'production')->state)->toBe(CellState::Plain)
        ->and($matrix->cell('OVER', 'production.web')->inheritedFrom)->toBe('production')
        ->and($matrix->cell('OVER', 'production.web')->value)->toBe('p')
        ->and($matrix->cell('OVER', 'staging')->inheritedFrom)->toBe('default')
        ->and($matrix->cell('OVER', 'staging')->value)->toBe('d');

    $row = $matrix->cell('STAGE', 'staging');
    expect($row->state)->toBe(CellState::Plain)
        ->and($matrix->cell('STAGE', 'production')->state)->toBe(CellState::Missing);
});

it('exposes kid and fingerprint but no value for a cell inherited from an encrypted one', function (): void {
    ($this->write)('production.public.key', $this->pair->publicKey());
    ($this->write)('production.env', 'SECRET='.$this->vault->encrypt('production', 'SECRET', 'hunter2')."\n");
    ($this->write)('production.web.env', "OTHER=1\n");

    $cell = VaultMatrix::build($this->vault)->cell('SECRET', 'production.web');

    expect($cell->state)->toBe(CellState::Inherited)
        ->and($cell->inheritedFrom)->toBe('production')
        ->and($cell->value)->toBeNull()
        ->and($cell->kid)->not->toBeNull()
        ->and($cell->fingerprint)->toBe(KeyPair::fingerprint('hunter2'));
});

it('uses the last duplicate of a file', function (): void {
    ($this->write)('production.env', "A=1\nA=2\n");

    $matrix = VaultMatrix::build($this->vault);

    expect($matrix->cell('A', 'production')->value)->toBe('2')
        ->and($matrix->rows())->toHaveCount(1);
});

it('marks a layer that cannot be read as not editable and gives it no values', function (): void {
    ($this->write)('default.env', "A=1\n");
    ($this->write)('production.env', "B=this is invalid\n");
    ($this->write)('staging.env', 'X='.KeyPair::seal('staging', 'X', 'v', $this->pair->publicKey())."\n");
    ($this->write)('qa.env', "X=vault:v1:broken\n");

    $matrix = VaultMatrix::build($this->vault);
    $columns = array_column(array_map(static fn ($c): array => $c->toArray(), $matrix->columns()), null, 'id');

    expect($columns['production']['editable'])->toBeFalse()
        ->and($columns['production']['reason'])->toContain('production.env')
        ->and($columns['qa']['editable'])->toBeFalse()
        ->and($columns['staging']['editable'])->toBeTrue()
        ->and($columns['default']['editable'])->toBeTrue()
        ->and(array_map(static fn ($r): string => $r->name, $matrix->rows()))->toBe(['X', 'A'])
        ->and($matrix->cell('A', 'production')->inheritedFrom)->toBe('default');
});

it('keeps the values of a multi-line layer but marks it not editable', function (): void {
    ($this->write)('production.env', "A=\"one\ntwo\"\nB=2\n");

    $matrix = VaultMatrix::build($this->vault);

    expect($matrix->columns()[1]->editable)->toBeFalse()
        ->and($matrix->columns()[1]->reason)->toContain('several lines')
        ->and($matrix->cell('A', 'production')->value)->toBe("one\ntwo")
        ->and($matrix->cell('B', 'production')->value)->toBe('2');
});

it('never puts the plaintext of an encrypted value into the model', function (): void {
    ($this->write)('production.public.key', $this->pair->publicKey());
    ($this->write)('production.env', 'SECRET='.$this->vault->encrypt('production', 'SECRET', 'sup3r-s3cret-value')."\nPLAIN=visible\n");
    ($this->write)('production.web.env', "X=1\n");

    $json = json_encode(VaultMatrix::build($this->vault)->toArray(), JSON_THROW_ON_ERROR);

    expect($json)->not->toContain('sup3r-s3cret-value')
        ->and($json)->toContain('visible')
        ->and($json)->toContain('"inheritedFrom":"production"');
});

it('throws for an unknown cell', function (): void {
    ($this->write)('production.env', "A=1\n");

    expect(fn () => VaultMatrix::build($this->vault)->cell('NOPE', 'production'))->toThrow(VaultException::class);
});

it('handles all-digit names (PHP int array keys)', function (): void {
    ($this->write)('production.env', "A=1\n123=5\n");

    $matrix = VaultMatrix::build($this->vault);
    $column = $matrix->columns()[1]->id;

    expect(array_map(static fn ($r): string => $r->name, $matrix->rows()))->toBe(['A', '123'])
        ->and($matrix->cell('123', $column)->state)->toBe(CellState::Plain)
        ->and($matrix->cell('123', $column)->value)->toBe('5')
        ->and(json_encode($matrix->toArray()))->toContain('"name":"123"');
});

it('exposes a value that is not valid UTF-8 as a binary cell without a value, also when inherited', function (): void {
    ($this->write)('default.env', "LATIN=caf\xE9\nOK=fine\n");
    ($this->write)('production.env', "OTHER=1\n");
    $matrix = VaultMatrix::build($this->vault);
    $own = $matrix->cell('LATIN', 'default');
    $inherited = $matrix->cell('LATIN', 'production');
    $json = json_encode($matrix->toArray(), JSON_THROW_ON_ERROR);

    expect($own->value)->toBeNull()
        ->and($own->binary)->toBeTrue()
        ->and($own->fingerprint)->toBe(KeyPair::fingerprint("caf\xE9"))
        ->and($inherited->binary)->toBeTrue()
        ->and($inherited->value)->toBeNull()
        ->and($inherited->inheritedFrom)->toBe('default')
        ->and($matrix->cell('OK', 'default')->binary)->toBeFalse()
        ->and($matrix->cell('OK', 'default')->value)->toBe('fine')
        ->and($json)->toContain('"binary":true');
});

it('exposes the sections of every column file, including empty ones', function (): void {
    ($this->write)('default.env', "# == Core ==\nAPP=a\n\n# == Empty ==\n");
    ($this->write)('production.env', "# == Other ==\n");
    ($this->write)('staging.public.key', $this->pair->publicKey());

    $columns = VaultMatrix::build($this->vault)->toArray()['columns'];
    $byId = array_column($columns, 'sections', 'id');

    expect($byId['default'])->toBe([['name' => 'Core', 'entries' => 1, 'keys' => ['APP']], ['name' => 'Empty', 'entries' => 0, 'keys' => []]])
        ->and($byId['production'])->toBe([['name' => 'Other', 'entries' => 0, 'keys' => []]])
        ->and($byId['staging'])->toBe([]);
});

it('carries the layer note of each layer per cell and the note of the source layer on an inherited cell', function (): void {
    ($this->write)('default.env', "# base text\nA=1\nB=2 # b default\nC=3\n");
    ($this->write)('production.env', "A=5 #prod text\nC=vault:v1:aaaaaaaa:bbbbbbbb:Zm9v\n");
    ($this->write)('production.web.env', "# web\n# text\nB=9\n");

    $matrix = VaultMatrix::build($this->vault);
    $note = static fn (string $name, string $column): ?string => $matrix->cell($name, $column)->comment;

    expect($note('A', 'default'))->toBeNull()
        ->and($note('A', 'production'))->toBe('prod text')
        ->and($note('A', 'production.web'))->toBe('prod text')
        ->and($matrix->cell('A', 'production.web')->inheritedFrom)->toBe('production')
        ->and($note('B', 'default'))->toBe('b default')
        ->and($note('B', 'production'))->toBe('b default')
        ->and($note('B', 'production.web'))->toBeNull()
        ->and($note('C', 'production'))->toBeNull()
        ->and($matrix->cell('A', 'production')->toArray()['comment'])->toBe('prod text');

    $rows = array_column(array_map(static fn ($row): array => [$row->name, $row->description], $matrix->rows()), 1, 0);

    expect($rows['A'])->toBe('base text')
        ->and($rows['B'])->toBe("web\ntext");
});

it('takes sections, subsections, notes, descriptions, drift and etags from the layer files', function (): void {
    ($this->write)('default.env', "# == Storage ==\n# About storage\n\n# Driver\nDRIVER=s3\n\n# -- FTP --\n# Host\nHOST=h\n");
    ($this->write)('production.env', "# == Storage ==\n# Driver\nDRIVER=file\nEXTRA=1\n");

    $matrix = VaultMatrix::build($this->vault);
    [$driver, $extra, $host] = $matrix->rows();
    $layout = $matrix->layout();

    expect($driver->section)->toBe('Storage')
        ->and($driver->subsection)->toBeNull()
        ->and($driver->description)->toBe('Driver')
        ->and($host->subsection)->toBe('FTP')
        ->and($host->description)->toBe('Host')
        ->and($extra->name)->toBe('EXTRA')
        ->and($layout['source'])->toBe('layers')
        ->and($layout['writable'])->toBeTrue()
        ->and($layout['reason'])->toBeNull()
        ->and($layout['document']['sections'][0]['note'])->toBe('About storage')
        ->and($layout['drift'])->toContain('note of "Storage" differs in production.env')
        ->and($layout['etags'])->toBe(['default.env' => hash('sha256', (string) file_get_contents($this->dir.'/default.env')), 'production.env' => hash('sha256', (string) file_get_contents($this->dir.'/production.env'))])
        ->and($layout)->not->toHaveKeys(['unassigned', 'stale', 'etag']);
});

it('lists every matrix file in the etags, null for the missing ones, and is read-only when a layer cannot be rewritten', function (): void {
    ($this->write)('default.env', "A=1\n");
    ($this->write)('production.env', "B=\"one\ntwo\"\n");
    ($this->write)('staging.public.key', $this->pair->publicKey());
    $layout = VaultMatrix::build($this->vault)->layout();

    expect($layout['writable'])->toBeFalse()
        ->and($layout['reason'])->toContain('production.env')
        ->and(array_keys($layout['etags']))->toBe(['default.env', 'production.env', 'staging.env'])
        ->and($layout['etags']['staging.env'])->toBeNull();
});

it('is read-only when a layer is a symbolic link', function (): void {
    $real = sys_get_temp_dir().'/vault-matrix-real-'.bin2hex(random_bytes(4));
    file_put_contents($real, "B=2\n");
    ($this->write)('default.env', "A=1\n");
    symlink($real, $this->dir.'/production.env');

    try {
        $layout = VaultMatrix::build($this->vault)->layout();
    } finally {
        unlink($this->dir.'/production.env');
        unlink($real);
    }

    expect($layout['writable'])->toBeFalse()
        ->and($layout['reason'])->toContain('production.env');
});

it('loads a legacy vault with banners and inline comments as layer notes and offers the agreeing ones as candidates', function (): void {
    $banner = static fn (string $title): string => str_repeat('#', 60)."\n".str_repeat('#', 60)."\n".'######################## '.$title." ###########################\n".str_repeat('#', 60)."\n".str_repeat('#', 60)."\n";
    ($this->write)('default.env', "APP_NAME=\"Demo\" #Application name\n\n\n\n".$banner('Logging')."LOG_CHANNEL=\"stack\" #Main log channel\nLOG_LEVEL=debug #Log level\n");
    ($this->write)('production.env', "\n\n".$banner('Logging')."LOG_CHANNEL=\"daily\" #Main log channel\nLOG_LEVEL=error #Production level\n");

    $matrix = VaultMatrix::build($this->vault);
    $rows = array_column(array_map(static fn ($row): array => [$row->name, $row], $matrix->rows()), 1, 0);
    $layout = $matrix->layout();

    expect($rows['APP_NAME']->section)->toBeNull()
        ->and($rows['APP_NAME']->description)->toBeNull()
        ->and($matrix->cell('APP_NAME', 'default')->comment)->toBe('Application name')
        ->and($rows['LOG_CHANNEL']->section)->toBe('Logging')
        ->and($rows['LOG_CHANNEL']->description)->toBeNull()
        ->and($matrix->cell('LOG_CHANNEL', 'production')->comment)->toBe('Main log channel')
        ->and($rows['LOG_LEVEL']->description)->toBeNull()
        ->and($matrix->cell('LOG_LEVEL', 'production')->comment)->toBe('Production level')
        ->and($matrix->cell('LOG_LEVEL', 'default')->comment)->toBe('Log level')
        ->and($layout['inlineCandidates'])->toBe(['APP_NAME' => 'Application name', 'LOG_CHANNEL' => 'Main log channel'])
        ->and(array_column($layout['document']['sections'], 'name'))->toBe(['Logging'])
        ->and($layout['drift'])->toBe([])
        ->and($layout['writable'])->toBeTrue();
});

it('offers ordinary commented assignments for conversion without counting them as definitions', function (): void {
    ($this->write)('default.env', "# OLD=value\n# CANDIDATE=example\n#~ PARKED=1\n");

    $matrix = VaultMatrix::build($this->vault);

    expect($matrix->columns()[0]->commentedCandidates)->toBe(['OLD', 'CANDIDATE'])
        ->and(array_column($matrix->rows(), 'name'))->toBe(['PARKED']);
});

it('gives every row the heading it is under: a separator ends the run of a heading, a subsection starts anew', function (): void {
    $rule = str_repeat('#', 60);
    $heading = fn (string $title): string => (new StructureWriter)->heading($title)."\n";
    ($this->write)('default.env', "# == Mail ==\nA=1\n\n".$heading('Login')."# Bank login\n\nB=2\nC=3\n\n".$rule."\nD=4\n\n".$heading('Other')."E=5\n# -- Smtp --\nF=6\n\n".$heading('Login')."G=7\n");

    $matrix = VaultMatrix::build($this->vault);
    $headings = [];

    foreach ($matrix->rows() as $row) {
        $headings[$row->name] = $row->heading;
    }

    expect($headings)->toBe(['A' => null, 'B' => 'Login', 'C' => 'Login', 'D' => null, 'E' => 'Other', 'F' => null, 'G' => 'Login'])
        ->and(array_column($matrix->toArray()['rows'], 'heading', 'name'))->toBe($headings)
        ->and($matrix->layout()['document']['sections'][0]['items'][1])->toBe(['heading' => 'Login', 'note' => 'Bank login'])
        ->and($matrix->layout()['writable'])->toBeTrue();
});

it('shows a placeholder of default.env as a missing cell, keeps its row, and never offers it as a candidate', function (): void {
    ($this->write)('default.env', "# == Core ==\n# the key\n# KEY=\n# OLD=5\nREAL=1\n");
    ($this->write)('production.env', "# == Core ==\nREAL=2\n");
    $matrix = VaultMatrix::build($this->vault);
    $default = $matrix->columns()[0];

    expect(array_column($matrix->toArray()['rows'], 'name'))->toBe(['KEY', 'REAL'])
        ->and($matrix->toArray()['rows'][0]['description'])->toBe('the key')
        ->and($matrix->toArray()['rows'][0]['disabledOnly'])->toBeFalse()
        ->and($matrix->cell('KEY', 'default')->state)->toBe(CellState::Missing)
        ->and($matrix->cell('KEY', 'production')->state)->toBe(CellState::Missing)
        ->and($matrix->cell('KEY', 'default')->commentedCandidate)->toBeFalse()
        ->and($default->commentedCandidates)->toBe(['OLD'])
        ->and($matrix->layout()['drift'])->toBe([]);
});

it('builds the rows, the layout and the parked definitions from the snapshot of a frozen vault, whatever happens on disk afterwards', function (): void {
    ($this->write)('default.env', "# == Core ==\n# the name\nAPP=a\n");
    ($this->write)('production.env', "# == Core ==\nAPP=b\n#~ PARKED=1\n");
    $frozen = $this->vault->frozen();
    $expected = VaultMatrix::build($frozen)->toArray();

    ($this->write)('default.env', "# == Other ==\n# changed\nAPP=changed\nNEW=1\n");
    ($this->write)('production.env', "# == Other ==\nAPP=changed\nPARKED=2\n");
    ($this->write)('staging.env', "# == Third ==\nAPP=x\n");

    expect(VaultMatrix::build($frozen)->toArray())->toBe($expected)
        ->and(VaultMatrix::build($this->vault)->toArray())->not->toBe($expected);
});
