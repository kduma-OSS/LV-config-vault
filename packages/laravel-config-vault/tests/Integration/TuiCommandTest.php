<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Env;
use KDuma\ConfigVault\KeyPair;
use KDuma\ConfigVault\KeyResolver;
use KDuma\ConfigVault\Vault;
use KDuma\LaravelConfigVault\Commands\TuiCommand;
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
    VaultTestTuiCommand::$closed = null;
    VaultTestTuiCommand::$realPrompts = false;
    app(Kernel::class)->registerCommand(new VaultTestTuiCommand);
});
afterEach(function (): void {
    VaultTestTuiCommand::$beforeSave = null;
    VaultTestTuiCommand::$closed = null;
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
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('Section', 'new')
        ->expectsQuestion('Section name', 'Cache')
        ->expectsQuestion('Kind of value', 'plain')
        ->expectsQuestion('Value of CACHE_TTL in staging', '60')
        ->expectsQuestion('Comment on CACHE_TTL in staging (optional)', 'Cache TTL')
        ->expectsQuestion('Action', 'review')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toMatch('/# == Cache ==\nCACHE_TTL=60 # Cache TTL\n/');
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

it('warns when a revealed value had control characters replaced', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/staging.env', 'API_TOKEN='.app(Vault::class)->encrypt('staging', 'API_TOKEN', "ab\x07c\x1bd")."\n");
    VaultTestTuiCommand::$realPrompts = true;

    Prompt::fake([
        Key::ENTER,
        'A', 'P', 'I', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER,
        Key::DOWN, Key::DOWN, Key::DOWN, Key::ENTER,
        Key::UP, Key::ENTER,
    ]);

    expect(Artisan::call('vault:tui', ['--reveal' => true]))->toBe(0)
        ->and(Prompt::strippedContent())->toContain('ab?c?d', '2 control character(s) are shown as ?; use export for the exact value.');
});

it('refuses to edit a non-UTF-8 value in its own layer and leaves the file alone', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/default.env', "LATIN=\"caf\xE9 ol\xE9\"\nAPP_NAME=Vault\n");
    $bytes = file_get_contents(vaultTestDir().'/default.env');

    [$plain] = tuiRun([
        Key::ENTER,
        'L', 'A', 'T', Key::DOWN, Key::ENTER,
        Key::ENTER, // column default
        Key::UP, Key::ENTER, // back at the menu: Quit (no pending change, so no confirmation)
    ]);

    expect($plain)->toContain('LATIN in default is not valid UTF-8; edit the file by hand.')
        ->not->toContain('Value of LATIN')->not->toContain('Change the plain value')
        ->and(file_get_contents(vaultTestDir().'/default.env'))->toBe($bytes);
});

it('labels a non-UTF-8 value in the table, also when inherited, and does not count it as missing', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/default.env', "LATIN=\"caf\xE9\"\nAPP_NAME=Vault\n");

    [$plain] = tuiRun([
        Key::DOWN, Key::DOWN, Key::DOWN, Key::DOWN, Key::ENTER, // Filter: missing in...
        Key::DOWN, Key::DOWN, Key::ENTER, // Missing in staging
        Key::UP, Key::ENTER,
    ]);

    expect($plain)->toContain('(not UTF-8)', "\u{2191} default (not UTF-8)");
    $afterFilter = substr($plain, (int) strrpos($plain, 'Show only variables that are'));
    expect($afterFilter)->not->toContain('LATIN');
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
            'comment' => 'Add a comment',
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

/** @return array{0: string, 1: string} the plain and the raw (escape sequences included) output of the real prompts */
function tuiRun(array $keys): array
{
    VaultTestTuiCommand::$realPrompts = true;
    Prompt::fake($keys);

    expect(Artisan::call('vault:tui'))->toBe(0);

    return [Prompt::strippedContent(), Prompt::content()];
}

it('does not hand an unsafe current value to the editable default', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/default.env', "EVIL=\"a\e[31mRED<error>x</error>b\"\nAPP_NAME=Vault\n");

    [$plain, $raw] = tuiRun([
        Key::ENTER, // Edit a variable
        'E', 'V', Key::DOWN, Key::ENTER, // search EVIL
        Key::ENTER, // column default
        Key::ENTER, // Set a plain value
        Key::ENTER, // text: the default must be empty
        Key::UP, Key::ENTER, // Quit
        'y', Key::ENTER, // discard the pending change
    ]);

    expect($raw)->not->toContain("\e[31m")
        ->and($plain)->toContain('Current value:', 'RED', '‹error›x‹/error›');
    expect(substr_count($plain, 'Value of EVIL in default'))->toBeGreaterThan(0);
});

