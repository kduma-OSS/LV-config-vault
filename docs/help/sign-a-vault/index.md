# Sign a vault

Sign a vault environment with a separate Ed25519 key and commit its `vault/{env}.sig`. Successful verification proves that a trusted key signed the environment’s current configuration, including its encrypted values.

Use a Config Vault CLI that provides `sign` and `verify`, and start from a project with an existing vault.

## What the signature covers

Each manifest is bound to its environment name and includes the parsed entries in `vault/default.env`, `vault/{env}.env`, and every `vault/{env}.{variant}.env`. It also covers `vault/config.json`, the environment’s public encryption key `vault/{env}.public.key`, and its recipients manifest `vault/{env}.recipients.json`.

A change to a parsed value, an added or removed definition, or a change to any covered file can make the signature stale. Disabling or enabling a definition changes the set of parsed entries. An environment key rotation or a rewrap that updates its recipients manifest also requires re-signing. A change to shared `default.env` values or `config.json` affects every environment.

Layout edits in the layer files preserve the signature when the parsed definitions stay the same. This includes comments, sections, headings, descriptions, and moving entries with different names.

## 1. Create the signing key

From the project root, generate an Ed25519 signing key. Keep the git-ignored private key at `vault/signing.key` on the signing machine.

```bash
config-vault keys signing.key
```

To store the key only in an age envelope at `vault/signing.key.age`, use this command instead. Set `SIGNING_AGE_RECIPIENT` to the recipient printed by `config-vault yubikey setup` or to another age recipient whose identity you control. The matching identity is required to read the envelope.

```bash
config-vault keys signing.key --wrap-age="$SIGNING_AGE_RECIPIENT"
```

See [Manage access](../manage-access/index.md) for age identities, YubiKey setup, and named signing-key recipients.

## 2. Configure the trusted public keys

Print only the base64 public key. With a wrapped key, this may prompt you to unlock the matching age identity.

```bash
config-vault keys signing.key --public
```

Configure that value in `VAULT_SIGNING_PUBLIC_KEYS` on your signing machine, CI, and deployment hosts. Use the runtime environment or your deployment and CI settings outside the repository. Supply multiple public keys as a comma-separated list. Keep the private signing key with the signer.

## 3. Review and sign the vault changes

Review tracked changes, staged changes, and any new files under `vault/` before signing. Use your environment name in place of `production`.

```bash
git status --short -- vault/
git diff -- vault/
git diff --cached -- vault/
config-vault sign production
```

Run the following command when shared inputs change or when you want to sign every environment.

```bash
config-vault sign --all
```

Signing runs the vault checks and refuses to sign when they report problems. Fix the reported issues before retrying. With `VAULT_SIGNING_PUBLIC_KEYS` set, the command verifies the existing signatures before signing. Otherwise it reports their file-based status as unverified.

You can also sign from the [terminal editor](../edit-in-the-terminal/index.md) or the [browser editor](../edit-in-the-browser/index.md).

## 4. Verify and commit the signed release

Verify the updated environment with the trusted public keys set. Omit the environment to check every environment.

```bash
config-vault verify production
config-vault verify
```

Stage the reviewed vault changes and their matching `.sig` files in the same commit. Run `config-vault verify` in CI against the merge result or main branch, where combined changes to shared layers can make signatures stale. Laravel projects can use `php artisan vault:verify`. These commands ignore `VAULT_SIGNATURE_MODE`, need only the public keys, and fail when any selected environment fails verification.

## Set the deployment verification policy

Set `VAULT_SIGNATURE_MODE` in the deployment environment.

- `off` skips the boot-time signature check. This is the default when the mode is unset or blank.
- `warn` warns on a failed verification or missing or invalid trusted keys, then continues loading.
- `enforce` requires a valid signature from a trusted key. A failed verification or an empty or invalid trusted key list prevents loading.

For Laravel with cached configuration, checking occurs when `php artisan config:cache` builds the cache. See [Deploy a vault](../deploy-a-vault/index.md).

## Read verification results

`Valid` means a trusted key verifies the current manifest. For other results, check the following.

- `Missing` means the `.sig` file is absent. Review and sign the environment, then commit the file.
- `Stale` means verification failed and the recorded manifest hash differs from the current manifest. Review what changed and sign the current state.
- `Untrusted` means verification failed, the hash matches, and the file names no trusted key ID. Confirm the intended signing key through your trusted configuration before updating the public key list.
- `Invalid` means the signature or environment could not be read or parsed, or verification failed with a matching hash and a claimed trusted key ID. Inspect the files and restore or re-sign the reviewed state.

The recorded hash and key IDs help diagnose failures. Verification tries each signature against every trusted public key.

## Replace the signing key

For a stored plain key, run `config-vault keys signing.key --force`. For an unmanaged age envelope, repeat `--wrap-age` for each recipient to keep the new key wrapped. If you manage access through `vault/signing.key.recipients.json`, the command uses that list and asks you to confirm it. If `VAULT_SIGNING_KEY` or `VAULT_SIGNING_KEY_COMMAND` is set, clear it or point it at the new key before signing.

For an existing age-wrapped key with one unmanaged recipient, run the following on the signing machine.

```bash
config-vault keys signing.key --force --wrap-age="$SIGNING_AGE_RECIPIENT"
config-vault keys signing.key --public
```

1. Add the new public key alongside the old one in `VAULT_SIGNING_PUBLIC_KEYS`. Deploy the combined setting to all verifiers before deploying the new signatures.
2. Review the vault and sign every environment with the new key. Set `NEW_SIGNING_PUBLIC_KEY` to the base64 key printed by `config-vault keys signing.key --public`. Verify against that key alone to make sure each environment will pass after you retire the old key.

   ```bash
   config-vault sign --all
   config-vault verify --public-key="$NEW_SIGNING_PUBLIC_KEY"
   ```

3. Commit and deploy the updated signatures everywhere. If managed signing-key access updated the envelope and recipient files, commit `vault/signing.key.age`, `vault/signing.key.recipients.json`, and `vault/signing.key.recipients.signature` together.
4. Remove the old public key only after every running release verifies with the new key.

If the old key is compromised, remove it from the trusted list immediately. Enforcing hosts can reject the vault until you deploy a release signed by a trusted replacement.
