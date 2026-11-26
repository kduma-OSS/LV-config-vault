<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\LaravelConfigVault\Tests\Integration\VaultTestTuiCommand;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;

require_once __DIR__.'/VaultCommandTestCase.php';
require_once __DIR__.'/VaultTestTuiCommand.php';

const TUI_SECRET = 'tui-existing-secret-7d41';

beforeEach(function (): void {
    vaultTestSetup();
    VaultTestTuiCommand::$tty = true;
    VaultTestTuiCommand::$beforeSave = null;
    VaultTestTuiCommand::$realPrompts = false;
    app(Kernel::class)->registerCommand(new VaultTestTuiCommand);
});
afterEach(function (): void {
    VaultTestTuiCommand::$beforeSave = null;
    vaultTestTeardown();
});

/** staging with keys, a plain value, a secret and a section; returns the key pair. */
function tuiSeed(): KeyPair
{
    $pair = vaultTestKeys('staging');
    $vault = app(Vault::class);
    file_put_contents(vaultTestDir().'/default.env', "# == App ==\nAPP_NAME=Vault\n");
    file_put_contents(vaultTestDir().'/staging.env', "# == Mail ==\nMAIL_HOST=smtp.example.com\nAPI_TOKEN=".$vault->encrypt('staging', 'API_TOKEN', TUI_SECRET)."\n");

    return $pair;
}

it('registers vault:tui', function (): void {
    expect(array_keys(Artisan::all()))->toContain('vault:tui');
});

it('refuses without a terminal', function (): void {
    tuiSeed();
    VaultTestTuiCommand::$tty = false;

    $this->artisan('vault:tui')->expectsOutputToContain('The terminal UI needs an interactive terminal (TTY).')->assertExitCode(1);
});

it('refuses without a vault', function (): void {
    $this->artisan('vault:tui')->expectsOutputToContain('No vault in')->assertFailed();
});

it('shows the matrix without any plaintext secret and quits', function (): void {
    tuiSeed();

    $this->artisan('vault:tui')
        ->expectsOutputToContain('APP_NAME')
        ->doesntExpectOutputToContain(TUI_SECRET)
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();
});

it('edits a plain value and saves it', function (): void {
    tuiSeed();

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('MAIL_HOST in staging', 'value')
        ->expectsQuestion('Value of MAIL_HOST in staging', 'smtp.changed.test')
        ->expectsQuestion('Action', 'review')
        ->expectsOutputToContain('+MAIL_HOST=smtp.changed.test')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsOutputToContain('Saved: staging.env')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toContain('MAIL_HOST=smtp.changed.test')->not->toContain('smtp.example.com');
});

it('sets a secret through a hidden prompt and never prints it', function (): void {
    $pair = tuiSeed();
    $typed = 'typed-secret-value-93ab';

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('MAIL_HOST in staging', 'secret')
        ->expectsQuestion('Secret for MAIL_HOST in staging', $typed)
        ->expectsQuestion('Action', 'review')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsQuestion('Action', 'quit')
        ->doesntExpectOutputToContain($typed)
        ->assertSuccessful();

    $raw = (new Vault(vaultTestDir()))->entries('staging', null)['MAIL_HOST']->rawValue;

    expect($raw)->toStartWith('vault:v1:')
        ->and($pair->open('staging', 'MAIL_HOST', $raw))->toBe($typed)
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->not->toContain($typed);
});

it('removes a variable from a layer', function (): void {
    tuiSeed();

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('MAIL_HOST in staging', 'remove')
        ->expectsQuestion('Action', 'review')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->not->toContain('MAIL_HOST')->toContain('API_TOKEN');
});

it('adds a variable in a new section', function (): void {
    tuiSeed();

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'add')
        ->expectsQuestion('Name of the new variable', 'CACHE_TTL')
        ->expectsQuestion('Section', 'new')
        ->expectsQuestion('Section name', 'Cache')
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('Kind of value', 'plain')
        ->expectsQuestion('Value of CACHE_TTL in staging', '60')
        ->expectsQuestion('Action', 'review')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toMatch('/# == Cache ==\nCACHE_TTL=60\n/');
});