it('does not interpret console tags in the current value', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/default.env', "TEAM=\"Ops <info>Team</info>\"\n");

    [$plain] = tuiRun([Key::ENTER, 'T', 'E', Key::DOWN, Key::ENTER, Key::ENTER, Key::ENTER, Key::ENTER, Key::UP, Key::ENTER, 'y', Key::ENTER]);

    expect($plain)->toContain('Ops ‹info›Team‹/info›')->not->toContain('Ops Team');
});

it('keeps the in-place default for a safe value', function (): void {
    tuiSeed();

    [$plain] = tuiRun([
        Key::ENTER,
        'M', 'A', 'I', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER, // staging
        Key::ENTER, // Set a plain value
        Key::ENTER, // accept the default as is
        Key::UP, Key::ENTER, 'y', Key::ENTER,
    ]);

    expect($plain)->toContain('smtp.example.com')->not->toContain('Current value:');
});

it('renders values and file names with tags and escapes safely in the table and the picker', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/default.env', "A=\"x\e[31mR<error>y</error>\u{9b}1m\u{202E}z\"\n");

    [$plain, $raw] = tuiRun([Key::UP, Key::ENTER]);

    expect($raw)->not->toContain("\e[31m")->not->toContain("\u{9b}")->not->toContain("\u{202E}")
        ->and($plain)->toContain('x [31mR‹error›y‹/error› 1m z');
});

it('tells "0" and "" apart from a missing value in the table and the column picker', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/default.env', "ZERO=0\nEMPTY=\n");

    $this->artisan('vault:tui')
        ->expectsOutputToContain('(empty)')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'ZERO', 'ZERO', ['ZERO'])
        ->expectsChoice('Column', 'default', ['default' => 'default: 0', 'staging' => 'staging: ↑ default'])
        ->expectsQuestion('ZERO in default', 'back')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'EMPTY', 'EMPTY', ['EMPTY'])
        ->expectsChoice('Column', 'default', ['default' => 'default: (empty)', 'staging' => 'staging: ↑ default'])
        ->expectsQuestion('EMPTY in default', 'back')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();
});

it('offers a queued add-section in "Add a variable" for the chosen column only', function (): void {
    tuiSeed();

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'sections')
        ->expectsQuestion('Sections', 'add')
        ->expectsQuestion('Layer file', 'staging')
        ->expectsQuestion('Section name', 'Queue')
        ->expectsQuestion('Action', 'add')
        ->expectsQuestion('Name of the new variable', 'JOB_TTL')
        ->expectsQuestion('Column', 'staging')
        ->expectsChoice('Section', 'none', ['none' => '(no section)', 'new' => 'New section...', 's0' => 'Mail', 's1' => 'Queue'])
        ->expectsQuestion('Kind of value', 'plain')
        ->expectsQuestion('Value of JOB_TTL in staging', '5')
        ->expectsQuestion('Comment on JOB_TTL in staging (optional)', '')
        ->expectsQuestion('Action', 'add')
        ->expectsQuestion('Name of the new variable', 'OTHER_TTL')
        ->expectsQuestion('Column', 'default')
        ->expectsChoice('Section', 'none', ['none' => '(no section)', 'new' => 'New section...', 's0' => 'App'])
        ->expectsQuestion('Value of OTHER_TTL in default', '5')
        ->expectsQuestion('Comment on OTHER_TTL in default (optional)', '')
        ->expectsQuestion('Action', 'quit')
        ->expectsConfirmation('Discard 3 pending change(s) and quit?', 'yes')
        ->assertSuccessful();
});

