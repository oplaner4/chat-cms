# Contributing

[chat-cms](README.md) › Contributing

This page is for people who work on chat-cms itself. To run a site with it, start at
[Getting started](docs/getting-started.md). This file is not part of the release zip.

## Development

Everything runs in Docker. You need neither PHP nor Node on your computer.

```bash
scripts/test              # the test suite (PHPUnit in the dev container)
scripts/test-http         # the .htaccess set and the end-to-end chat flow on real Apache (mod_php and PHP-FPM)
scripts/css               # build the stylesheet (see Styling; after a tailwind.lock change: docker compose build dev)
scripts/lint              # complexity check (phpcs.xml): fails at cyclomatic complexity 20, warns from 15
scripts/release [version] # dist/chat-cms-<version>.zip from the committed HEAD
scripts/deploy [--dry-run] [--yes] # the committed HEAD to an SSH host (docs/operating.md, Deploy from a fork)
```

`scripts/css` and `scripts/release` are described in [Customizing](docs/customizing.md#styling) and
[Build your own release zip](docs/customizing.md#build-your-own-release-zip). A local site for trying changes is in
[Local preview with Docker](docs/customizing.md#local-preview-with-docker).

`scripts/test-http` starts its own throw-away hosts on ports 18080 and 18081 (`CHATCMS_HTTP_PORT_PHP`,
`CHATCMS_HTTP_PORT_FPM`) with a copy of the site. It never touches your `data/`, `app/config.php` or the `web`
container. Its end-to-end test signs in with the dev provider, on those throw-away hosts only.

## Releasing

Pushing a tag `v*` (e.g. `git tag -a v1.2.0 -m v1.2.0 && git push origin v1.2.0`) runs `.github/workflows/release.yml`:
lint, both test suites, then a GitHub release with the zip and `SHA256SUMS`. A tag with a hyphen (`v1.2.0-rc.1`)
becomes a pre-release.

## Commit messages

Commit messages follow Conventional Commits; see `.agents/skills/commit-messages/SKILL.md` (linked from `.claude/skills`).

## Specs and plans

Internal design specs and implementation plans live in `docs/superpowers/`. They are not part of the release zip.
