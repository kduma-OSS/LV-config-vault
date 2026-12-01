// Vite plugin: makes the plain public entries of the config vault (public.prefixes in vault/config.json, default VITE_ and MIX_) available as import.meta.env.*.
// vault/config.json is the source of truth for the public prefixes and allowed references. By default (no `prefixes` option) no --only is sent and the
// vault decides; an explicit `prefixes` is sent as --only and can only narrow it (PHP fails for a prefix that is not public in the vault).
// `allowedReferences` adds to public.references.
// Vite reads its env at build time from .env* files and the process env, never from the PHP vault, so this
// asks `php artisan vault:export` for the public entries and inlines them with `define`.
// Real env and .env files win over the vault, exactly like at runtime (their value is the one inlined). "Win" is judged against the
// env Vite itself loads (its envDir, or the process env only for envDir/envFile false), while APP_ENV / VAULT_VARIANT are read from the
// Laravel root. Names listed in process.env.VAULT_LOADED (set by a PHP process that booted the vault and spawned this build) are
// inherited vault values, not real env: they are deleted from process.env as soon as the plugin is created (so the rest of vite.config and
// other plugins' factories see a clean env) and again at the start of config() (Vite loads its env only after the config hooks), always,
// also for empty `prefixes` and without a vault/ directory.
// config() always (also for empty `prefixes` and without a vault/ directory) returns `server.fs.deny` with <Laravel root>/vault/** added, so
// the dev server never serves the vault files (private keys, *.env). Returning a deny list replaces Vite's default one, so the defaults are
// repeated. The plugin never touches Vite's envPrefix, so no other .env/process variable
// becomes client-visible. It always runs `vault:export --public --strict` (--strict makes an older Laravel package without strict public mode fail instead of exporting non-strictly): nothing is decrypted, encrypted entries (or references to them) fail the
// build. The export is strict: a public entry may reference via ${VAR} only names that are exported themselves or listed in the
// `allowedReferences` option (passed as --allow-ref=NAME; exact names, never keys). A name whose value comes from the environment (PHP's, or
// Vite's own env / .env, which win) overrides the vault and is public: one console.warn per such name, except names Vite exposes anyway
// through its envPrefix. Other stderr lines of PHP are forwarded to console.warn (names only, never values).
// With VAULT_SIGNATURE_MODE=enforce (trimmed, case-insensitive) in the process env, else in the .env files this build reads (the same loadEnv result as APP_ENV) or the `requireSignature: true` option it also passes
// --require-signature, so a PHP package too old to know signatures fails the build ("option does not exist") instead of exporting unchecked.
// Without a vault, or with an explicit empty `prefixes` list, it does not run PHP.
import { spawnSync } from 'node:child_process';
import { readdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { loadEnv } from 'vite';

// Vite 7 default server.fs.deny. A user-provided list replaces it (mergeWithDefaults), and a list returned by a plugin is appended to the user's
// (mergeConfig concatenates arrays), so the defaults must be returned explicitly. Patterns without '/' are matched as **/pattern against absolute paths.
const defaultDeny = ['.env', '.env.*', '*.{crt,pem}', '**/.git/**'];

const globEscape = (path) => path.replace(/\\/g, '/').replace(/[*?[\]{}()!+@|]/g, '\\$&');

// names a PHP parent process loaded from the vault are not real env: keep Vite from exposing them
const dropInherited = () => {
    for (const name of (process.env.VAULT_LOADED ?? '').split(',')) {
        if (name.trim() !== '') {
            delete process.env[name.trim()];
        }
    }
};

const hasVault = (dir) => {
    try {
        return readdirSync(dir).some((file) => file.endsWith('.env') || file.endsWith('.public.key'));
    } catch {
        return false;
    }
};

const keyName = /^(APP_KEY|APP_PREVIOUS_KEYS|VAULT_DECRYPTION_KEY(_.*)?|VAULT_SIGNING_KEY(_.*)?)$/;
// Stable parts of the messages of VaultException::signatureRejected / noTrustedKeys / invalidTrustedKeys / invalidSignatureMode,
// one hint each: a rejected signature, a bad trust anchor and a bad mode need different fixes.
const signatureHints = [
    [/signature check failed \(VAULT_SIGNATURE_MODE=enforce\)/, 'The vault signature was rejected (VAULT_SIGNATURE_MODE=enforce): ask an admin to run `config-vault sign <env>` and commit vault/<env>.sig.'],
    [/no trusted signing keys|VAULT_SIGNING_PUBLIC_KEYS is invalid/, 'VAULT_SIGNING_PUBLIC_KEYS in the build environment is empty or invalid: set it to comma-separated base64 Ed25519 public keys (`config-vault keys signing.key --public` prints one).'],
    [/VAULT_SIGNATURE_MODE must be/, 'VAULT_SIGNATURE_MODE in the build environment has an invalid value: use "off", "warn" or "enforce", or unset it.'],
];
const oldPackageHint = 'The Laravel package is too old for this plugin: update kduma/laravel-config-vault (strict public export, --allow-ref).';
const oldSignaturePackageHint = 'The installed kduma/laravel-config-vault is too old to verify signatures; update it.';
const overrideLine = /^\[config-vault\] ([A-Za-z0-9_.]+) is set by the environment and overrides the vault; that value will be public$/;

export default function configVault(options = {}) {
    // undefined: the vault decides (public.prefixes in vault/config.json, default VITE_ and MIX_), no --only is sent.
    // An explicit list is sent as --only and can only narrow it: PHP rejects a prefix that is not public in the vault.
    const prefixes = options.prefixes;

    if (prefixes !== undefined && (!Array.isArray(prefixes) || prefixes.some((prefix) => typeof prefix !== 'string' || prefix === ''))) {
        throw new Error('[config-vault] the "prefixes" option must be an array of non-empty strings.');
    }

    const allowed = options.allowedReferences === undefined ? [] : options.allowedReferences;

    if (!Array.isArray(allowed)) {
        throw new Error('[config-vault] the "allowedReferences" option must be an array of names.');
    }

    for (const name of allowed) {
        if (typeof name !== 'string' || !/^[A-Za-z_][A-Za-z0-9_.]*$/.test(name)) {
            throw new Error(`[config-vault] invalid allowedReferences entry ${JSON.stringify(name)}: exact names only (letters, digits, "_" and "."), no wildcards.`);
        }

        if (keyName.test(name)) {
            throw new Error(`[config-vault] allowedReferences cannot contain ${name}: a key can never be public.`);
        }
    }

    const requireSignature = options.requireSignature === undefined ? false : options.requireSignature;

    if (typeof requireSignature !== 'boolean') {
        throw new Error('[config-vault] the "requireSignature" option must be a boolean.');
    }

    dropInherited();

    return {
        name: 'config-vault',

        config(userConfig, { mode }) {
            dropInherited();

            const root = resolve(options.cwd ?? userConfig.root ?? process.cwd());

            // the dev server must not serve the vault directory (private keys, *.env); mergeConfig appends this to the user's list
            const userDeny = userConfig.server?.fs?.deny;
            const deny = [...defaultDeny, `${globEscape(resolve(root, 'vault'))}/**`].filter((pattern) => !(Array.isArray(userDeny) && userDeny.includes(pattern)));
            const security = { server: { fs: { deny } } };

            // an explicit empty list means nothing to inline (without --only the vault's own public prefixes would be exported)
            if (prefixes !== undefined && prefixes.length === 0) {
                return security;
            }

            if (!hasVault(resolve(root, 'vault'))) {
                return security;
            }

            // loadEnv with an empty prefix returns .env* files merged with the process env (the process env wins)
            const all = loadEnv(mode, root, '');
            const env = options.env ?? all.APP_ENV;
            const variant = options.variant ?? all.VAULT_VARIANT;

            if (!env) {
                console.warn('[config-vault] vault/ found but APP_ENV is not set; public values from the vault are skipped.');

                return security;
            }

            const args = [
                options.artisan ?? 'artisan',
                'vault:export',
                env,
                ...(variant ? [`--variant=${variant}`] : []),
                '--public',
                '--strict', // an older kduma/laravel-config-vault does not know it and fails closed instead of exporting non-strictly
                // an older package knows --strict but not signatures: without this flag it would export although VAULT_SIGNATURE_MODE=enforce asks for a check
                ...(requireSignature || String(process.env.VAULT_SIGNATURE_MODE ?? all.VAULT_SIGNATURE_MODE ?? '').trim().toLowerCase() === 'enforce' ? ['--require-signature'] : []),
                ...allowed.map((name) => `--allow-ref=${name}`),
                ...(prefixes ?? []).map((prefix) => `--only=${prefix}`),
                '--format=json',
            ];
            const php = options.php ?? process.env.PHP_BINARY ?? 'php';
            const result = spawnSync(php, args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });

            if (result.error || result.status !== 0) {
                const output = [result.stderr, result.stdout].filter((part) => typeof part === 'string' && part.trim() !== '').join('\n').trim();
                const cause = result.error ?? new Error(`exit status ${result.status ?? `signal ${result.signal}`}`);

                const hints = [];

                if (output.includes('--allow-ref=')) {
                    hints.push('Add the name to public.references in vault/config.json (or to the allowedReferences option of configVault() in vite.config) if it is meant to be public.');
                }

                // Symfony: The "--strict" option does not exist. (an older PHP package that only has the non-strict --public)
                if (/"--strict" option does not exist/.test(output)) {
                    hints.push(oldPackageHint);
                }

                // Symfony: The "--require-signature" option does not exist. (a package that predates signed vaults would export without checking)
                if (/"--require-signature" option does not exist/.test(output)) {
                    hints.push(oldSignaturePackageHint);
                }

                for (const [pattern, hint] of signatureHints) {
                    if (pattern.test(output)) {
                        hints.push(hint);
                    }
                }

                const hint = hints.map((line) => `\n${line}`).join('');

                throw new Error(`[config-vault] ${php} ${args.join(' ')} failed${output ? `:\n${output}` : ` (${cause.message})`}${hint}`, { cause });
            }

            let values;

            try {
                values = JSON.parse(result.stdout);
            } catch (error) {
                throw new Error(`[config-vault] ${php} ${args.join(' ')} did not return valid JSON (${error.message})`, { cause: error });
            }

            const overrides = new Set();

            for (const line of (result.stderr ?? '').split(/\r?\n/)) {
                const override = overrideLine.exec(line);

                if (override) {
                    overrides.add(override[1]);
                } else if (line.trim() !== '') {
                    console.warn(line.startsWith('[config-vault] ') ? line : `[config-vault] ${line}`);
                }
            }

            // the env Vite itself sees: its envDir (default: its root), or only the process env for envDir/envFile false
            const viteRoot = resolve(userConfig.root ?? process.cwd());
            const envDir = userConfig.envFile === false || userConfig.envDir === false ? false : resolve(viteRoot, userConfig.envDir ?? '.');
            const viteEnv = loadEnv(mode, envDir, '');

            // every exported name is inlined: the value of .env*/process env if Vite has the name, else the vault value
            const define = {};

            for (const [name, value] of Object.entries(values)) {
                if (name in viteEnv) {
                    overrides.add(name);
                }

                define[`import.meta.env.${name}`] = JSON.stringify(name in viteEnv ? viteEnv[name] : value);
            }

            // Vite exposes names under its envPrefix itself: warning about every VITE_* in .env would only be noise
            const envPrefix = [userConfig.envPrefix ?? 'VITE_'].flat();

            for (const name of [...overrides].filter((name) => !envPrefix.some((prefix) => name.startsWith(prefix))).sort()) {
                console.warn(`[config-vault] ${name} is set by the environment and overrides the vault; that value will be public`);
            }

            return { ...security, define };
        },
    };
}
