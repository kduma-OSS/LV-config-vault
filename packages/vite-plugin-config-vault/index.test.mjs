// npm test (in the monorepo root or in packages/vite-plugin-config-vault)
import assert from 'node:assert/strict';
import { chmodSync, readFileSync, mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';
import { build, createServer, mergeConfig } from 'vite';
import configVault from './index.js';

let dir;
const saved = { ...process.env };

// a fake "php": records its arguments and prints $FAKE_JSON (or fails with $FAKE_FAIL)
const fakePhp = () => {
    const file = join(dir, 'fake-php');
    writeFileSync(file, '#!/bin/sh\necho "$@" > "$(dirname "$0")/args"\nif [ -n "$FAKE_FAIL" ]; then echo "${FAKE_FAIL_OUTPUT:-boom}" >&2; exit 3; fi\n[ -n "$FAKE_STDERR" ] && printf "%s\\n" "$FAKE_STDERR" >&2\nprintf "%s" "$FAKE_JSON"\n');
    chmodSync(file, 0o755);

    return file;
};
const denyOnly = (result) => assert.deepEqual(Object.keys(result), ['server']);
const run = (options = {}, mode = 'production', userConfig = {}) => configVault({ php: fakePhp(), cwd: dir, ...options }).config({ root: dir, ...userConfig }, { mode });

beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'config-vault-'));
    for (const key of ['APP_ENV', 'VAULT_VARIANT', 'VITE_OWN', 'VITE_API_URL', 'VAULT_LOADED', 'OTHER', 'FAKE_FAIL', 'FAKE_STDERR', 'FAKE_FAIL_OUTPUT', 'VITE_INHERITED', 'MIX_Y', 'VAULT_SIGNATURE_MODE']) delete process.env[key];
    process.env.FAKE_JSON = '{"VITE_TITLE":"Hello \\"w\\"","VITE_OWN":"vault","MIX_X":"1"}';
});
afterEach(() => {
    rmSync(dir, { recursive: true, force: true });
    for (const key of Object.keys(process.env)) if (!(key in saved)) delete process.env[key];
    Object.assign(process.env, saved);
});

test('is a no-op without a vault and never runs php', () => {
    denyOnly(run({ php: '/nonexistent/php', env: 'local' }));
});

test('is a no-op with a warning when APP_ENV is unknown', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');

    denyOnly(run());
});

test('defines the exported values and passes env, variant and prefixes to artisan', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.VITE_OWN = 'real';

    const result = run({ env: 'local', variant: 'web' });

    assert.deepEqual(result.define, {
        'import.meta.env.VITE_TITLE': '"Hello \\"w\\""',
        'import.meta.env.VITE_OWN': '"real"',
        'import.meta.env.MIX_X': '"1"',
    });
    assert.equal(
        readArgs(),
        'artisan vault:export local --variant=web --public --strict --format=json',
    );
});

test('explicit prefixes are sent as --only, none by default', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');

    run({ env: 'local' });
    assert.doesNotMatch(readArgs(), /--only/);

    run({ env: 'local', prefixes: ['VITE_', 'PUSHER_'] });
    assert.match(readArgs(), / --public --strict --only=VITE_ --only=PUSHER_ --format=json$/);
});

test('a not-a-public-prefix failure of the vault is surfaced in the error', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.FAKE_FAIL = '1';
    process.env.FAKE_FAIL_OUTPUT = '--only=PUSHER_ is not a public prefix of the vault; add it to public.prefixes in vault/config.json';

    assert.throws(() => run({ env: 'local', prefixes: ['PUSHER_'] }), /failed:\n--only=PUSHER_ is not a public prefix of the vault; add it to public\.prefixes in vault\/config\.json$/);
});