it('prints the reason of every read-only column', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/staging.web.env', "ML=\"one\ntwo\"\n");

    $this->artisan('vault:tui')
        ->expectsOutputToContain('staging.web is read-only: a value spans several lines')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();
});

it('shows pending section operations and lets any queued change be undone', function (): void {
    tuiSeed();

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'sections')
        ->expectsQuestion('Sections', 'add')
        ->expectsQuestion('Layer file', 'staging')
        ->expectsQuestion('Section name', 'Queue')
        ->expectsOutputToContain('Pending: Add section Queue in staging')
        ->expectsQuestion('Action', 'undo')
        ->expectsChoice('Undo which change', 'c0', ['c0' => 'Add section Queue in staging', 'back' => 'Back'])
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();
});

it('lists the queued changes with undo and quits without a prompt after the undo', function (): void {
    tuiSeed();

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'sections')
        ->expectsQuestion('Sections', 'add')
        ->expectsQuestion('Layer file', 'default')
        ->expectsQuestion('Section name', 'Zed')
        ->expectsQuestion('Action', 'undo')
        ->expectsQuestion('Undo which change', 'c0')
        ->expectsOutputToContain('No pending changes.')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();
});

it('works with an environment named "0"', function (): void {
    vaultTestKeys('0');
    file_put_contents(vaultTestDir().'/default.env', "APP_NAME=Vault\n");
    file_put_contents(vaultTestDir().'/0.env', "MAIL_HOST=smtp.example.com\n");

    $this->artisan('vault:tui')
        ->expectsOutputToContain('MAIL_HOST')
        ->expectsQuestion('Action', 'columns')
        ->expectsChoice('Columns', 'e:0', ['__all' => 'All columns (wide)', 'e:0' => 'default + 0 and its variants'])
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST'])
        ->expectsChoice('Column', '0', ['0' => '0: smtp.example.com', 'default' => 'default: missing'])
        ->expectsQuestion('MAIL_HOST in 0', 'back')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();
});

it('offers a saved empty section for its own column only', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/staging.env', "# == Mail ==\nMAIL_HOST=smtp.example.com\n# == Empty ==\n");

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'add')
        ->expectsQuestion('Name of the new variable', 'JOB_TTL')
        ->expectsQuestion('Column', 'staging')
        ->expectsChoice('Section', 'none', ['none' => '(no section)', 'new' => 'New section...', 's0' => 'Mail', 's1' => 'Empty'])
        ->expectsQuestion('Kind of value', 'plain')
        ->expectsQuestion('Value of JOB_TTL in staging', '5')
        ->expectsQuestion('Comment on JOB_TTL in staging (optional)', '')
        ->expectsQuestion('Action', 'add')
        ->expectsQuestion('Name of the new variable', 'OTHER_TTL')
        ->expectsQuestion('Column', 'default')
        ->expectsChoice('Section', 'none', ['none' => '(no section)', 'new' => 'New section...', 's0' => 'App'])
        ->expectsQuestion('Value of OTHER_TTL in default', '5')
        ->expectsQuestion('Comment on OTHER_TTL in default (optional)', '')
        ->expectsQuestion('Action', 'quit')
        ->expectsConfirmation('Discard 2 pending change(s) and quit?', 'yes')
        ->assertSuccessful();
});

it('keeps all-digit variable names as strings', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/default.env', "123=x\n");

    $this->artisan('vault:tui')
        ->expectsOutputToContain('123')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', '123', '12', ['123'])
        ->expectsQuestion('Column', 'default')
        ->expectsQuestion('123 in default', 'value')
        ->expectsQuestion('Value of 123 in default', 'y')
        ->expectsQuestion('Action', 'review')
        ->expectsQuestion('Action', 'quit')
        ->expectsConfirmation('Discard 1 pending change(s) and quit?', 'yes')
        ->assertSuccessful();
});

