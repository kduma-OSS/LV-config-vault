// Vite plugin: makes the plain VITE_* / MIX_* entries of the config vault available as import.meta.env.*.
// Vite reads its env at build time from .env* files and the process env, never from the PHP vault, so this
// asks `php artisan vault:export` for the matching entries and inlines them with `define`.
// Real env and .env files win over the vault, exactly like at runtime (their prefixes are added to Vite's envPrefix so such values stay exposed). Without a vault it does nothing (and never runs PHP).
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
    const prefixes = options.prefixes ?? ['VITE_', 'MIX_'];

    return {
        name: 'config-vault',

        config(userConfig, { mode }) {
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

            // names Vite already has (.env files, process env) keep their value
            const own = { ...loadEnv(mode, root, prefixes), ...process.env };
            const define = {};

            for (const [name, value] of Object.entries(values)) {
                if (!(name in own)) {
                    define[`import.meta.env.${name}`] = JSON.stringify(value);
                }
            }

            // Vite exposes only envPrefix-prefixed names of .env/process env (default VITE_). A MIX_* name that env
            // overrides is not defined above, so its prefix has to be exposed too (merged with the user's prefixes).
            const envPrefix = [...new Set([...[userConfig.envPrefix ?? 'VITE_'].flat(), ...prefixes])];

            return { define, envPrefix };
        },
    };
}