test('reads APP_ENV from .env files and lets .env values win over the vault', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    writeFileSync(join(dir, '.env'), 'APP_ENV=local\nMIX_X=from-dotenv\n');

    const result = run();

    assert.equal(result.define['import.meta.env.MIX_X'], '"from-dotenv"');
    assert.equal(result.define['import.meta.env.VITE_OWN'], '"vault"');
    assert.match(readArgs(), /vault:export local /);
});

test('fails with the output of a failing php', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.FAKE_FAIL = '1';

    assert.throws(() => run({ env: 'local' }), /failed:\nboom/);
});

test('inlines the values into a real vite build', async () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    writeFileSync(join(dir, 'main.js'), 'console.log(import.meta.env.VITE_TITLE, import.meta.env.MIX_X);\n');

    const result = await build({
        root: dir,
        logLevel: 'silent',
        configFile: false,
        plugins: [configVault({ php: fakePhp(), env: 'local' })],
        build: { write: false, lib: { entry: join(dir, 'main.js'), formats: ['es'] } },
    });
    const { output } = Array.isArray(result) ? result[0] : result;

    assert.match(output[0].code, /Hello (\\"w\\"|"w")/);
});

test('never returns an envPrefix', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');

    const call = (userConfig) => configVault({ php: fakePhp(), cwd: dir, env: 'local' }).config(userConfig, { mode: 'production' });

    assert.equal('envPrefix' in call({}), false);
    assert.equal('envPrefix' in call({ envPrefix: 'APP_' }), false);
});

test('does not leak other .env variables sharing a prefix into a real vite build', async () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'APP_TITLE=Hello\n');
    writeFileSync(join(dir, '.env'), 'APP_PRIVATE_TOKEN=secret-token-xyz\n');
    writeFileSync(join(dir, 'main.js'), 'console.log(JSON.stringify(import.meta.env), import.meta.env.APP_TITLE);\n');
    process.env.FAKE_JSON = '{"APP_TITLE":"Hello"}';

    const result = await build({
        root: dir,
        logLevel: 'silent',
        configFile: false,
        plugins: [configVault({ php: fakePhp(), env: 'local', prefixes: ['APP_'] })],
        build: { write: false, lib: { entry: join(dir, 'main.js'), formats: ['es'] } },
    });
    const { code } = (Array.isArray(result) ? result[0] : result).output[0];

    assert.match(code, /Hello/);
    assert.doesNotMatch(code, /secret-token-xyz/);
});

test('exposes a MIX_* value defined in .env in a real vite build', async () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'MIX_X=vault\n');
    writeFileSync(join(dir, '.env'), 'MIX_X=from-dotenv\n');
    writeFileSync(join(dir, 'main.js'), 'console.log(import.meta.env.MIX_X, import.meta.env.VITE_TITLE);\n');
    process.env.FAKE_JSON = '{"MIX_X":"vault","VITE_TITLE":"title"}';

    for (const userConfig of [{}, { envPrefix: 'APP_' }]) {
        const result = await build({
            root: dir,
            logLevel: 'silent',
            configFile: false,
            ...userConfig,
            plugins: [configVault({ php: fakePhp(), env: 'local' })],
            build: { write: false, lib: { entry: join(dir, 'main.js'), formats: ['es'] } },
        });
        const { code } = (Array.isArray(result) ? result[0] : result).output[0];

        assert.match(code, /from-dotenv/);
        assert.doesNotMatch(code, /vault"/);
        assert.match(code, /title/);
    }
});

const viteBuild = async (options, userConfig = {}) => {
    const result = await build({
        logLevel: 'silent',
        configFile: false,
        ...userConfig,
        plugins: [configVault({ php: fakePhp(), env: 'local', ...options })],
        build: { write: false, lib: { entry: join(dir, 'main.js'), formats: ['es'] } },
    });

    return (Array.isArray(result) ? result[0] : result).output[0].code;
};

