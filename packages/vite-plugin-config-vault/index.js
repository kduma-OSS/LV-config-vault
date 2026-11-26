// Vite plugin: makes the plain VITE_* / MIX_* entries of the config vault available as import.meta.env.*.
// Vite reads its env at build time from .env* files and the process env, never from the PHP vault, so this
// asks `php artisan vault:export` for the matching entries and inlines them with `define`.
// Real env and .env files win over the vault, exactly like at runtime (their value is the one inlined). "Win" is judged against the
// env Vite itself loads (its envDir, or the process env only for envDir/envFile false), while APP_ENV / VAULT_VARIANT are read from the
// Laravel root. Names listed in process.env.VAULT_LOADED (set by a PHP process that booted the vault and spawned this build) are
// inherited vault values, never overrides. The plugin never touches Vite's envPrefix, so no other .env/process variable becomes
// client-visible. Without a vault, or with an empty `prefixes` list, it does nothing (and never runs PHP).
import { execFileSync } from 'node:child_process';
import { readdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { loadEnv } from 'vite';

const hasVault = (dir) => {
    try {
        return readdirSync(dir).some((file) => file.endsWith('.env') || file.endsWith('.public.key'));
    } catch {
        return false;
    }
};

export default function configVault(options = {}) {
    const prefixes = options.prefixes === undefined ? ['VITE_', 'MIX_'] : options.prefixes;

    if (!Array.isArray(prefixes) || prefixes.some((prefix) => typeof prefix !== 'string' || prefix === '')) {
        throw new Error('[config-vault] the "prefixes" option must be an array of non-empty strings.');
    }

    return {
        name: 'config-vault',

        config(userConfig, { mode }) {
            // no prefixes means nothing to inline; without --only artisan would export every vault name
            if (prefixes.length === 0) {
                return;
            }

            const root = resolve(options.cwd ?? userConfig.root ?? process.cwd());

            if (!hasVault(resolve(root, 'vault'))) {
                return;
            }

            // loadEnv with an empty prefix returns .env* files merged with the process env (the process env wins)
            const all = loadEnv(mode, root, '');
            const env = options.env ?? all.APP_ENV;
            const variant = options.variant ?? all.VAULT_VARIANT;

            if (!env) {
                console.warn('[config-vault] vault/ found but APP_ENV is not set; VITE_*/MIX_* values from the vault are skipped.');

                return;
            }

            const args = [
                options.artisan ?? 'artisan',
                'vault:export',
                env,
                ...(variant ? [`--variant=${variant}`] : []),
                ...prefixes.map((prefix) => `--only=${prefix}`),
                '--format=json',
            ];
            const php = options.php ?? process.env.PHP_BINARY ?? 'php';
            let values;

            try {
                const stdout = execFileSync(php, args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
                values = JSON.parse(stdout);
            } catch (error) {
                const output = [error.stderr, error.stdout].filter((part) => typeof part === 'string' && part.trim() !== '').join('\n').trim();

                throw new Error(`[config-vault] ${php} ${args.join(' ')} failed${output ? `:\n${output}` : ` (${error.message})`}`, { cause: error });
            }

            // the env Vite itself sees: its envDir (default: its root), or only the process env for envDir/envFile false
            const viteRoot = resolve(userConfig.root ?? process.cwd());
            const envDir = userConfig.envFile === false || userConfig.envDir === false ? false : resolve(viteRoot, userConfig.envDir ?? '.');
            const viteEnv = loadEnv(mode, envDir, '');
            // names a PHP parent process loaded from the vault into its environment are inherited vault values, not overrides
            const inherited = new Set((process.env.VAULT_LOADED ?? '').split(',').map((name) => name.trim()).filter(Boolean));

            // every exported name is inlined: the value of .env*/process env if Vite has the name, else the vault value
            const define = {};

            for (const [name, value] of Object.entries(values)) {
                define[`import.meta.env.${name}`] = JSON.stringify(name in viteEnv && !inherited.has(name) ? viteEnv[name] : value);
            }

            return { define };
        },
    };
}
