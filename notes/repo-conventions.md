# Repo conventions

**Sources:** `.github/workflows/pr-lint.yml`, `.github/workflows/ci.yml`,
`.gitignore`, `.gitattributes`
**Checked at:** `49ad5e9`

- **PR titles** follow Conventional Commits. ⚠️ The subject must start with a lowercase
  letter: "docs: WooCommerce notes" fails, "docs: woocommerce notes" passes.
- **Merging** is squash merge. GitHub deletes the head branch on merge, so a follow-up
  starts a fresh branch from `main`.
- **CI** runs PHPCS and PHPUnit, the JavaScript tests and build, and Markdown lint.
  Locally: `vendor/bin/phpunit`, `npm test`, `npm run build`, and
  `npx markdownlint-cli2 <file>`.
- **Ignored on purpose:** `CLAUDE.md` and `.claude/` in any directory, and
  `.anchor/`.
- **Not in the release zip** (`export-ignore`): `site/`, `notes/`, `marketing/`,
  `brand/` and the other repo-only paths in `.gitattributes`.

⚠️ `docs/*.md` is published to the public GitHub Wiki on every push to `main`. Don't
put internal detail there; it goes here.
