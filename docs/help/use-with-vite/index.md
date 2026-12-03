# Use public vault values in Vite

Add public vault entries to a frontend bundle as `import.meta.env` values. You need a Vite project with a working Laravel vault integration and PHP available during the build. Choose values that are safe for anyone who downloads the bundle.

## Install and configure the plugin

Add the package scope to your project's `.npmrc`.

```ini
@kduma:registry=https://oss-registry.duma.dev/npm/
```

```bash
npm install --save-dev @kduma/vite-plugin-config-vault
```

For a minimal setup, use the following `vite.config.js`. In an existing config, add `configVault()` alongside your other plugin entries.

```js
import { defineConfig } from 'vite';
import configVault from '@kduma/vite-plugin-config-vault';

export default defineConfig({
    plugins: [configVault()],
});
```

The vault exports `VITE_` and `MIX_` prefixes by default. To change the set, configure `public.prefixes` in `vault/config.json`. The configured list replaces the defaults. Use `public.references` to allow a public entry to reference an exact name that is intentionally safe to use in a public value. The referenced name is only exported if it also matches the export rules.

## Check what the browser receives

```bash
php artisan vault:set dev VITE_APP_TITLE 'Example dev' --plain
php artisan vault:export dev --public --strict --format=json
APP_ENV=dev npm run build
```

Use `import.meta.env.VITE_APP_TITLE` in your frontend. Set `VAULT_VARIANT` for a variant build. The strict export fails when a selected value is encrypted or resolves a disallowed reference. A key permitted as a reference must still resolve to a public-safe value.

Environment variables and Vite dotenv files can override vault values. Vite expands its own dotenv values separately, so inspect those overrides and their references before publishing a build. The plugin reports overrides for names it handles outside Vite's own exposed prefixes. If the build fails, rerun the strict export for the same environment and variant and follow its error message.

## Require a verified vault in the build

For [signed vaults](../sign-a-vault/index.md), supply `VAULT_SIGNING_PUBLIC_KEYS` and `VAULT_SIGNATURE_MODE=enforce` in the build process environment from trusted CI settings. Vite then passes `--require-signature` to Artisan, and the export fails if the signature cannot be verified. Set `requireSignature: true` in the plugin to request the same check regardless of the mode. Use a Laravel Config Vault package that supports `--require-signature`.

[Vite plugin options and precedence](../../../packages/vite-plugin-config-vault/README.md#usage)