it('keeps the queue when Ctrl+C cancels the quit confirmation', function (): void {
    tuiSeed();

    [$plain] = tuiRun([
        Key::ENTER, // Edit a variable
        'M', 'A', 'I', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER, // staging
        Key::ENTER, // Set a plain value
        'x', Key::ENTER,
        Key::UP, Key::ENTER, // Quit
        Key::CTRL_C, // cancel the confirmation: back to the menu
        Key::UP, Key::ENTER, // Quit again
        'y', Key::ENTER, // discard
    ]);

    expect(substr_count($plain, 'Discard 1 pending change(s) and quit?'))->toBeGreaterThanOrEqual(2);
});

it('keeps the queue when Ctrl+C cancels the discard and save confirmations', function (): void {
    tuiSeed();

    [$plain] = tuiRun([
        Key::ENTER,
        'M', 'A', 'I', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER,
        Key::ENTER,
        'x', Key::ENTER,
        Key::UP, Key::UP, Key::ENTER, // Discard changes
        Key::CTRL_C,
        Key::UP, Key::UP, Key::UP, Key::ENTER, // Review & save
        Key::CTRL_C,
        Key::UP, Key::ENTER, 'y', Key::ENTER, // Quit, discard
    ]);

    expect($plain)->toContain('Discard 1 pending change(s)?', 'Save these changes?')
        ->and(vaultTestDir().'/staging.env')->toBeFile();
    expect(file_get_contents(vaultTestDir().'/staging.env'))->toContain('MAIL_HOST=smtp.example.com');
});

it('defaults a re-edit of a queued expression to expression mode', function (): void {
    tuiSeed();

    [$plain] = tuiRun([
        Key::ENTER,
        'M', 'A', 'I', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER,
        Key::ENTER,
        '$', '{', 'A', 'P', 'P', '_', 'N', 'A', 'M', 'E', '}', Key::ENTER,
        Key::DOWN, Key::ENTER, // Expression
        Key::ENTER, // Edit a variable
        'M', 'A', 'I', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER, // Set a plain value (after "Undo the pending change"), text prefilled with the queued one
        Key::ENTER, // accept the text
        Key::ENTER, // accept the default mode
        Key::UP, Key::UP, Key::UP, Key::ENTER, // Review & save
        Key::ENTER, // do not save
        Key::UP, Key::ENTER, 'y', Key::ENTER,
    ]);

    // Both mode prompts end on "Expression" (the second was only accepted, not changed).
    expect(substr_count($plain, '│ Expression (${VAR} is expanded when loaded)'))->toBe(2);
});

it('truncates by display width without mb_strimwidth', function (): void {
    expect(TuiCommand::truncate('hello', 10))->toBe('hello')
        ->and(TuiCommand::truncate('hello world', 6))->toBe("hello\u{2026}")
        ->and(TuiCommand::truncate('日本語テキスト', 7))->toBe("日本語\u{2026}")
        ->and(TuiCommand::truncate('日本語テキスト', 6))->toBe("日本\u{2026}")
        ->and(TuiCommand::truncate("ab\u{1F512}cd", 4))->toBe("ab\u{2026}")
        ->and(TuiCommand::truncate('abc', 0))->toBe('');
});

it('does not call mb_strimwidth, which symfony/polyfill-mbstring lacks', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));

    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            expect(file_get_contents($file->getPathname()))->not->toContain('mb_strimwidth');
        }
    }
});

