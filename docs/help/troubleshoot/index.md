# Diagnose common problems

Run `config-vault check` from the project first. In Laravel, `php artisan vault:check` provides the same starting point. Check which vault and environment you are using with `config-vault show dev`, replacing `dev` with the affected environment. Inspect the reported layers before changing any values.

| Symptom | What to check |
| --- | --- |
| A value is missing or different at runtime | Check `APP_ENV`, `VAULT_VARIANT`, and the reported layer. Look for disabled definitions, real environment values or empty dotenv entries, and stale Laravel configuration caches. |
| Artisan commands work but the application never loads the vault | Confirm the boot hook was registered in `bootstrap/app.php`, the application has a `vault/` directory, and the cache corresponds to the active environment. |
| Decryption fails | Run `config-vault check dev --decrypt`. Verify the old or current key matches the vault checkout, and check whether a higher-priority environment variable or command supplies another key. In Laravel, verify a runtime key source separately from the CLI's age identities. |
| An age envelope or recipient manifest does not match | Review both files and the recipient changes in Git. Repair supported mismatches with interactive `config-vault access sync`. If the repair changes a signed environment, review and sign it again. See [recovery after a failure](../rotate-keys/index.md#recover-after-a-failure). |
| A vault signature is missing, stale, untrusted, or invalid | Run `config-vault verify dev` or `php artisan vault:verify dev` with the trusted public keys from CI or deployment configuration. Review the vault changes and follow [Sign a vault](../sign-a-vault/index.md) before issuing a replacement signature. |
| The browser editor stops working after a refresh | Restart `config-vault edit` and use the newly printed one-time URL. If the editor reports a save conflict, use its **Reload** button and review the replayed queue. |
| The layout is read-only | Inspect the reason. Symbolic links, duplicate entries, or multiline values can prevent an editor from rewriting a layer. Resolve the underlying file issue before retrying a structure edit. |
| The terminal UI refuses to open or looks broken | Use an interactive POSIX terminal with `stty`. Enlarge it to at least 40 columns by 10 rows. If a killed process left your terminal in an unusable state, run `stty sane`. |
| A public Vite build fails or shows an unexpected value | Run `php artisan vault:export dev --public --strict --format=json` for the build's environment and variant. Fix encrypted public entries or disallowed references and inspect Vite's dotenv and process overrides. |

After fixing the cause, repeat the original check or operation. For a deployment issue, rerun the [preflight](../deploy-a-vault/index.md#preflight-the-deploy) before activating new configuration.