test('uses the value from the custom envDir Vite loads, not the Laravel root one', async () => {
    mkdirSync(join(dir, 'vault'));
    mkdirSync(join(dir, 'envs'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_API_URL=vault\n');
    writeFileSync(join(dir, '.env'), 'VITE_API_URL=root\nVITE_ROOT_ONLY=root\n');
    writeFileSync(join(dir, 'envs', '.env'), 'VITE_API_URL=envdir\n');
    writeFileSync(join(dir, 'main.js'), 'console.log(import.meta.env.VITE_API_URL, import.meta.env.VITE_ROOT_ONLY);\n');
    process.env.FAKE_JSON = '{"VITE_API_URL":"vault","VITE_ROOT_ONLY":"vault"}';

    const code = await viteBuild({}, { root: dir, envDir: 'envs' });

    assert.match(code, /envdir/);
    assert.doesNotMatch(code, /"root"/);
    assert.match(code, /"vault"/);
});

test('envDir is resolved against the Vite root, also when options.cwd differs', () => {
    const laravel = join(dir, 'laravel');
    const front = join(dir, 'front');
    mkdirSync(join(laravel, 'vault'), { recursive: true });
    mkdirSync(join(front, 'envs'), { recursive: true });
    writeFileSync(join(laravel, 'vault', 'local.env'), 'VITE_API_URL=vault\n');
    writeFileSync(join(laravel, '.env'), 'VITE_API_URL=root\nAPP_ENV=local\n');
    writeFileSync(join(front, 'envs', '.env'), 'VITE_API_URL=envdir\n');
    process.env.FAKE_JSON = '{"VITE_API_URL":"vault"}';

    const plugin = configVault({ php: fakePhp(), cwd: laravel });

    assert.equal(plugin.config({ root: front, envDir: 'envs' }, { mode: 'production' }).define['import.meta.env.VITE_API_URL'], '"envdir"');
    // default envDir is the Vite root, which has no .env: the Laravel root file is not seen by Vite
    assert.equal(plugin.config({ root: front }, { mode: 'production' }).define['import.meta.env.VITE_API_URL'], '"vault"');
    // APP_ENV was still read from the Laravel root
    assert.match(readArgs(), /vault:export local /);
});

test('envDir: false only counts the process env', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_API_URL=x\n');
    writeFileSync(join(dir, '.env'), 'APP_ENV=local\nVITE_API_URL=root\nVITE_OWN=root\n');
    process.env.VITE_OWN = 'real';
    process.env.FAKE_JSON = '{"VITE_API_URL":"vault","VITE_OWN":"vault"}';

    const { define } = run({ env: 'local' }, 'production', { envDir: false });

    assert.equal(define['import.meta.env.VITE_API_URL'], '"vault"');
    assert.equal(define['import.meta.env.VITE_OWN'], '"real"');
});

test('empty prefixes make the plugin a no-op that never runs php', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');

    denyOnly(run({ php: '/nonexistent/php', env: 'local', prefixes: [] }));
});

test('invalid prefixes throw when the plugin is created', () => {
    for (const prefixes of [[''], ['VITE_', ''], 'VITE_', [1], null]) {
        assert.throws(() => configVault({ prefixes }), /\[config-vault\] .*prefixes/);
    }
});

test('names listed in VAULT_LOADED are inherited vault values, never overrides', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.VITE_OWN = 'inherited';
    process.env.VITE_API_URL = 'real';
    process.env.VAULT_LOADED = ' VITE_OWN ,OTHER,,';
    process.env.FAKE_JSON = '{"VITE_OWN":"vault","VITE_API_URL":"vault"}';

    const { define } = run({ env: 'local' });

    assert.equal(define['import.meta.env.VITE_OWN'], '"vault"');
    assert.equal(define['import.meta.env.VITE_API_URL'], '"real"');
});

test('sanitizes VAULT_LOADED names from process.env even without a vault and with empty prefixes', () => {
    for (const options of [{ prefixes: [] }, { env: 'local' }]) {
        process.env.VITE_INHERITED = 'x';
        process.env.VAULT_LOADED = ' VITE_INHERITED ,,';

        denyOnly(run(options));
        assert.equal('VITE_INHERITED' in process.env, false);
    }
});

