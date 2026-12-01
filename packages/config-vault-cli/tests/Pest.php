<?php

declare(strict_types=1);

use KDuma\ConfigVault\Signing\SigningKey;
use Tests\CliProject;
use Tests\EditorSession;
use Tests\TestCase;
use Tests\Tui\Pty;

uses(TestCase::class)->in('Integration');

/** A temporary project directory (cwd of the CLI) with the CLI run against the sources. */
function project(): CliProject
{
    return new CliProject;
}

/** Seeds a project with the `dev` environment and two entries; returns it. */
function seededProject(?string $binary = null): CliProject
{
    $project = new CliProject($binary);

    expect($project->run(['keys', 'dev'])->exitCode)->toBe(0)
        ->and($project->run(['set', 'dev', 'FOO', 'bar', '--plain'])->exitCode)->toBe(0)
        ->and($project->run(['set', 'dev', 'SECRET'], input: "s3cret-value\n")->exitCode)->toBe(0);

    return $project;
}

/**
 * The shared end-to-end scenario: `edit` over a real socket against a seeded project.
 * Returns nothing; asserts with Pest expectations.
 */
function editorScenario(?string $binary): void
{
    $project = new CliProject($binary);
    $project->run(['keys', 'dev']);
    $project->run(['set', 'dev', 'EXISTING', 'old', '--plain']);
    $vault = $project->path('vault');
    $secret = 'e2e-secret-value-9f3a';

    $editor = new EditorSession($vault, $binary);
    $editor->login();

    // the token is one-time, the session is required, a foreign Host is refused
    expect($editor->request('GET', '/?token='.$editor->token)['status'])->toBe(403)
        ->and($editor->request('GET', '/api/matrix')['status'])->toBe(401)
        ->and($editor->request('GET', '/api/matrix', ['Host' => 'evil.example:'.$editor->port, 'Cookie' => $editor->cookie])['status'])->toBe(421);

    $matrix = $editor->get('/api/matrix');
    $data = json_decode($matrix['body'], true);

    expect($matrix['status'])->toBe(200)
        ->and($matrix['headers']['content-security-policy'])->toContain("default-src 'self'")
        ->and($data['csrf'])->toBeString();

    $csrf = $data['csrf'];
    $etags = [];

    foreach ($data['matrix']['columns'] as $column) {
        $etags[$column['file']] = $column['etag'];
    }

    expect($etags)->toHaveKey('dev.env');
    $changes = [
        ['op' => 'set', 'column' => 'dev', 'name' => 'PLAIN_ONE', 'value' => 'hello', 'mode' => 'literal'],
        ['op' => 'set', 'column' => 'dev', 'name' => 'SECRET_ONE', 'value' => $secret, 'mode' => 'secret'],
    ];

    expect($editor->post('/api/save', 'wrong', ['etags' => $etags, 'changes' => $changes])['status'])->toBe(403);

    $preview = $editor->post('/api/preview', $csrf, ['etags' => $etags, 'changes' => $changes]);
    expect($preview['status'])->toBe(200);

    $save = $editor->post('/api/save', $csrf, ['etags' => $etags, 'changes' => $changes]);
    expect($save['status'])->toBe(200)
        ->and(json_decode($save['body'], true)['saved'])->toBe(['dev.env']);

    $file = $project->read('vault/dev.env');
    expect($file)->toContain('PLAIN_ONE=hello')
        ->and($file)->toContain('SECRET_ONE=vault:')
        ->and($file)->not->toContain($secret)
        ->and($editor->transcript)->not->toContain($secret);

    expect(is_file($vault.'/layout.json'))->toBeFalse();
    $layout = ['version' => 1, 'sections' => [['name' => 'Storage', 'note' => 'Where files go', 'items' => [
        ['key' => 'PLAIN_ONE', 'description' => 'Primary filesystem'],
        ['group' => 'FTP', 'items' => [['key' => 'SECRET_ONE']]],
    ]]]];
    $changes = [
        ['op' => 'layout', 'document' => $layout],
        ['op' => 'disable', 'column' => 'dev', 'name' => 'EXISTING'],
    ];
    $body = ['etags' => ['dev.env' => hash('sha256', $file)] + $data['matrix']['layout']['etags'], 'changes' => $changes];
    expect($editor->post('/api/preview', $csrf, $body)['status'])->toBe(200);
    $result = $editor->post('/api/save', $csrf, $body);
    $saved = $project->read('vault/dev.env');
    expect($result['status'])->toBe(200)
        ->and(json_decode($result['body'], true)['matrix']['layout']['document']['sections'][0])->toBe($layout['sections'][0])
        ->and($saved)->toContain('#~ EXISTING=old')
        ->and($saved)->toContain("# Where files go\n\n# Primary filesystem\nPLAIN_ONE=hello\n")
        ->and(is_file($vault.'/layout.json'))->toBeFalse();

    expect($editor->post('/api/quit', $csrf, [])['status'])->toBe(200);

    $editor->process->wait();

    expect($editor->process->getExitCode())->toBe(0)
        ->and($editor->process->getOutput())->toContain('stopped (quit)')
        ->and($editor->process->getOutput())->not->toContain($secret);

    // what the editor wrote is what the other commands read
    expect($project->run(['show', 'dev', '--reveal'])->output)->toContain('PLAIN_ONE', $secret);
}

