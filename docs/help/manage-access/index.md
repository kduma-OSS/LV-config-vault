# Give teammates access with age or YubiKey

Use this workflow when teammates need to decrypt an environment locally. Teammates who only add or replace encrypted values need the environment's public key, which is already in the vault.

You need the Config Vault CLI and `age` on your `PATH`. For hardware-backed access, install `age-plugin-yubikey` and provision an age identity on your YubiKey using that plugin.

## Register an identity

For a configured YubiKey, run the following on the teammate's machine. Select a token with `--serial` or a slot with `--slot` if needed.

```bash
config-vault yubikey setup
config-vault yubikey status
```

Setup records the plugin identity for you and prints the public recipient. With a software identity, use `age-keygen` and add its private identity line to the Config Vault identities file. The default location is `~/.config/config-vault/identities.txt` on Unix, under `$XDG_CONFIG_HOME/config-vault/` when set, or under `%APPDATA%\config-vault\` on Windows when neither higher-priority directory applies. Use permissions `0600` on Unix and restrict the Windows file to your account. Share only the recipient, such as an `age1…` or `age1yubikey1…` string.

## Manage named access

Run these commands from the project as an operator with access to the current private key. Set `TEAM_RECIPIENT`, `BACKUP_RECIPIENT`, and `NEW_RECIPIENT` to the respective public recipients before using the recipes.

```bash
# Run init once for an environment with no recipients manifest.
config-vault access init production "team=$TEAM_RECIPIENT" "backup=$BACKUP_RECIPIENT"
config-vault access list production

# Add a recipient to an already managed environment.
config-vault access add production teammate "$NEW_RECIPIENT"
```

Read the complete destination list before confirming. Commit the resulting `vault/production.decrypt.key.age` and `vault/production.recipients.json` together, plus the public key if the environment was just created. If an existing plain private key is present, wrapping keeps that local file. Keep the plain private key outside Git.

For an unmanaged environment, you can also use `keys --rewrap` with one `--wrap-age` per recipient. Supply the entire desired list, including a recovery identity, each time.

When the environment is signed, changing its recipients or rewrapping its managed envelope can make `vault/production.sig` stale. Review the changes and [sign the environment again](../sign-a-vault/index.md) before committing the updated files.

## Manage access to the signing key

Use `signing.key` in place of the environment name to manage the signing key's own recipients. Set `SIGNER_RECIPIENT` and `BACKUP_SIGNER_RECIPIENT` to public age recipients for your authorized signers.

```bash
config-vault access init signing.key "signer=$SIGNER_RECIPIENT" "backup=$BACKUP_SIGNER_RECIPIENT"
config-vault access list signing.key
```

Review the complete list at the prompt. Commit `vault/signing.key.age`, `vault/signing.key.recipients.json`, and its separate signature `vault/signing.key.recipients.signature` together. With `VAULT_SIGNING_PUBLIC_KEYS` set, `access list signing.key` also checks that recipient-list signature against the trusted keys.

## Verify access

After receiving the updated vault, the teammate should run `config-vault check production --decrypt` using their own identity. With a YubiKey, follow its PIN and touch prompts if required. A successful check confirms the CLI can use a private key that matches the vault. Check on a machine with only the intended identity available to confirm the envelope path specifically.

The Laravel runtime uses its own [non-interactive key source](../load-in-laravel/index.md#supply-the-runtime-key). See [Rotate keys and recover access](../rotate-keys/index.md) when replacing a lost device or responding to a compromise.
