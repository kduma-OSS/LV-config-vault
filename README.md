# Config Vault

Per-environment configuration kept in the repository: plain values stay readable, secrets are sealed with the environment's **public**
key (libsodium sealed box), so anyone on the team can add a secret while only the holder of the private key can read it.

This monorepo holds the packages:

| Package | Ecosystem | Description |
| --- | --- | --- |
| [`kduma/config-vault`](packages/config-vault/README.md) | Composer | Framework-agnostic core: vault format, crypto, key lookup, loader, export. No Illuminate dependency. |
| [`kduma/laravel-config-vault`](packages/laravel-config-vault/README.md) | Composer | Laravel integration: boot hook, service provider and the day-to-day `vault:*` Artisan commands (`set`, `comment`, `remove`, `list`, `export`, `check`, `verify`). Depends on `illuminate/*` only. Key management, the age/YubiKey envelope and the editors are in the CLI, so they never reach a production `vendor/`. |
| [`kduma/config-vault-cli`](packages/config-vault-cli/README.md) | Composer (PHAR only), generic (native binaries) | Standalone `config-vault` command (Laravel Zero, built into a PHAR): the day-to-day commands plus the authoring tools (`keys`, `access`, `yubikey`, the web editor `edit` and the terminal UI `tui`) in any directory with a `vault/`, no Laravel needed. The Composer package contains only the PHAR; the same version is also published as self-contained native binaries that need no PHP (generic package `kduma/config-vault-cli`). Its source lives in `packages/config-vault-cli`. |
| [`@kduma/vite-plugin-config-vault`](packages/vite-plugin-config-vault/README.md) | npm | Vite plugin inlining the plain `VITE_*` / `MIX_*` entries of the vault. |

