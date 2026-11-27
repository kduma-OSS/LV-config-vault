<?php

declare(strict_types=1);

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(fn () => vaultTestSetup());
afterEach(fn () => vaultTestTeardown());

it('sets, changes and removes a comment', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "A=1\nB=2\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'First'])->expectsOutputToContain('Comment on A set')->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1 # First\nB=2\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'Second'])->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1 # Second\nB=2\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A'])->expectsOutputToContain('Comment on A removed')->assertSuccessful();
    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1\nB=2\n");
});

it('removes the comment with an empty argument', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "# above\nA=1\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => ''])->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1\n");
});

it('fails for a key the layer does not define', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "A=1\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'B', 'comment' => 'x'])->assertFailed();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1\n");
});

it('fails for an unknown environment', function (): void {
    $this->artisan('vault:comment', ['env' => 'nope', 'key' => 'A', 'comment' => 'x'])->expectsOutputToContain('unknown environment "nope"')->assertFailed();
});

it('comments on the variant layer only', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "A=1\n");
    file_put_contents(vaultTestDir().'/staging.web.env', "A=2\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => 'web one', '--variant' => 'web'])->expectsOutputToContain('staging.web.env')->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.web.env'))->toBe("A=2 # web one\n")
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->toBe("A=1\n");
});

it('leaves an encrypted value untouched and needs no private key', function (): void {
    $pair = vaultTestKeys('staging', withSecretFile: false);
    $this->artisan('vault:set', ['env' => 'staging', 'key' => 'TOKEN', 'value' => 'hunter2'])->assertSuccessful();
    preg_match('/^TOKEN=(\S+)$/m', (string) file_get_contents(vaultTestDir().'/staging.env'), $before);

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'TOKEN', 'comment' => 'API token'])->assertSuccessful();

    $content = (string) file_get_contents(vaultTestDir().'/staging.env');
    expect($content)->toBe('TOKEN='.$before[1]." # API token\n");
});

it('rejects an invalid comment without echoing it', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "A=1\n");

    $this->artisan('vault:comment', ['env' => 'staging', 'key' => 'A', 'comment' => "bad \x01 leaked"])
        ->doesntExpectOutputToContain('leaked')
        ->assertFailed();
});