test('sanitizes VAULT_LOADED names when the plugin is created, before config() runs', () => {
    for (const prefixes of [undefined, []]) {
        process.env.VITE_INHERITED = 'x';
        process.env.VAULT_LOADED = ' VITE_INHERITED ,,';

        configVault({ prefixes });

        assert.equal('VITE_INHERITED' in process.env, false);
    }
});

test('config() sanitizes VAULT_LOADED again for names set after the factory ran', () => {
    const plugin = configVault({ php: fakePhp(), cwd: dir, prefixes: [] });

    process.env.VITE_INHERITED = 'x';
    process.env.VAULT_LOADED = 'VITE_INHERITED';
    plugin.config({ root: dir }, { mode: 'production' });

    assert.equal('VITE_INHERITED' in process.env, false);
});

test('always returns server.fs.deny with Vite defaults and the absolute vault glob, also for empty prefixes', () => {
    const vault = `${dir.replace(/\\/g, '/')}/vault/**`;

    for (const options of [{ prefixes: [] }, { env: 'local' }]) {
        assert.deepEqual(run(options).server.fs.deny, ['.env', '.env.*', '*.{crt,pem}', '**/.git/**', vault]);
    }
});

test('the deny list is appended to the user one by mergeConfig, without duplicates', () => {
    const vault = `${dir.replace(/\\/g, '/')}/vault/**`;
    const merged = mergeConfig({ server: { fs: { deny: ['.env', 'secret/**'] } } }, run({ prefixes: [] }, 'production', { server: { fs: { deny: ['.env', 'secret/**'] } } }));

    assert.deepEqual(merged.server.fs.deny, ['.env', 'secret/**', '.env.*', '*.{crt,pem}', '**/.git/**', vault]);
});

test('the dev server does not serve the vault directory, .env files, and still serves normal files', async () => {
    mkdirSync(join(dir, 'vault'));
    mkdirSync(join(dir, 'vendor', 'vault'), { recursive: true });
    writeFileSync(join(dir, 'vault', 'local.decrypt.key'), 'PRIVATE-KEY-MATERIAL');
    writeFileSync(join(dir, 'vault', 'local.env'), 'SECRET=vault-secret-value\n');
    writeFileSync(join(dir, '.env'), 'SECRET=dotenv-secret-value\n');
    writeFileSync(join(dir, 'vendor', 'vault', 'ok.js'), 'export default "dependency-ok";\n');
    writeFileSync(join(dir, 'main.js'), 'export default "normal-ok";\n');

    const server = await createServer({
        root: dir,
        logLevel: 'silent',
        configFile: false,
        plugins: [configVault({ php: fakePhp(), env: 'local' })],
        server: { port: 0, host: '127.0.0.1', ws: false },
        optimizeDeps: { noDiscovery: true },
    });

    try {
        await server.listen();
        const base = `http://127.0.0.1:${server.httpServer.address().port}`;
        const get = async (path) => {
            const response = await fetch(base + path);

            return { status: response.status, body: await response.text() };
        };

        for (const [path, secret] of [
            ['/vault/local.decrypt.key?raw', 'PRIVATE-KEY-MATERIAL'],
            ['/vault/local.decrypt.key?url', 'PRIVATE-KEY-MATERIAL'],
            ['/vault/local.decrypt.key?import&raw', 'PRIVATE-KEY-MATERIAL'],
            ['/vault/local.env?raw', 'vault-secret-value'],
            [`/@fs${dir}/vault/local.decrypt.key?raw`, 'PRIVATE-KEY-MATERIAL'],
            ['/.env?raw', 'dotenv-secret-value'],
        ]) {
            const { status, body } = await get(path);

            assert.notEqual(status, 200, path);
            assert.equal(body.includes(secret), false, path);
        }

        assert.equal((await get('/main.js')).status, 200);
        assert.match((await get('/vendor/vault/ok.js')).body, /dependency-ok/);
    } finally {
        await server.close();
    }
});