The packages are published to a [Serverless Registry](https://opensource.duma.sh/systems/serverless-registry), not to Packagist or npmjs.com. A public mirror, `https://oss-registry.duma.dev`, serves them without a token.

## Development

Requirements: PHP 8.5 with `ext-sodium`, Composer 2, Node 22.

```bash
composer install     # path repositories: the packages are symlinked from packages/*
npm ci               # npm workspace with the Vite plugin

vendor/bin/pest --fail-on-warning --fail-on-risky --fail-on-deprecation   # core + Laravel integration
vendor/bin/phpstan analyse
vendor/bin/pint --test       # without --test it fixes the style
npm test                     # node --test of the Vite plugin
```

The CLI (`packages/config-vault-cli`) is **not** part of the root install: Laravel Zero's own `Illuminate\Foundation` collides with `laravel/framework`, so it has its own
`composer.json`, `composer.lock` and `vendor/` (`cd packages/config-vault-cli && composer install && vendor/bin/pest && vendor/bin/phpstan analyse`).
`bin/build-cli-package VERSION` builds the reproducible PHAR and stages the Composer package, see its [README](packages/config-vault-cli/README.md#development).

The root `composer.json` (`kduma/config-vault-monorepo`) is for development only and is never published. It lists the packages as path
repositories with fixed versions (`0.0.1`) so that `kduma/laravel-config-vault` resolves `kduma/config-vault: ^0.0` locally;
`bin/release` raises the `versions` map and the constraints there on a release. Each package has its own `autoload-dev`; the root `composer.json` maps the test namespaces.
The Laravel integration tests run on Orchestra Testbench (`packages/laravel-config-vault/tests/TestCase.php`).
CI (`.github/workflows/tests.yml`) runs the same commands on every push and pull request.

## Releasing

Every package is versioned and released separately; releases are cut with the **Prepare release** workflow
(`.github/workflows/prepare-release.yml`, logic in [`bin/release`](bin/release)). Tags have the form `vX.Y.Z-<package>` or, for a pre-release, `vX.Y.Z-beta.N-<package>` (`beta` is the only pre-release kind, `N` counts from 1). The version comes first, so GitHub's Releases page, which sorts by tag name, orders same-day releases by version (not in semver order for betas):

| Tag | Publishes |
| --- | --- |
| `v0.6.0-beta.1-laravel-config-vault` | `kduma/laravel-config-vault` 0.6.0-beta.1 (Composer pre-release) |
| `v0.1.0-config-vault` | `kduma/config-vault` 0.1.0 (Composer) |
| `v0.1.0-laravel-config-vault` | `kduma/laravel-config-vault` 0.1.0 (Composer) |
| `v0.1.0-config-vault-cli` | `kduma/config-vault-cli` 0.1.0 (Composer, contains only the PHAR; not published yet) and generic (the five native binaries) |
| `v0.0.2-vite-plugin-config-vault` | `@kduma/vite-plugin-config-vault` 0.0.2 (npm) |

### Cutting a release

Actions -> **Prepare release** -> Run workflow (on `main`, or a maintenance branch, see below), inputs:

| Input | Meaning |
| --- | --- |
| `package` | `all` (default) or one of the four packages |
| `bump` | `prerelease` (default), `prepatch`, `preminor`, `premajor`, `patch`, `minor`, `major`, `release` or `custom`; see the next-version rules below |
| `version` | only with `bump` = `custom` (and required then): exact `X.Y.Z` or `X.Y.Z-beta.N` (a leading `v` is accepted) for every released package; refused unless above their last tags in semver order |
| `reason` | required; description used as the tag annotation and the GitHub Release notes |
| `force` | release packages even without changes since their last tag (default: they are skipped) |
| `dry_run` | print the plan (table in the job summary) and change nothing |

What happens:

1. The tests (`tests.yml`, reused as a called workflow) must pass.
2. For each selected package (order: `config-vault`, `laravel-config-vault`, `config-vault-cli`, `vite-plugin-config-vault`; dependencies first) the last `vX.Y.Z-<package>` tag is found
   (none means never released) and the files changed under `packages/<package>/` since it are checked; `tests/` and `*.test.mjs` do not count.
   Unchanged packages are skipped unless `force`. The next version depends on the input:
   - `custom` (`version`): exactly that, for every released package (a package whose last tag is not below it in semver order aborts the run, after the plan is printed
     and also in a dry run).
   - Per package, from the package's own last tag (betas included):
     - `prerelease`: the next beta (`0.6.0-beta.1` -> `0.6.0-beta.2`); from a stable version, the next patch as `-beta.1` (`0.5.0` -> `0.5.1-beta.1`).
     - `prepatch`: the next patch as `-beta.1`.
     - `patch`: the next patch; on a beta it drops the suffix (`0.5.1-beta.2` -> `0.5.1`).
     - `release`: promotes a beta to its stable version (`0.6.0-beta.2` -> `0.6.0`). It only touches betas: stable and untagged packages are skipped under `package` = `all`,
       and selecting one explicitly is an error, also with `force`.
   - Shared (one version for every released package, from the highest last tag of any package, selected or not, betas included), so they stay on one line
     (`0.1.3`, `0.1.0` and `0.0.2` with `minor` all become `0.2.0`):
     - `minor`, `major`: the next minor/major; on a `X.Y.0` beta (`minor`) or `X.0.0` beta (`major`) that is the version of the beta itself (`0.6.0-beta.2` + `minor` -> `0.6.0`).
     - `preminor`, `premajor`: the next minor/major as `-beta.1`, with npm semantics (`0.6.0-beta.2` + `preminor` -> `0.7.0-beta.1`; to continue a beta line use `prerelease`).
   - A package without a tag joins the shared line instead: with `patch` it gets `X.Y.0` of the highest tag (`0.0.1` when nothing is tagged yet or the highest is `0.0.x`);
     with `prerelease`, `prepatch` and the other `pre*` bumps the same version as `-beta.1`.
   - Promoting a beta counts as a change: no `force` is needed, the plan shows `release (promotes <beta version>)` and the tag message starts with `Promotes v<beta version>`.
   - A package that is released only through the dependency cascade (step 4) keeps its channel: a beta gets its next beta, a stable one gets a patch under `release`.
3. Version files are updated: `version` in the npm `package.json` and `package-lock.json`, and the `versions` map and the `require-dev`
   constraints of the path repositories in the root `composer.json` (then `composer.lock` is refreshed). The `versions` maps of the path
   repositories in `packages/*/composer.json` that list a released package (the CLI's, for `config-vault` and `laravel-config-vault`) are set
   to its released version, always; the `composer.lock` next to each changed manifest is refreshed too. Composer packages have no `version`
   in their `composer.json`; the version comes from the tag. `config-vault-cli` has no version file at all (tag only) and no entry in the root `composer.json`.
4. Dependencies (`laravel-config-vault` -> `config-vault`; `config-vault-cli` -> `config-vault` and `laravel-config-vault`), for every
   dependent/dependency pair:
   - Whenever a dependent is released, its `kduma/<dependency>` constraint gets as lower bound the dependency version it is built against: the new
     version when the dependency is released in the same run, otherwise its last tag. The form is `~0.0.2` for 0.0.x (Composer reads
     `^0.0.2` as that patch only), `^0.1.0` for 0.x, `^1.0.0` for 1.x and up; the plan shows it as `(requires config-vault ~0.0.2)`.
     A pre-release floor names the beta: `^0.6.0-beta.1`, `~0.0.2-beta.1`.
   - The root `composer.json` `require-dev` of a pre-released package gets the full pre-release version (`^0.6.0-beta.1`): Composer resolves a beta under
     `minimum-stability: stable` only when the root constraint names it. The stable release puts it back to `^X.Y` (`^X` from 1.0).
   - A stable release cannot require or bundle a beta: neither a dependency whose last tag is a beta nor one released as a beta in the same run. This is refused
     after the plan is printed (also in a dry run); release them together (`package` = `all`, `bump` = `release`).
   - If a new version of a dependency is outside the dependent's current constraint, the dependent is released too, with the same version rule,
     even when it was not selected.
   - Releasing a dependent while a dependency has unreleased changes (and is not released in the same run) aborts, after the plan is printed
     and also in a dry run; all such dependencies are listed. Use `package` = `all`, so they are released together.
   - `config-vault-cli` ships a PHAR with the code of both packages, so it is released whenever either of them is, whatever the constraints say
     (`release (... (bundles config-vault v0.0.3))` in the plan). The same refusal applies: the PHAR embeds the current code, so it cannot be
     released while either package has unreleased changes outside the run. Releasing only `config-vault-cli` (its own changes, the others unchanged) creates just the tag.
5. One commit `Release <package> vX.Y.Z, ...` by `github-actions[bot]` goes to `main` (or to the maintenance branch, see below; only when a version file changed),
   then annotated tags (message: the reason and `git log --oneline` of the package since its previous tag), all in one atomic push.
6. For every tag, in the order above, `gh workflow run release.yml --ref <tag>` is started. Tags pushed with `GITHUB_TOKEN` do not trigger
   workflows, hence the explicit dispatch.
7. `release.yml` publishes the package with [`kduma-OSS/serverless-registry-action/publish@v1`](https://opensource.duma.sh/systems/serverless-registry/github-actions)
   (the explicit `version` parsed from the tag by the workflow's `tag` job, `path`/`workspace`) and creates the GitHub Release with the tag annotation as the notes.
   The `config-vault-cli` job instead builds the PHAR (`bin/build-cli-package`), smoke-tests it and publishes the zip of the staged package
   (`build/composer-package.zip`) byte for byte with the action's `archive` input and the `version` from the tag (the staged directory is
   not committed, so it cannot be published with `path`, which packages committed files with `git archive`).
   A hand-pushed tag `git push origin vX.Y.Z-<package>` triggers the same workflow. Re-running is safe (`skip-existing`; the Release is created once).
   For a `-beta.N` tag the GitHub Release is marked as pre-release, npm gets the dist-tag `next` (`latest` stays the highest stable version) and the
   generic package's `latest` keeps serving stable versions only.

The `vX.Y.Z-config-vault-cli` tag runs three jobs after `config-vault-cli-phar` (builds and smoke-tests the PHAR, keeps it and the Composer zip as artifacts for 7 days): `config-vault-cli` (Composer publish and GitHub Release),
and `config-vault-cli-binary`, one runner per target (linux-x86_64, linux-aarch64, macos-x86_64, macos-arm64, windows-x64), which builds each native binary and smoke-tests it.
`config-vault-cli-binary-publish` publishes `SHA256SUMS` first, then the five binaries, as the generic package `kduma/config-vault-cli`, and only when all five passed.
The binary jobs no longer depend on the Composer publish: both need only the PHAR job, so a Composer or GitHub Release hiccup does not block the binaries (and the other way round).
A failed job is completed with "Re-run failed jobs": it reuses the artifacts of this run (so the bytes match `SHA256SUMS`) and files already published are skipped, but the registry accepts new files
for a version only within its `APPEND_WINDOW_HOURS` (24 h by default). Never use "Re-run all jobs" after a partial publish: it rebuilds the binaries, and their checksums would differ from the published `SHA256SUMS`.

**Shared line:** published so far: `config-vault` and `laravel-config-vault` at `0.1.0`, `vite-plugin-config-vault` at `0.0.2`; `config-vault-cli` is not published yet. A package that has never been tagged joins the shared line: `patch` gives it `X.Y.0` of the highest tag (the `pre*` bumps the same as `-beta.1`), `minor` and `major` (and `preminor`, `premajor`) give it the shared version like everyone else.

Registry versions are immutable, so a published version cannot be redone: release the next one. `main` must accept pushes from `github-actions[bot]`
(no required PR for it), otherwise the push of the release commit fails and nothing is tagged. Two release runs never overlap (`concurrency`). The run also refuses when `main` moved while the tests ran (`local branch differs from origin/main`): just re-run the workflow.

A real run (also locally with `--yes`) refuses to start with uncommitted tracked changes or when `HEAD` differs from the remote branch (`origin/main`, or `origin/X.Y.x` for a maintenance release), since the release commit would otherwise carry them; dry runs are always allowed.

### Maintenance releases

A patch for an older line (e.g. `0.7.x` while `main` is at 0.8) is released from a maintenance branch `X.Y.x`, cut from the line's last release tag (use the latest tag of that line; all packages of one release share a commit):

```bash
git branch 0.7.x v0.7.1-laravel-config-vault && git push origin 0.7.x
```

Fixes land on `main` first and are backported by PRs into `X.Y.x` (cherry-pick, or a hand port when the code moved). PRs into it run the tests; direct pushes to it do not (the push trigger of `tests.yml` is `main` only).

Release: Actions -> **Prepare release** -> Run workflow, choosing the `X.Y.x` branch, with bump `patch` (or `custom` with `X.Y.Z`). `bin/release` then reads versions only from tags reachable from the branch (so the bump is `X.Y.(Z+1)`, not the next `0.8`), commits to `X.Y.x` (`RELEASE_BRANCH`) and tags as usual; the `config-vault-cli` bundle follows any released dependency. Locally:

```bash
RELEASE_BRANCH=0.7.x bin/release --package laravel-config-vault --bump patch --reason "..." --dry-run
```

The workflow runs only on `main` and on branches ending in `.x`. The branch needs the same rule as `main` allowing the workflow's bot pushes (no required PR for `github-actions[bot]`). A branch cut from a release older than this feature lacks it: cherry-pick the release-tooling commit first.

A stable release lower than an existing stable release of the same package does not become the GitHub "Latest" release. When releasing several lines, release the older line first so the highest version is published last.

### Registry credential

`release.yml` publishes with GitHub Actions OIDC, no secret is stored:

1. Deploy the registry and set the repository **variable** `REGISTRY_URL` to its `PUBLIC_URL`. A trailing slash (`https://registry.caston.pl/`) is fine:
   the workflow strips it before passing it to the action, which wants exactly the `PUBLIC_URL`.
2. In the registry create a credential with the `publish` role and grants on `kduma/*` and `@kduma/*` (`kduma/*` covers the generic package `kduma/config-vault-cli` as well as the Composer one), and add a `gh` secret scoped to `publish`
   that trusts this repository (`kduma-OSS/LV-config-vault`) for `ref: refs/tags/*` and the workflow `.github/workflows/release.yml`.
   That is why publishing is a separate workflow started on the tag ref, and not a job of Prepare release.

### Local dry run

```bash
bin/release --package all --bump minor --reason "First release" --dry-run
bin/release --package config-vault --bump minor --reason "..." [--force] --dry-run
bin/release --package all --bump prerelease --reason "Next beta" --dry-run
bin/release --package all --bump release --reason "Promote the betas" --dry-run
bin/release --package all --version 0.6.0-beta.1 --reason "..." --dry-run   # the workflow's bump custom
```

Needs `git` and `jq`. Outside CI anything but `--dry-run` is refused unless `--yes` is given (it then really commits, tags and pushes `origin`,
and dispatches `release.yml` through `gh`). `bin/release-test` checks the script against throwaway repositories (also run by `tests.yml`).

## Consuming the packages

Use the public mirror `https://oss-registry.duma.dev`: it needs no token and no `auth.json`.
Composer package names are `kduma/*`, the npm package is scoped (`@kduma/*`), as the registry serves only scoped npm packages.

### Composer

```bash
composer config repositories.kduma-oss composer https://oss-registry.duma.dev/composer
composer require kduma/laravel-config-vault
```

A pre-release (`-beta.N`) is not picked under the default `minimum-stability: stable`. Ask for it explicitly:
`composer require kduma/laravel-config-vault:^0.6@beta`, or set `"minimum-stability": "beta"` with `"prefer-stable": true`.

or by hand:

```json
{
    "repositories": [
        { "type": "composer", "url": "https://oss-registry.duma.dev/composer" }
    ]
}
```

### npm

```ini
# .npmrc
@kduma:registry=https://oss-registry.duma.dev/npm/
```

```bash
npm install --save-dev @kduma/vite-plugin-config-vault
```

Pre-releases are published under the dist-tag `next`; `npm install --save-dev @kduma/vite-plugin-config-vault@next` installs the latest one (plain installs stay on the highest stable).

The `.npmrc` holds no secret and can be committed.

### From the registry itself (with a token)

The registry itself requires a credential with the `read` role (grants on the packages above); use it e.g. for maintainers and CI.
`<registry>` is the registry's URL and `<registry-host>` its host name. Replace the mirror URL above with `https://<registry>/composer` or `https://<registry>/npm/` and add the token.

Composer:

```bash
composer config bearer.<registry-host> <read-token>      # stored in auth.json, do not commit it
```

or in `auth.json`:

```json
{ "bearer": { "<registry-host>": "<read-token>" } }
```

The token may also be put in the URL (`https://<token>@<registry-host>/composer`; Composer turns it into `http-basic`).
In CI use `kduma-OSS/serverless-registry-action/auth@v1` with `ecosystem: composer` (OIDC or a token) before `composer install`,
or `eval "$(sreg auth composer)"` with the [`sreg` CLI](https://opensource.duma.sh/systems/serverless-registry/sreg-cli);
`sreg auth composer --write auth.json` stores a token locally.

npm:

```ini
# .npmrc
@kduma:registry=https://<registry>/npm/
//<registry-host>/npm/:_authToken=<read-token>
```

Do not commit the token line; `sreg auth npm --write .npmrc` (or `--login`) writes it, and the `auth@v1` action does the same in CI.
npm does not support credentials in the URL.

### Generic (CLI binaries)

The native `config-vault` binaries are the generic package `kduma/config-vault-cli`; the public mirror `https://oss-registry.duma.dev` serves them without a token:

```bash
curl -fL "https://oss-registry.duma.dev/generic/kduma%2Fconfig-vault-cli/latest/-/download?label=os:linux&label=arch:x86_64" -o config-vault && chmod +x config-vault
```

`latest` serves stable versions only; add `&channel=prerelease` to the URL to include betas.
Other platforms, specific versions, checksums and the notes for the binaries are in the [CLI README](packages/config-vault-cli/README.md#standalone-binary-no-php).

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
