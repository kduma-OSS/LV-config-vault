# Rotate keys and recover access

Use this guide when you need a new key pair, a device is lost, a key may have leaked, or a merge left an age envelope out of sync. Work on a clean checkout or preserve any unrelated changes before proceeding. You need an independent way to resolve the old private key to re-encrypt existing values.

## Choose the operation

| Situation | Operation |
| --- | --- |
| Add or remove someone in an environment managed by named recipients | `config-vault access add` or `config-vault access remove`. The same environment key is wrapped for the resulting list. |
| Replace the recipient list on an unmanaged age envelope | `config-vault keys production --rewrap --wrap-age=…` with one option per retained recipient. |
| A recipient device or the private key may be compromised | Remove the affected recipient from the active list and rotate the environment key. Rotate the underlying service credentials if the old values could have been read from Git history. |

For example, `config-vault access remove production teammate` removes the named recipient from future copies of the envelope. Older commits still carry their older envelope. Keep a verified backup recipient before removing access, and use that identity for the rotation if required.

## Rotate and deploy

1. Resolve the old key using a remaining identity, the deployment secret store, or a secure backup. Check the existing vault before issuing the rotation.

   ```bash
   config-vault check production --decrypt
   config-vault keys production --rotate
   ```

   For a managed environment, the prompted list comes from the recipients manifest. For an unmanaged wrapped environment, pass `--wrap-age` for every retained recipient. Protect the new private key when the command prints it.
2. Review the rotated vault. If the environment is signed, run `config-vault sign production` and `config-vault verify production` before the decryption preflight. Point any local key source that still returns the old key at the new key, then run `config-vault check production --decrypt`. Repeat it with `--variant` for each deployed variant. Commit the changed layer files, public key, envelope, recipients manifest, and `.sig` as applicable. Recheck other branches after rebasing so they cannot reintroduce old ciphertext.
3. Pause automatic deployment before the commit can go live. Put the new private key in each server's key source first, then deploy the matching vault and rebuild Laravel's configuration cache. See [Validate, export, and deploy a vault](../deploy-a-vault/index.md).

## Recover after a failure

- If the manifest hash and envelope disagree, review the recipient list and its Git history. Use `config-vault access sync production` interactively to rewrap for the reviewed list, then rerun `config-vault check`.
- If a write failed partway through rotation, retain all backup files and review the CLI's recovery instructions. Restore the matching pre-rotation layers, public key, and private key from your saved checkout and key backup before retrying. A plain key backup may be at `vault/production.decrypt.key.bak`.
- If the old key is unavailable, search your secure key store and backup identities. If none can decrypt the old data, provision replacement service credentials from their source and encrypt them for a new key pair. Forcing a new key pair leaves the old ciphertext unreadable.

If the signing key itself needs replacement, follow [Sign a vault](../sign-a-vault/index.md) to roll out trust in the new signer.

[Key management reference](../../../packages/config-vault-cli/README.md#key-management)