it('does not count a removed override as missing while an ancestor still defines it', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/default.env', "APP_NAME=Vault\nDB=base\n");
    file_put_contents(vaultTestDir().'/staging.env', "DB=over\n");

    [$plain] = tuiRun([
        Key::ENTER, // edit
        'D', 'B', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER, // staging
        Key::DOWN, Key::DOWN, Key::ENTER, // remove from this layer
        Key::DOWN, Key::DOWN, Key::DOWN, Key::DOWN, Key::ENTER, // Filter: missing in...
        Key::DOWN, Key::DOWN, Key::ENTER, // Missing in staging
        Key::UP, Key::ENTER, 'y', Key::ENTER,
    ]);

    $afterFilter = substr($plain, (int) strrpos($plain, 'Show only variables that are'));

    expect($plain)->toContain('x removed')
        ->and($afterFilter)->not->toContain('DB');
});

it('discards and quits on a second Ctrl+C at the menu after a cancelled quit confirmation', function (): void {
    tuiSeed();
    $before = file_get_contents(vaultTestDir().'/staging.env');

    [$plain] = tuiRun([
        Key::ENTER,
        'M', 'A', 'I', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER,
        Key::ENTER,
        'x', Key::ENTER,
        Key::CTRL_C, // menu cancel -> confirmation
        Key::CTRL_C, // confirmation cancelled -> back to the menu with a hint
        Key::CTRL_C, // second consecutive cancel -> discard and quit
    ]);

    expect($plain)->toContain('Press Ctrl+C again at the menu to discard the changes and quit.', '1 pending change(s) were discarded.')
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->toBe($before);
});

it('resets the double Ctrl+C counter on any other action', function (): void {
    tuiSeed();

    [$plain] = tuiRun([
        Key::ENTER,
        'M', 'A', 'I', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER,
        Key::ENTER,
        'x', Key::ENTER,
        Key::UP, Key::ENTER, // Quit -> confirmation
        Key::CTRL_C, // back to the menu
        Key::DOWN, Key::DOWN, Key::DOWN, Key::DOWN, Key::DOWN, Key::ENTER, // Undo a pending change
        Key::CTRL_C, // cancelled picker: not a menu cancel
        Key::UP, Key::ENTER, 'y', Key::ENTER, // Quit and confirm
    ]);

    expect($plain)->not->toContain('pending change(s) were discarded.');
});

it('stops with a warning and exit code 1 when the input is gone with queued changes', function (): void {
    tuiSeed();
    $before = file_get_contents(vaultTestDir().'/staging.env');
    $calls = 0;
    VaultTestTuiCommand::$closed = static function () use (&$calls): bool {
        return ++$calls >= 2;
    };
    VaultTestTuiCommand::$realPrompts = true;
    Prompt::fake([
        Key::ENTER,
        'M', 'A', 'I', Key::DOWN, Key::ENTER,
        Key::DOWN, Key::ENTER,
        Key::ENTER,
        'x', Key::ENTER,
        // the keys run out here
    ]);

    expect(Artisan::call('vault:tui'))->toBe(1)
        ->and(Prompt::strippedContent())->toContain('Input closed; 1 pending change(s) were discarded, nothing was written.')
        ->and(file_get_contents(vaultTestDir().'/staging.env'))->toBe($before);
});

it('notes that a key command is running before the first reveal', function (): void {
    $pair = tuiSeed();
    Env::getRepository()->set('VAULT_DECRYPTION_KEY_COMMAND_STAGING', 'echo '.escapeshellarg($pair->secretKey()));

    try {
        $this->artisan('vault:tui', ['--reveal' => true])
            ->expectsQuestion('Action', 'edit')
            ->expectsSearch('Variable', 'API_TOKEN', 'API', ['API_TOKEN'])
            ->expectsQuestion('Column', 'staging')
            ->expectsQuestion('API_TOKEN in staging', 'reveal')
            ->expectsOutputToContain('Resolving the private key for staging… the terminal or YubiKey may ask for a PIN or touch.')
            ->expectsOutputToContain(TUI_SECRET)
            ->expectsQuestion('Action', 'quit')
            ->assertSuccessful();
    } finally {
        Env::getRepository()->clear('VAULT_DECRYPTION_KEY_COMMAND_STAGING');
    }
});