test('forwards stderr lines of a successful export to console.warn without doubling the prefix', (t) => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.FAKE_STDERR = '[config-vault] some PHP notice\n\nplain line';
    const warn = t.mock.method(console, 'warn', () => {});

    run({ env: 'local' });

    assert.deepEqual(warn.mock.calls.map((call) => call.arguments[0]), [
        '[config-vault] some PHP notice',
        '[config-vault] plain line',
    ]);
});

test('a vite build does not leak inherited vault values, and exported VAULT_LOADED names get the vault value', async () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    writeFileSync(join(dir, 'main.js'), 'console.log(JSON.stringify(import.meta.env), import.meta.env.VITE_TITLE);\n');
    process.env.VITE_INHERITED = 'inherited-secret';
    process.env.VITE_TITLE = 'inherited-title';
    process.env.VAULT_LOADED = 'VITE_INHERITED,VITE_TITLE';
    process.env.FAKE_JSON = '{"VITE_TITLE":"vault-title"}';

    const code = await viteBuild({}, { root: dir });

    assert.doesNotMatch(code, /inherited-secret/);
    assert.doesNotMatch(code, /inherited-title/);
    assert.match(code, /vault-title/);
});

test('passes --public and fails with the output of a public-mode violation', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.FAKE_FAIL = '1';

    assert.throws(() => run({ env: 'local' }), /failed:\nboom/);
    assert.match(readArgs(), / --public /);
});

test('always passes --strict right after --public', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');

    run({ env: 'local' });
    assert.match(readArgs(), / --public --strict --format=json$/);

    run({ env: 'local', allowedReferences: ['APP_NAME'] });
    assert.match(readArgs(), / --public --strict --allow-ref=APP_NAME --format=json$/);
});

test('an older Laravel package that does not know --strict gets the update hint', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.FAKE_FAIL = '1';
    // Laravel's console formatting of Symfony's error (padding around the line)
    process.env.FAKE_FAIL_OUTPUT = '\n                                        \n  The "--strict" option does not exist.  \n                                        \n';

    assert.throws(() => run({ env: 'local' }), (error) => error.message.endsWith('\nThe Laravel package is too old for this plugin: update kduma/laravel-config-vault (strict public export, --allow-ref).') && !error.message.includes('allowedReferences'));

    process.env.FAKE_FAIL_OUTPUT = 'The "--bogus" option does not exist.';
    assert.throws(() => run({ env: 'local' }), (error) => !error.message.includes('too old'));
});

test('passes --require-signature when the build environment enforces signatures or the option asks for it', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');

    run({ env: 'local' });
    assert.doesNotMatch(readArgs(), /--require-signature/);

    for (const mode of ['off', 'warn', '']) {
        process.env.VAULT_SIGNATURE_MODE = mode;
        run({ env: 'local' });
        assert.doesNotMatch(readArgs(), /--require-signature/);
    }

    for (const mode of ['enforce', ' Enforce ', 'ENFORCE']) {
        process.env.VAULT_SIGNATURE_MODE = mode;
        run({ env: 'local' });
        assert.match(readArgs(), / --public --strict --require-signature --format=json$/);
    }

    delete process.env.VAULT_SIGNATURE_MODE;
    run({ env: 'local', requireSignature: true });
    assert.match(readArgs(), / --public --strict --require-signature --format=json$/);
    assert.throws(() => run({ env: 'local', requireSignature: 'yes' }), /requireSignature/);
});

