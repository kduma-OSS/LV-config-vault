<?php

declare(strict_types=1);

require_once __DIR__.'/VaultCommandTestCase.php';

beforeEach(fn () => vaultTestSetup());
afterEach(fn () => vaultTestTeardown());

it('removes a key and keeps the rest of the file', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "# keep\n\nA=1\nB=2\n");

    $this->artisan('vault:remove', ['env' => 'staging', 'key' => 'A'])->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# keep\n\nB=2\n");
});

it('removes from a variant layer', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "B=2\n");
    file_put_contents(vaultTestDir().'/staging.web.env', "A=1\n");

    $this->artisan('vault:remove', ['env' => 'staging', 'key' => 'A', '--variant' => 'web'])->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.web.env'))->toBe('');
});

it('fails when the key or file does not exist', function (): void {
    $this->artisan('vault:remove', ['env' => 'staging', 'key' => 'A'])->assertFailed();

    file_put_contents(vaultTestDir().'/staging.env', "B=2\n");
    $this->artisan('vault:remove', ['env' => 'staging', 'key' => 'A'])->assertFailed();
});

it('refuses to remove a key inside a multi-line quoted value and leaves the file alone', function (): void {
    $original = "A=\"line1\nB=x\nline3\"\n";
    file_put_contents(vaultTestDir().'/staging.env', $original);

    $this->artisan('vault:remove', ['env' => 'staging', 'key' => 'B'])
        ->expectsOutputToContain('would change other entries')
        ->assertFailed();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe($original);
});

it('fails for an unknown environment', function (): void {
    $this->artisan('vault:remove', ['env' => 'nope', 'key' => 'A'])->expectsOutputToContain('unknown environment "nope"')->assertFailed();
});

it('removes the comment lines directly above the entry and keeps the others', function (): void {
    file_put_contents(vaultTestDir().'/staging.env', "# header\n\n# about A\n# more\nA=1 # inline\nB=2 # keep\n");

    $this->artisan('vault:remove', ['env' => 'staging', 'key' => 'A'])->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# header\n\nB=2 # keep\n");
});
