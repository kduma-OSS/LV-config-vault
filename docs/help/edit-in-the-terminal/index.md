# Edit a vault in the terminal UI

Use the terminal UI to review and edit values inside a terminal or an SSH session. Run it in an interactive POSIX terminal with `stty` and an existing vault. Native Windows users can use WSL or the [web editor](../edit-in-the-browser/index.md).

## Open the editor

```bash
config-vault tui
```

## Find and edit a value

1. Use the arrow keys or `h`, `j`, `k`, and `l` to move between cells. Use `/` to find a variable, `c` to narrow the visible columns, and `m` to find missing values in a layer. Press `?` for help or `Tab` for the actions menu.
2. Press Enter on a cell to see its actions. Choose **Set a plain value** or **Set a secret** for a new value. For an inherited entry, open the cell that defines it to edit the source, or set a value in the target cell to override it. The cell panel also offers layer notes, **Edit variable description**, **Disable in this layer**, **Enable in this layer**, and removal actions when applicable.
3. Press `a` to add a variable. Press `S` to work with sections and subsections, or to copy matching layer notes to shared descriptions. The pending count increases when an edit is queued.

![The terminal matrix showing the dev layer and its worker variant with a pending change.](matrix.png)

## Review and save

1. Press `u` to undo a queued change or `D` to discard the queue. Press `s` to review the changed files and any validation problems.
2. Follow the **Save…** prompt, choose **Yes**, and confirm. If a file changed while you were editing, the vault reloads and the queue remains available for another review.
3. Press `q` to quit. If changes are pending, the editor asks whether to discard them.

![The Review screen with the layer diff and Save action.](review.png)

The mouse is enabled by default. Press `M` to toggle it, or start with `--no-mouse`. Enlarge the terminal to at least 40 columns by 10 rows if it shows **Terminal too small**.

## Sign after saving

When signing is configured, a save that changes the loaded configuration can prompt **Sign now?**. Confirm to sign the environments changed by the save, or decline and press uppercase `V` later with no edits pending.

![The terminal UI asks whether to sign the environment after saving a changed value.](sign-after-save.png)

If the editor reports unverified changes or lists environments changed outside this session, review `git diff -- vault/` before confirming. Follow any key unlock prompts and commit the updated `.sig` files with the vault changes. See [Sign a vault](../sign-a-vault/index.md) for signing key setup. Use `--no-sign` to open the terminal editor with signing disabled.

To reveal a single secret when you have the private key, start with `config-vault tui --reveal` and use the encrypted cell's reveal action. Use the source cell for inherited values. See the [terminal UI reference](../../../packages/config-vault-cli/README.md#terminal-ui) for all shortcuts and reveal behavior.