test('decides --require-signature from the project .env too, the process env first', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    writeFileSync(join(dir, '.env'), 'VAULT_SIGNATURE_MODE=enforce\n');

    run({ env: 'local' });
    assert.match(readArgs(), / --public --strict --require-signature --format=json$/);

    process.env.VAULT_SIGNATURE_MODE = 'off'; // the process env wins over .env
    run({ env: 'local' });
    assert.doesNotMatch(readArgs(), /--require-signature/);

    delete process.env.VAULT_SIGNATURE_MODE;
    writeFileSync(join(dir, '.env'), 'VAULT_SIGNATURE_MODE=warn\n');
    run({ env: 'local' });
    assert.doesNotMatch(readArgs(), /--require-signature/);
});

test('an older Laravel package that does not know --require-signature gets the signature hint', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.FAKE_FAIL = '1';
    process.env.VAULT_SIGNATURE_MODE = 'enforce';
    process.env.FAKE_FAIL_OUTPUT = '\n  The "--require-signature" option does not exist.  \n';

    const hint = 'The installed kduma/laravel-config-vault is too old to verify signatures; update it.';
    assert.throws(() => run({ env: 'local' }), (error) => error.message.endsWith(`\n${hint}`) && error.message.split('\n').filter((line) => line === hint).length === 1);

    process.env.FAKE_FAIL_OUTPUT = 'The "--strict" option does not exist.';
    assert.throws(() => run({ env: 'local' }), (error) => !error.message.includes('too old to verify'));
});

test('passes --allow-ref=NAME after --public --strict only when allowedReferences is set', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');

    run({ env: 'local', allowedReferences: ['APP_NAME', 'CI.X'] });
    assert.match(readArgs(), / --public --strict --allow-ref=APP_NAME --allow-ref=CI\.X --format=json$/);

    run({ env: 'local' });
    assert.doesNotMatch(readArgs(), /--allow-ref/);
});

test('invalid allowedReferences throw when the plugin is created', () => {
    for (const allowedReferences of [['APP_*'], [''], ['APP_KEY'], ['APP_PREVIOUS_KEYS'], ['VAULT_DECRYPTION_KEY'], ['VAULT_DECRYPTION_KEY_PROD'], ['VAULT_SIGNING_KEY'], ['VAULT_SIGNING_KEY_COMMAND'], ['VAULT_SIGNING_KEY_PROD'], ['1A'], [1], 'APP_NAME', null]) {
        assert.throws(() => configVault({ allowedReferences }), /\[config-vault\] .*allowedReferences/, JSON.stringify(allowedReferences));
    }

    assert.throws(() => configVault({ allowedReferences: ['APP_KEY'] }), /a key can never be public/);
});

test('Laravel error formatting of a real multi-violation failure keeps the hint trigger and the override lines parse', (t) => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.FAKE_FAIL = '1';
    process.env.FAKE_FAIL_OUTPUT = '\n   ERROR  VITE_DSN -> DB_PASSWORD (encrypted) would be public in the bundle.  \n\n   ERROR  MIX_LABEL -> CI_TOKEN is neither exported nor allowed; it would be public in the bundle. Allow it with --allow-ref=CI_TOKEN if it is meant to be public.  \n';

    assert.throws(() => run({ env: 'local' }), /ERROR {2}VITE_DSN -> DB_PASSWORD \(encrypted\)[\s\S]*--allow-ref=CI_TOKEN if it is meant to be public\.\nAdd the name to public\.references in vault\/config\.json/);
});