/** `edit --reveal` over a real socket: one secret is revealed, nothing else ever contains it. */
function revealScenario(?string $binary): void
{
    $project = seededProject($binary);
    $editor = new EditorSession($project->path('vault'), $binary, '/', ['--reveal']);
    $editor->login();
    $data = json_decode($editor->get('/api/matrix')['body'], true);
    $secret = 's3cret-value';

    expect($data['reveal'])->toBeTrue()
        ->and($data['revealKey'])->toBeString()
        ->and($editor->process->getOutput())->toContain('Reveal is enabled: secrets can be shown one at a time in the browser.');

    $headers = ['Cookie' => $editor->cookie, 'X-Vault-Page' => $editor->pageKey, 'Content-Type' => 'application/json', 'X-Vault-CSRF' => $data['csrf']];
    $body = json_encode(['column' => 'dev', 'name' => 'SECRET']);

    expect($editor->request('POST', '/api/reveal', $headers, $body)['status'])->toBe(403);

    $response = $editor->request('POST', '/api/reveal', $headers + ['X-Vault-Reveal' => $data['revealKey']], $body);

    expect($response['status'])->toBe(200)
        ->and(json_decode($response['body'], true))->toBe(['column' => 'dev', 'name' => 'SECRET', 'value' => $secret]);

    $other = $editor->get('/api/matrix')['body'].$editor->get('/api/export.csv')['body'];
    expect($other)->not->toContain($secret)
        ->and(json_decode($editor->get('/api/matrix')['body'], true))->not->toHaveKey('revealKey');

    $editor->post('/api/quit', $data['csrf'], []);
    $editor->process->wait();

    expect($editor->process->getExitCode())->toBe(0)
        ->and($editor->process->getOutput().$editor->process->getErrorOutput())->not->toContain($secret);
}

/**
 * `yubikey setup` and `status` with fake age and age-plugin-yubikey binaries first on PATH, in a directory that holds no vault.
 */