it('reveals through the age envelope with the note', function (): void {
    $pair = tuiSeed();
    unlink(vaultTestDir().'/staging.decrypt.key');
    vaultTestEnvelope('staging', $pair);

    $this->artisan('vault:tui', ['--reveal' => true])
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'API_TOKEN', 'API', ['API_TOKEN'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('API_TOKEN in staging', 'reveal')
        ->expectsOutputToContain('Resolving the private key for staging')
        ->expectsOutputToContain(TUI_SECRET)
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();

    expect(vaultTestAgeCalls())->toBe(1);
});

it('adds, changes and removes comments through the editor and saves them', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/staging.env', "# == Mail ==\nMAIL_HOST=smtp.example.com # old\nMAIL_PORT=25\n");

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST', 'MAIL_PORT'])
        ->expectsQuestion('Column', 'staging')
        ->expectsOutputToContain('Comment: old')
        ->expectsQuestion('MAIL_HOST in staging', 'comment')
        ->expectsQuestion('Comment on MAIL_HOST in staging', 'SMTP server')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_PORT', 'MAIL', ['MAIL_HOST', 'MAIL_PORT'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('MAIL_PORT in staging', 'comment')
        ->expectsQuestion('Comment on MAIL_PORT in staging', 'Port')
        ->expectsQuestion('Action', 'review')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("# == Mail ==\nMAIL_HOST=smtp.example.com # SMTP server\nMAIL_PORT=25 # Port\n");
});

it('starts the comment field from a sanitised default when the stored comment has unsafe characters', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/staging.env', "MAIL_HOST=smtp.example.com # use <b>x</b>\n");

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('MAIL_HOST in staging', 'comment')
        ->expectsOutputToContain('The field differs from the stored comment')
        ->expectsQuestion('Comment on MAIL_HOST in staging', 'plain')
        ->expectsQuestion('Action', 'review')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("MAIL_HOST=smtp.example.com # plain\n");
});

it('removes a comment through the editor', function (): void {
    tuiSeed();
    file_put_contents(vaultTestDir().'/staging.env', "# above\nMAIL_HOST=smtp.example.com # old\n");

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('MAIL_HOST in staging', 'uncomment')
        ->expectsQuestion('Action', 'review')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->toBe("MAIL_HOST=smtp.example.com\n");
});

it('drops a pending comment when the variable is queued for removal', function (): void {
    tuiSeed();

    $this->artisan('vault:tui')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST'])
        ->expectsQuestion('Column', 'staging')
        ->expectsQuestion('MAIL_HOST in staging', 'comment')
        ->expectsQuestion('Comment on MAIL_HOST in staging', 'tell-nobody')
        ->expectsQuestion('Action', 'undo')
        ->expectsQuestion('Undo which change', 'back')
        ->expectsQuestion('Action', 'edit')
        ->expectsSearch('Variable', 'MAIL_HOST', 'MAIL', ['MAIL_HOST'])
        ->expectsQuestion('Column', 'staging')
        ->expectsOutputToContain('Comment (pending): tell-nobody')
        ->expectsQuestion('MAIL_HOST in staging', 'remove')
        ->expectsQuestion('Action', 'review')
        ->expectsConfirmation('Save these changes?', 'yes')
        ->expectsQuestion('Action', 'quit')
        ->assertSuccessful();

    expect(file_get_contents(vaultTestDir().'/staging.env'))->not->toContain('MAIL_HOST')->not->toContain('tell-nobody');
});

it('labels a comment change without its text', function (): void {
    $label = new ReflectionMethod(VaultTestTuiCommand::class, 'changeLabel');

    expect($label->invoke(new VaultTestTuiCommand, ['op' => 'comment', 'column' => 'staging', 'name' => 'MAIL_HOST', 'comment' => 'tell-nobody']))->toBe('Comment on MAIL_HOST in staging')
        ->and($label->invoke(new VaultTestTuiCommand, ['op' => 'comment', 'column' => 'staging', 'name' => 'MAIL_HOST', 'comment' => null]))->toBe('Remove the comment on MAIL_HOST in staging');
});
