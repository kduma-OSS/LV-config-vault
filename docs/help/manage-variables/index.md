# Manage variables from the command line

Use the CLI for repeatable edits or to see which layer supplies a value. Run the examples from a project with a vault and an existing `dev` key pair. If your vault is elsewhere, pass `--vault-dir=PATH`.

## Add or update a value

```bash
config-vault set dev APP_NAME 'Example dev' --plain
config-vault set dev APP_NAME 'Example worker' --plain --variant=worker
config-vault set dev MAIL_PASSWORD
```

The last command prompts for an encrypted value. In automation you can pipe its value from your secret provider into standard input. Keep secrets out of command arguments and shell history. Writing an encrypted entry requires the environment's public key. Showing it in plaintext requires the private key.

Use `default` as the environment for shared plain values. Review the result with `config-vault show dev --variant=worker`. For a single definition, read the reported layer before editing an inherited value.

## Describe a variable or a layer

```bash
config-vault comment dev APP_NAME 'Name shown in the application'
config-vault comment dev APP_NAME 'Used by background workers' --layer=dev.worker
```

The first command sets a shared description across layers that contain the variable. The second sets an inline note in the named layer. Omit the text to clear the selected description or note.

## Disable, restore, or remove an override

```bash
config-vault disable dev APP_NAME --variant=worker
config-vault show dev --variant=worker
config-vault enable dev APP_NAME --variant=worker
config-vault remove dev APP_NAME --variant=worker
config-vault check
```

Disabling keeps the worker value on disk and lets the worker inherit from `dev` in this example. Enabling restores the saved definition. Removing an active definition deletes its line. To disable or enable a key across an environment and all its variants in one operation, use `--everywhere` without `--variant`. Open the [web editor](../edit-in-the-browser/index.md) to remove a parked definition or remove a variable across layers after reviewing the diff.

Each CLI mutation writes the targeted vault files immediately. Review `git diff -- vault/` before committing. Use `config-vault help set` or the [CLI command reference](../../../packages/config-vault-cli/README.md#usage) for available options.