function yubikeyScenario(?string $binary = null): void
{
    $project = new CliProject($binary);
    $bin = $project->directory.'-bin';
    mkdir($bin, 0700, true);
    $block = "#       Serial: 4242, Slot: 1\n#         Name: age identity 1a2b3c4d\n#      Created: Mon, 01 Jan 2024 00:00:00 +0000\n#   PIN policy: Once   (A PIN is required once per session, if set)\n# Touch policy: Always (A physical touch is required for every decryption)\n#    Recipient: age1yubikey1qtest\nAGE-PLUGIN-YUBIKEY-1TEST\n\n";
    file_put_contents($bin.'/block', $block);
    file_put_contents($bin.'/age-plugin-yubikey', "#!/bin/sh\ncat {$bin}/block\n");
    file_put_contents($bin.'/age', "#!/bin/sh\nexit 0\n");
    chmod($bin.'/age-plugin-yubikey', 0755);
    chmod($bin.'/age', 0755);
    $env = ['PATH' => $bin.':'.getenv('PATH')];

    try {
        $status = $project->run(['yubikey', 'status'], $env);
        expect($status->exitCode)->toBe(0)->and($status->output)->toContain('Stored identities: none');

        $setup = $project->run(['yubikey', 'setup'], $env);
        expect($setup->exitCode)->toBe(0)
            ->and($setup->output)->toContain('yubikey-4242-slot1: saved.')
            ->and($setup->output)->toContain('age1yubikey1qtest')
            ->and($project->read('../'.basename($project->configHome).'/config-vault/identities.txt'))->toBe("# name: yubikey-4242-slot1\n# recipient: age1yubikey1qtest\nAGE-PLUGIN-YUBIKEY-1TEST\n");

        $status = $project->run(['yubikey', 'status'], $env);
        expect($status->output)->toContain('yubikey-4242-slot1 [YubiKey]')->and($status->output)->not->toContain('AGE-PLUGIN-YUBIKEY-1TEST');

        // Not a project: no vault directory exists next to the working directory, and it is not needed
        expect(is_dir($project->path('vault')))->toBeFalse();

        $bad = $project->run(['yubikey', 'nope'], $env);
        expect($bad->exitCode)->toBe(1)->and($bad->text())->toContain('Valid actions: setup, status.');
    } finally {
        foreach (glob($bin.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($bin);
    }
}

/**
 * `config-vault tui` on a real pseudo-terminal in a seeded project (dev has FOO and the secret SECRET; the matrix has the columns
 * default and dev, the cursor starts on FOO in default). $session gets the Pty and the project; the terminal settings are
 * measured from outside (around.sh) and must be the same after the command. Returns the exit code of the command.
 *
 * @param  list<string>  $arguments
 * @param  Closure(Pty, CliProject): void  $session
 */
function tuiPtyScenario(?string $binary, array $arguments, Closure $session): int
{
    $project = seededProject($binary);
    $project->write('vault/dev.env', "# == Storage ==\n# Filesystem\n".$project->read('vault/dev.env'));
    $out = tempnam(sys_get_temp_dir(), 'pty-');
    $pty = Pty::start(['sh', __DIR__.'/Fixtures/pty/around.sh', $out, ...$project->terminalCommand($arguments)], 100, 24, cwd: $project->path());

    try {
        $session($pty, $project);
        $pty->wait(20);

        expect(trim((string) file_get_contents($out.'.after')))->toBe(trim((string) file_get_contents($out.'.before')))
            ->and($pty->output())->toContain("\e[?1049l")
            // the mouse is on unless --no-mouse, and always off again at the end
            ->and($pty->mouseEnabled())->toBe(! in_array('--no-mouse', $arguments, true))
            ->and($pty->mouseLeftOff())->toBeTrue()
            ->and(substr((string) strrchr($pty->output(), "\e[?1049l"), 0))->not->toContain('s3cret-value'); // after the alternate screen is left, nothing shows the value

        return (int) trim((string) file_get_contents($out.'.code'));
    } finally {
        foreach (glob($out.'*') ?: [] as $file) {
            unlink($file);
        }
    }
}

/** Types keys one by one: a burst of characters in one read is a paste to the editor. */
function tuiPtyKeys(Pty $pty, string ...$keys): void
{
    foreach ($keys as $key) {
        $pty->send($key);
        usleep(60_000);
    }
}

/** `tui` opens, shows the seeded names and quits with q; the terminal is the same afterwards. */
function tuiOpenScenario(?string $binary): void
{
    $exit = tuiPtyScenario($binary, ['tui'], function (Pty $pty): void {
        $pty->waitFor('Storage');
        $pty->waitFor('Filesystem');
        $pty->waitFor('SECRET');
        $pty->waitFor('quit');
        tuiPtyKeys($pty, 'q');
    });

    expect($exit)->toBe(0);
}

/** `tui --reveal`: the secret is shown in a view, hidden again, and the editor quits. */
function tuiRevealScenario(?string $binary): void
{
    $exit = tuiPtyScenario($binary, ['tui', '--reveal'], function (Pty $pty): void {
        $pty->waitFor('SECRET');
        // outside a field every key waits for the screen to show the previous one (a read that mixes keys is dropped)
        tuiPtyKeys($pty, "\e[B");
        $pty->waitFor("\e[0;1;4mSECRET"); // the row name of the cursor is bold and underlined
        tuiPtyKeys($pty, "\e[C");
        $pty->waitFor('dev:');
        tuiPtyKeys($pty, "\r");
        $pty->waitFor('Reveal');
        tuiPtyKeys($pty, "\e[B\e[B\e[B"); // one key repeated in one read moves: Reveal is the fourth entry
        $pty->waitFor(' 4/');
        tuiPtyKeys($pty, "\r");
        $pty->waitFor('s3cret-value');
        tuiPtyKeys($pty, "\r");
        $pty->waitFor('hidden');
        tuiPtyKeys($pty, 'q');
    });

    expect($exit)->toBe(0);
}

/**
 * The signing workflow with the real entry script, as the CI smoke step runs it: keys, set, signing key, sign, verify, tamper.
 */
function signingScenario(?string $binary = null): void
{
    $project = new CliProject($binary);

    expect($project->run(['keys', 'dev'])->exitCode)->toBe(0)
        ->and($project->run(['set', 'dev', 'FOO', 'bar', '--plain'])->exitCode)->toBe(0);

    $keys = $project->run(['keys', 'signing.key']);
    $seed = trim($project->read('vault/signing.key'));

    expect($keys->exitCode)->toBe(0)
        ->and($keys->text())->not->toContain($seed)
        ->and($keys->output)->toContain('Public key: ');

    $public = $project->run(['keys', 'signing.key', '--public']);
    $anchor = trim($public->output);

    // exactly the key and a newline on stdout, whatever else is said goes to stderr
    expect($public->exitCode)->toBe(0)
        ->and($public->output)->toBe($anchor."\n")
        ->and(strlen((string) base64_decode($anchor, true)))->toBe(32);

    $sign = $project->run(['sign', 'dev']);
    expect($sign->exitCode)->toBe(0)
        ->and($sign->text())->toContain('Signed dev as')->toContain('Commit vault/dev.sig')
        ->and($sign->text())->not->toContain($seed)
        ->and($project->run(['sign', 'dev'])->text())->toContain('dev: already signed by');

    $env = ['VAULT_SIGNING_PUBLIC_KEYS' => $anchor];
    $verify = $project->run(['verify', 'dev'], $env);
    expect($verify->exitCode)->toBe(0)->and($verify->output)->toContain('OK dev: signed by');

    // the anchor of a stranger does not verify
    expect($project->run(['verify', 'dev'], ['VAULT_SIGNING_PUBLIC_KEYS' => SigningKey::generate()->publicKey()])->exitCode)->toBe(1);

    $project->write('vault/dev.env', $project->read('vault/dev.env')."FOO2=x\n");

    $tampered = $project->run(['verify', 'dev'], $env);
    expect($tampered->exitCode)->not->toBe(0)->and($tampered->text())->toContain('changed after it was signed');

    // the vault commands honour the mode too
    $enforced = $project->run(['export', 'dev'], $env + ['VAULT_SIGNATURE_MODE' => 'enforce']);
    expect($enforced->exitCode)->not->toBe(0)->and($enforced->output)->not->toContain('FOO=');

    // an unset key source says how to get one
    $project->run(['sign', 'dev']);
    unlink($project->path('vault/signing.key'));
    expect($project->run(['sign', 'dev', '--force'])->text())->toContain('there is no signing key');
}