test('a rejected vault signature gets the signature hint, other failures do not', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.FAKE_FAIL = '1';

    for (const [output, hint] of [
        ['  Vault: signature check failed (VAULT_SIGNATURE_MODE=enforce): environment "local" changed after it was signed; review the changes and run `config-vault sign local`.  ', 'The vault signature was rejected (VAULT_SIGNATURE_MODE=enforce): ask an admin to run `config-vault sign <env>` and commit vault/<env>.sig.'],
        ['  Vault: no trusted signing keys: VAULT_SIGNING_PUBLIC_KEYS is empty or invalid, so no signature can be verified.  ', 'VAULT_SIGNING_PUBLIC_KEYS in the build environment is empty or invalid: set it to comma-separated base64 Ed25519 public keys (`config-vault keys signing.key --public` prints one).'],
        ['  Vault: VAULT_SIGNING_PUBLIC_KEYS is invalid: item 1 is not base64 of 32 bytes (expected comma-separated base64 of 32-byte Ed25519 public keys).  ', 'VAULT_SIGNING_PUBLIC_KEYS in the build environment is empty or invalid: set it to comma-separated base64 Ed25519 public keys (`config-vault keys signing.key --public` prints one).'],
        ['  Vault: VAULT_SIGNATURE_MODE must be "off", "warn" or "enforce" (or unset).  ', 'VAULT_SIGNATURE_MODE in the build environment has an invalid value: use "off", "warn" or "enforce", or unset it.'],
    ]) {
        process.env.FAKE_FAIL_OUTPUT = output;
        assert.throws(() => run({ env: 'local' }), (error) => error.message.endsWith(`\n${hint}`) && error.message.includes(output.trim()) && error.message.split('\n').filter((line) => line === hint).length === 1);
    }

    process.env.FAKE_FAIL_OUTPUT = 'Vault: unknown environment "local".';
    assert.throws(() => run({ env: 'local' }), (error) => !error.message.includes('signature was rejected') && !error.message.includes('in the build environment'));
});

test('a failure mentioning --allow-ref= gets the allowedReferences hint, others do not', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.FAKE_FAIL = '1';
    process.env.FAKE_FAIL_OUTPUT = 'MIX_LABEL -> CI_TOKEN is neither exported nor allowed; Allow it with --allow-ref=CI_TOKEN if it is meant to be public';

    assert.throws(() => run({ env: 'local' }), /--allow-ref=CI_TOKEN if it is meant to be public\nAdd the name to public\.references in vault\/config\.json \(or to the allowedReferences option of configVault\(\) in vite\.config\) if it is meant to be public\.$/);

    process.env.FAKE_FAIL_OUTPUT = 'something else';
    assert.throws(() => run({ env: 'local' }), (error) => /something else$/.test(error.message) && !error.message.includes('allowedReferences'));
});

const overrideText = (name) => `[config-vault] ${name} is set by the environment and overrides the vault; that value will be public`;

test('warns once per overriding name, from PHP and from Vite env, sorted, without forwarding raw lines', (t) => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.MIX_Y = 'real';
    process.env.FAKE_JSON = '{"MIX_X":"1","MIX_Y":"2","VITE_OWN":"v"}';
    process.env.VITE_OWN = 'real';
    process.env.FAKE_STDERR = `${overrideText('MIX_Y')}\n${overrideText('MIX_X')}\n${overrideText('VITE_PHP')}\nunrelated line`;
    const warn = t.mock.method(console, 'warn', () => {});

    run({ env: 'local' });

    assert.deepEqual(warn.mock.calls.map((call) => call.arguments[0]), [
        '[config-vault] unrelated line',
        overrideText('MIX_X'),
        overrideText('MIX_Y'),
    ]);
});

test('names covered by a custom envPrefix are not warned about', (t) => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');
    process.env.MIX_Y = 'real';
    process.env.FAKE_JSON = '{"MIX_X":"1","MIX_Y":"2"}';
    process.env.FAKE_STDERR = overrideText('MIX_X');
    const warn = t.mock.method(console, 'warn', () => {});

    run({ env: 'local' }, 'production', { envPrefix: ['VITE_', 'MIX_'] });
    assert.equal(warn.mock.calls.length, 0);

    run({ env: 'local' }, 'production', { envPrefix: 'MIX_' });
    assert.equal(warn.mock.calls.length, 0);

    run({ env: 'local' }, 'production', { envPrefix: 'APP_' });
    assert.equal(warn.mock.calls.length, 2);
});

function readArgs() {
    return readFileSync(join(dir, 'args'), 'utf8').trim();
}
