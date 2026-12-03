# Understand layers and inherited values

Use this guide when deciding where a value belongs or when an application reads a different value from the one you expected. Start with a project that has a `vault/` directory.

## Follow the layer order

For environment `dev` and variant `worker`, the vault reads these files in order. Each applicable layer can override earlier values.

| File | Use it for |
| --- | --- |
| `vault/default.env` | Shared plain values. Encrypted entries are rejected here. |
| `vault/dev.env` | Values for the `dev` environment. |
| `vault/dev.worker.env` | Overrides for `dev` workers. |

For example, put `APP_NAME=Example` in the default layer, `APP_NAME=Example Dev` in the environment, and `APP_NAME=Example Worker` in the variant. The last value wins for the worker. Laravel and Vite also consider values already supplied by their environment and dotenv files. See [Laravel precedence](../load-in-laravel/index.md#check-which-value-wins) and [Vite overrides](../use-with-vite/index.md#check-what-the-browser-receives).

```bash
config-vault show dev
config-vault show dev --variant=worker
```

The output shows each effective entry and which layer supplied it. It masks encrypted values by default.

## Read the state of a cell

- **Active** is a definition in the selected layer. An empty string still counts as a value. A plain `null` is also an explicit assignment.
- **Inherited** means a lower layer supplies the effective value. Edit the source layer to change it for everyone who inherits it, or add an override in the current layer.
- **Missing** means there is no effective value. In `default.env`, a `# KEY=` placeholder can still keep the variable's position and shared description.
- **Disabled** means a stored `#~ KEY=value` definition is skipped when loading the vault. The cell may inherit a lower value or remain missing. Enable the parked definition to use it again. An ordinary `# KEY=value` comment can be converted in the web editor.

## Document and reference values

Keep shared descriptions in the comment block immediately above a variable. Use an inline comment for a layer-specific note. Both are public text. Sections, subsections, headings, and separators live in the layer files and help the editors present the same layout across environments.

In a plain dotenv expression, `${SERVICE_HOST}` is resolved against the loader's available values. To store those characters literally, use `config-vault set ... --plain`, which writes a dotenv literal, or use the web editor's literal mode. Decrypted secrets are always literal. See the [layer format reference](../../../packages/config-vault/README.md#directory-layout-and-layers).
