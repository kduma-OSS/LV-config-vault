# Validate, export, and deploy a vault

Separate checks that any CI job can run from checks that need production private keys. You need the Config Vault CLI or the Laravel Artisan integration, plus an explicit environment name for deployment.

## Validate in CI

```bash
config-vault check
# Laravel projects can use the matching Artisan command:
php artisan vault:check
```

These commands report consistency problems without resolving a private key. For a Laravel project with a Vite build, run a strict public export for the build's environment where appropriate. A build that boots Laravel and only needs public values can set `VAULT_SKIP_ENCRYPTED=1`. Do not use that setting when caching production configuration.

For [signed vaults](../sign-a-vault/index.md), also run `config-vault verify` or `php artisan vault:verify` with `VAULT_SIGNING_PUBLIC_KEYS` supplied by CI. Run the check against the merged commit on the main branch as well as on pull requests. Combining changes to shared files can leave the merged vault with a stale signature.

## Preflight the deploy

Provide the environment's runtime key through your deployment secret store, set `APP_ENV`, and set `VAULT_VARIANT` on hosts that use a variant. Check from the deployment directory with the same environment and key source the app will use.

For a signed deployment, set `VAULT_SIGNATURE_MODE=enforce` and `VAULT_SIGNING_PUBLIC_KEYS` in the process environment from trusted deployment settings. Run the decryption preflight before rebuilding the cache. With enforcement enabled, a rejected signature stops the preflight before the cache is touched.

```bash
php artisan vault:check production --decrypt
php artisan config:cache
```

Pass `--variant=worker` to the check when targeting that variant explicitly. For a non-Laravel deployment, use `config-vault check production --decrypt` before activating the new configuration. The key-aware check verifies decryptability of the targeted values, including disabled entries. Use `verify` for a signature check with only the public signing keys.

Continue deployment only after the preflight succeeds. Laravel's resulting `bootstrap/cache/config.php` can contain decrypted values. Keep the cache out of source control and public artifacts, and protect it like any other file holding secrets.

## Export values deliberately

Use `--format=dotenv` for resolved dotenv or `--format=json` for a JSON object. The standard export can decrypt values. Use `--output` to write directly to a secure path rather than stdout and avoid logging it. Choose an existing private destination directory outside the web root, Git, and build artifacts.

```bash
umask 077
export_dir=$(mktemp -d)
config-vault export dev --format=dotenv --output="$export_dir/dev.env"
config-vault export dev --format=json --output="$export_dir/dev.json"
```

Use `--variant=worker` for a variant export or `--only=APP_` to select a prefix. Treat these temporary files as secrets and remove them when finished. For a frontend bundle use the [strict public export](../use-with-vite/index.md#check-what-the-browser-receives), which skips decryption and enforces public prefixes and references.
