# How to create your first vault

Create a temporary vault for a development environment, store a plain application name and an encrypted password, then verify both entries.

## Prerequisites

- [ ] Install the standalone CLI and check that `config-vault --version` runs. See [Choose and install Config Vault](../install-config-vault/index.md).
- [ ] Use a Bash-compatible shell and keep the example password for this exercise only.

## 1. Generate the development keys

Create a temporary project directory and generate the key pair for `dev`.

```bash
demo_project=$(mktemp -d)
cd "$demo_project"
config-vault keys dev
```

The CLI creates `vault/dev.public.key` for encrypting values and `vault/dev.decrypt.key` for decrypting them. The generated `vault/.gitignore` excludes the private key.

## 2. Store a name and a password

Add a plain application name with `--plain` and send the demo password to the next command through standard input.

```bash
config-vault set dev APP_NAME 'Example dev' --plain
printf '%s' 'demo-only-password' | config-vault set dev MAIL_PASSWORD
```

Both entries go into `vault/dev.env` and the password is encrypted. For a real password, run `config-vault set dev MAIL_PASSWORD` in an interactive terminal and enter it at the hidden prompt.

## 3. Verify the vault

List the effective entries, check the files for consistency, and test decryption with the local private key.

```bash
config-vault show dev
config-vault check
config-vault check dev --decrypt
```

The list shows `Example dev` and masks `MAIL_PASSWORD`. The checks report a consistent vault and successful decryption.

## Next steps

In an actual project, you can commit the public key, the ignore file, and layer files containing plain settings and encrypted secrets. Keep your private key out of version control. See [Understand layers and inherited values](../understand-layers/index.md) to add shared settings or a variant.
