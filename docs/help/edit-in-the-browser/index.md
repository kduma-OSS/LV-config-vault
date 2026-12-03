# Edit a vault in the browser

Open the web editor to compare layers side by side, edit several values, and review the files that will change. You need the CLI and an existing vault. An environment's public key is enough to add or replace its secrets.

## Open the editor and change a variable

```bash
config-vault edit --open
```

If the browser does not open automatically, copy the complete one-time URL from the terminal into a browser on the same machine. The editor listens on loopback. Keep that URL private. After a page refresh, restart the command and open its new URL.

1. In **Variables**, use the section tabs and search to find a row. The columns are the default layer, environments, and variants. An inherited cell shows which file provides its value.
2. Select **Add variable** to enter a **Variable name** and a **Layout group**, or select an existing cell in the layer you want to edit. A new variable is a draft until it has a value.
3. Enter a plain value, or open the cell's **⋯** menu and choose **Add secret** or **Replace with a secret**. When a plain value contains a dotenv reference, select **expression** to resolve it at load time. Press Enter or choose **save** to queue the value.
4. To document the value, choose **Edit description** from the row actions for shared text, or **Edit layer note** from the cell actions for text specific to a layer.

![The Variables matrix with the dev.worker cell open for an APP_NAME override.](matrix.png)

Cell actions also include **Disable definition**, **Enable definition**, **Remove from layer**, and **Remove disabled definition** when applicable. Use the **Disabled** filter to find parked assignments. Choose **Remove everywhere** from the row actions when you intend to remove the variable across all layers.

## Organize the vault

Switch to **Structure** to add sections, subsections, headings, separators, and notes. Use a variable's **Move to…** action or select several variables and move them together. Use **Find in structure** to jump to a group or description. **Show in structure** opens the selected variable directly from the matrix.

If the editor reports differences across layers, review them and choose **Synchronise all layers** when you want to apply the layout shown to the layer files. You can also import identical inline comments as shared descriptions. A structure edit may change several files, so check each file in the preview.

## Review and save

1. Choose **Preview** to see the queued changes and per-file diffs.
2. Remove unwanted changes with **Undo** in the pending list, or choose **Discard all** to clear the queue.
3. When the diff is correct, choose **Save**. The editor checks the resulting vault and saves the batch together. If a file changed on disk, choose **Reload**, review the replayed queue and any skipped changes, and open a fresh preview.

![The Preview dialog showing the dev.worker layer diff and the Save button.](preview.png)

## Sign after saving

When signing is configured and your save changes the loaded configuration, the editor lists the environments that need a new signature. Review the selection and choose **Sign now**, or choose **Later** and use **Sign** in the signature banner after saving or discarding any pending edits.

![The signing dialog lists the environment changed by the save and offers Sign now or Later.](sign-after-save.png)

Review `git diff -- vault/` before signing changes made outside the current session or when the editor shows **unverified**. Use a configured signing key and follow any unlock prompts. Commit the updated `.sig` files with the vault changes. See [Sign a vault](../sign-a-vault/index.md) to configure the key and verification. Use `--no-sign` to open the editor with signing disabled.

## Download CSV or reveal one secret

Open the editor menu and choose **Export CSV** to download `vault.csv`. It contains the matrix, plain values, layer notes, and encrypted-entry metadata. Keep it with the rest of your configuration exports.

To read an individual secret, start a new session with `config-vault edit --reveal`. Open the actions for the encrypted cell and choose **Reveal**. Use the source cell for an inherited secret. Reveal requires access to the private key and may ask for a PIN or touch. CSV still masks encrypted values during a reveal session. Choose **Quit** or stop the terminal process when finished.

[Web editor reference](../../../packages/config-vault-cli/README.md#web-editor)
