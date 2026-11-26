// Vite plugin: makes the plain VITE_* / MIX_* entries of the config vault available as import.meta.env.*.
// Vite reads its env at build time from .env* files and the process env, never from the PHP vault, so this
// asks `php artisan vault:export` for the matching entries and inlines them with `define`.
// Real env and .env files win over the vault, exactly like at runtime (their value is the one inlined). The plugin never touches
// Vite's envPrefix, so no other .env/process variable becomes client-visible. Without a vault it does nothing (and never runs PHP).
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

            // every exported name is inlined: the value of .env*/process env if Vite has the name, else the vault value
            const define = {};

            for (const [name, value] of Object.entries(values)) {
                define[`import.meta.env.${name}`] = JSON.stringify(name in all ? all[name] : value);
            }

            return { define };
        },
    };
}
