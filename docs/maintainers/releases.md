# Releasing Config Vault

## Prepare a release

Run [**Prepare release**](../../.github/workflows/prepare-release.yml) on `main` in GitHub Actions. For an older release line, use its [maintenance branch](#maintenance-releases). Choose a package or `all`, select the version bump, and enter the release notes in `reason`. Use `dry_run` to review the versions and dependency changes before publishing.

Use Git and jq to preview a release locally.

```bash
bin/release --package all --bump minor --reason "Release notes" --dry-run
```

A live run tests the project, commits version changes when needed, pushes package tags, and dispatches the [publish workflow](../../.github/workflows/release.yml). Tags use `vX.Y.Z-<package>` for stable releases and `vX.Y.Z-beta.N-<package>` for betas. See [`bin/release`](../../bin/release) for version and dependency rules.

Publishing uses GitHub Actions OIDC. Set `REGISTRY_URL` to the registry's public URL and configure a credential with the `publish` role to trust `release.yml` on `refs/tags/*`. If binary publishing stops partway through, use **Re-run failed jobs** within the registry's append window to reuse the original binaries and checksums.

## Maintenance releases

To patch an older line, create a branch named `X.Y.x` from that line's latest release tag, then backport fixes through pull requests. CI runs for pull requests into the maintenance branch. Pushes trigger CI on `main` only.

```bash
git branch 0.7.x v0.7.1-laravel-config-vault && git push origin 0.7.x
```

Run **Prepare release** on the `X.Y.x` branch with bump `patch`. The workflow runs on `main` and branches ending in `.x`. The release script uses reachable tags to calculate the next patch and sends the release commit to the branch named in `RELEASE_BRANCH`. The CLI bundle follows any released dependency. If the branch predates maintenance releases, cherry-pick the release tooling that added this support first.

To preview from the maintenance branch, set `RELEASE_BRANCH`.

```bash
RELEASE_BRANCH=0.7.x bin/release --package laravel-config-vault --bump patch --reason "..." --dry-run
```

GitHub keeps the higher stable version marked **Latest** for the package when you publish a patch on an older line. When you release several lines, release the oldest first.
