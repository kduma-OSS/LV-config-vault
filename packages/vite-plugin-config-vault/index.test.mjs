// npm test (in the monorepo root or in packages/vite-plugin-config-vault)
import assert from 'node:assert/strict';
import { chmodSync, readFileSync, mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';
import { build } from 'vite';
import configVault from './index.js';

let dir;
const saved = { ...process.env };

// a fake "php": records its arguments and prints $FAKE_JSON (or fails with $FAKE_FAIL)
const fakePhp = () => {
    const file = join(dir, 'fake-php');
    writeFileSync(file, '#!/bin/sh\necho "$@" > "$(dirname "$0")/args"\nif [ -n "$FAKE_FAIL" ]; then echo "boom" >&2; exit 3; fi\nprintf "%s" "$FAKE_JSON"\n');
    chmodSync(file, 0o755);

    return file;
};
const run = (options = {}, mode = 'production', userConfig = {}) => configVault({ php: fakePhp(), cwd: dir, ...options }).config({ root: dir, ...userConfig }, { mode });

beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'config-vault-'));
    for (const key of ['APP_ENV', 'VAULT_VARIANT', 'VITE_OWN', 'VITE_API_URL', 'VAULT_LOADED', 'OTHER', 'FAKE_FAIL']) delete process.env[key];
    process.env.FAKE_JSON = '{"VITE_TITLE":"Hello \\"w\\"","VITE_OWN":"vault","MIX_X":"1"}';
});
afterEach(() => {
    rmSync(dir, { recursive: true, force: true });
    for (const key of Object.keys(process.env)) if (!(key in saved)) delete process.env[key];
    Object.assign(process.env, saved);
});

test('is a no-op without a vault and never runs php', () => {
    assert.equal(run({ php: '/nonexistent/php', env: 'local' }), undefined);
});

test('is a no-op with a warning when APP_ENV is unknown', () => {
    mkdirSync(join(dir, 'vault'));
    writeFileSync(join(dir, 'vault', 'local.env'), 'VITE_TITLE=x\n');

    assert.equal(run(), undefined);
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
        'artisan vault:export local --variant=web --only=VITE_ --only=MIX_ --format=json',
    );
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

    assert.equal(run({ php: '/nonexistent/php', env: 'local', prefixes: [] }), undefined);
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

function readArgs() {
    return readFileSync(join(dir, 'args'), 'utf8').trim();
}