it('keeps the pending changes and writes nothing when a file changed on disk', function (): void {
    tuiSeed();
    $before = file_get_contents(vaultTestDir().'/staging.env');
    VaultTestTuiCommand::$beforeSave = fn () => file_put_contents(vaultTestDir().'/staging.env', $before."OTHER=1\n");

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('MAIL_HOST in staging', 'value')
        ->expectsQuestion('Value of MAIL_HOST in staging', 'lost.example.com')
        ->expectsQuestion('Action', 'review')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsOutputToContain('Files changed on disk since they were read: staging.env')
        ->expectsQuestion('Action', 'quit')
        ->expectsConfirmation('Discard 1 pending change(s) and quit?', 'yes')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe($before."OTHER=1\n");
});

it('reveals exactly one value with --reveal', function (): void {
    tuiSeed();

    $this->artisan('vault:tui', ['--reveal' => true])
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'API_TOKEN', 'API', ['API_TOKEN'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('API_TOKEN in staging', 'reveal')
        ->expectsOutputToContain(TUI_SECRET)
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();
});

it('shows a revealed value exactly once with the real prompts', function (): void {
    tuiSeed();
    VaultTestTuiCommand::$realPrompts = true;

    Prompt::fake([
        Key::ENTER, // Edit a variable
        'A', 'P', 'I', Key::DOWN, Key::ENTER, // search API_TOKEN
        Key::DOWN, Key::ENTER, // column staging
        Key::DOWN, Key::DOWN, Key::DOWN, Key::ENTER, // reveal (value, secret, remove, reveal)
        Key::UP, Key::ENTER, // Quit
    ]);

    expect(Artisan::call('vault:tui', ['--reveal' => true]))->toBe(0)
        ->and(substr_count(Prompt::strippedContent(), TUI_SECRET))->toBe(1);
});

it('never prints a plaintext secret with the real prompts and no --reveal', function (): void {
    tuiSeed();
    VaultTestTuiCommand::$realPrompts = true;

    Prompt::fake([Key::UP, Key::ENTER]); // Quit

    expect(Artisan::call('vault:tui'))->toBe(0)
        ->and(Prompt::strippedContent())->toContain("\u{1F512} ", 'smtp.example.com', '§ Mail', 'APP_NAME', 'staging')->not->toContain(TUI_SECRET);
});

it('never resolves a private key without --reveal', function (): void {
    tuiSeed();
    app()->forgetInstance(KeyResolver::class);

    $this->artisan('vault:tui')->expectsQuestion('Action', 'quit')->assertSuccessful();

    expect(app()->resolved(KeyResolver::class))->toBeFalse();
});

it('has no reveal action without --reveal and prints no plaintext', function (): void {
    tuiSeed();

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'API_TOKEN', 'API', ['API_TOKEN'])
        ->expectsQuestion('Column', 'staging')
        ->expectsChoice('API_TOKEN in staging', 'back', [
            'value' => 'Set a plain value',
            'secret' => 'Replace the secret',
            'remove' => 'Remove from this layer',
            'back' => 'Back',
        ])
        ->expectsQuestion('Action', 'quit')
        ->doesntExpectOutputToContain(TUI_SECRET)
        ->assertSuccessful();
});

it('reveals an inherited secret in the column that defines it', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/staging.web.env', "OTHER=1\n");

    $this->artisan('vault:tui', ['--reveal' => true])
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'API_TOKEN', 'API', ['API_TOKEN'])
        ->expectsQuestion('Column', 'staging.web')
        ->expectsQuestion('API_TOKEN in staging.web', 'reveal')
        ->expectsOutputToContain(TUI_SECRET)
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();
});
