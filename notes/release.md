# Release process

**Sources:** `hooked-on-facets.php`, `bin/build-release.sh`, `bin/release-notes.sh`,
`.github/workflows/release.yml`, `CHANGELOG.md`, `readme.txt`, `package.json`
**Checked at:** `49ad5e9`

## How a release happens

A push to `main` that changes `hooked-on-facets.php` runs `release.yml`. It reads the
version from the plugin header, skips if `v<version>` already exists, builds the zip
with `bin/build-release.sh` and creates the GitHub release with the zip attached.
Merging a version bump *is* the release.

## Cutting a version

1. Move `## [Unreleased]` in `CHANGELOG.md` into `## [x.y.z] - YYYY-MM-DD`.
2. Add the `[x.y.z]: .../releases/tag/vx.y.z` link reference at the bottom and point
   `[Unreleased]` at `vx.y.z...HEAD`.
3. Bump the plugin header `Version:` and `HOF_VERSION` together.
4. Bump `package.json` with `npm version x.y.z --no-git-tag-version`, which also updates
   the lockfile.
5. For a stable release, bump `Stable tag` in `readme.txt`.

Preview the release notes with `bin/release-notes.sh x.y.z`.

⚠️ `build-release.sh` fails if the header `Version:` and `HOF_VERSION` differ. Change
both in the same commit.

⚠️ For a pre-release (`1.2.0-beta`), leave `readme.txt` `Stable tag` on the last stable
version. WordPress.org installs whatever the Stable tag names.

⚠️ Any version with a hyphen is published with `--prerelease`, so it never becomes the
repo's Latest release. Before `1.2.0-beta` the workflow had no such flag.

## Release notes

`release.yml` uses `bin/release-notes.sh <version>`: that version's section of
`CHANGELOG.md`, a pre-release line for hyphenated versions and a link to the full
changelog. With no section for the version, it warns and falls back to GitHub's
generated notes, which list every merged PR, Dependabot bumps included.

⚠️ The oldest changelog section runs straight into the link-reference block at the end of
the file. The script stops at lines like `[1.1.1]: https://...`; anything else that
extracts a section needs the same stop.

⚠️ GitHub release notes can't be edited from this session's tools. Fixing an existing
release's notes means pasting into its edit page by hand.
