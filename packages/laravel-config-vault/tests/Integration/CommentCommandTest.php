<?php

declare(strict_types=1);

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(fn () => vaultTestSetup());
afterEach(fn () => vaultTestTeardown());

it('sets, changes and removes the shared description above the key', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "A=1\nB=2\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'First'])->expectsOutputToContain('Description of A set')->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# First\nA=1\nB=2\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => "Second\nline two"])->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# Second\n# line two\nA=1\nB=2\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A'])->expectsOutputToContain('Description of A removed')->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1\nB=2\n");
});

it('keeps the layer note and the other comments when the description changes', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "# OLD=1\n# old text\nA=1 # mine\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'New'])->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# OLD=1\n# New\nA=1 # mine\n");
});

it('removes the description with an empty argument', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "# above\nA=1\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => ''])->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1\n");
});

it('writes the description into every layer file that defines the key', function (): void {
    file_put_contents(vaultTestDir().'/default.env', "A=0\nB=0\n");
    file_put_contents(vaultTestDir().'/staging.env', "A=1\n");
    file_put_contents(vaultTestDir().'/staging.web.env', "# stale\nA=2 # web\n");
    file_put_contents(vaultTestDir().'/production.env', "A=3\nC=3\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'Shared', '--variant' => 'web'])->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/default.env'))->toBe("# Shared\nA=0\nB=0\n")
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# Shared\nA=1\n")
        ->and(file_get_contents(vaultTestDir().'/staging.web.env'))->toBe("# Shared\nA=2 # web\n")
        ->and(file_get_contents(vaultTestDir().'/production.env'))->toBe("# Shared\nA=3\nC=3\n");
});

it('fails for a key no layer of the environment defines', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "A=1\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'B', 'comment' => 'x'])->assertFailed();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1\n");
});

it('fails for an unknown environment', function (): void {
    $this->artisan('vault:comment', ['env' => 'nope', 'key' => 'A', 'comment' => 'x'])->expectsOutputToContain('unknown environment "nope"')->assertFailed();
});

it('refuses to change any file when a layer that defines the key cannot be edited', function (): void {
    file_put_contents(vaultTestDir().'/default.env', "A=0\n");
    file_put_contents(vaultTestDir().'/staging.env', "A=\"one\ntwo\"\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'x'])->assertFailed();

    expect(file_get_contents(vaultTestDir().'/default.env'))->toBe("A=0\n");
});

it('sets the note of one layer only with --layer and leaves the description alone', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "# shared\nA=1\n");
    file_put_contents(vaultTestDir().'/staging.web.env', "# shared\nA=2\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'web one', '--layer' => 'staging.web'])->expectsOutputToContain('Note on A set in staging.web.env')->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.web.env'))->toBe("# shared\nA=2 # web one\n")
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# shared\nA=1\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', '--layer' => 'staging.web'])->expectsOutputToContain('Note on A removed')->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/staging.web.env'))->toBe("# shared\nA=2\n");
});

it('refuses a multi-line note, an unknown layer and --layer with --variant', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "A=1\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => "a\nb", '--layer' => 'staging'])->expectsOutputToContain('single line')->assertFailed();
    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'x', '--layer' => 'staging.nope'])->assertFailed();
    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'x', '--layer' => 'a.b.c'])->assertFailed();
    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'x', '--layer' => 'staging', '--variant' => 'web'])->expectsOutputToContain('not both')->assertFailed();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1\n");
});

it('leaves an encrypted value untouched and needs no private key', function (): void {
    $pair = vaultTestKeys('staging', withSecretFile: false);
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'TOKEN', 'value' => 'hunter2'])->assertSuccessful();
    preg_match('/^TOKEN=(\S+)$/m', (string) file_get_contents(vaultTestDir().'/staging.env'), $before);

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'TOKEN', 'comment' => 'API token'])->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# API token\nTOKEN=".$before[1]."\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'TOKEN', 'comment' => 'rotated', '--layer' => 'staging'])->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# API token\nTOKEN=".$before[1]." # rotated\n");
});

it('rejects an invalid comment without echoing it', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "A=1\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => "bad \x01 leaked"])
        ->doesntExpectOutputToContain('leaked')
        ->assertFailed();
    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'KEY=leaked'])
        ->doesntExpectOutputToContain('leaked')
        ->assertFailed();
});
