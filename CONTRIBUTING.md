# Contributing

[chat-cms](README.md) › Contributing

This page is for people who work on chat-cms itself. To run a site with it, start at
[Getting started](docs/getting-started.md). This file is not part of the release zip.

## Development

You need either PHP 8.3 or newer with the extensions `json`, `mbstring`, `openssl`, `curl`, `gd` (with JPEG and WebP),
`fileinfo`, `zip`, `dom`, `xmlwriter` and `tokenizer`, plus Composer, or Docker. On Debian and Ubuntu that is
`sudo apt install php-cli php-mbstring php-curl php-gd php-xml php-zip composer`. Install the dependencies with
`composer install`, or without a local PHP with `docker compose run --rm dev composer install`. Only to change the
interactive islands (`app/islands/`) you also need Node and pnpm, at exactly the version of `packageManager` in
`package.json` (`npm install -g pnpm@<that version>`), or Docker.

`scripts/test` and `scripts/lint` use your local PHP when it has all of that, and otherwise the dev container (PHP 8.3);
the first line they print says which, and why. `--docker` as the first argument, or `CHATCMS_DOCKER=1` (also `true` or
`yes`), always uses the container. `scripts/js` works the same way, with the local pnpm or the `node` container.
`scripts/release` uses the local PHP the same way when Composer is installed too (its own `--docker` option forces the
container); the release workflow builds in the container. `scripts/css` does the same with a local `tailwindcss` of the
pinned version (see Styling). All of them share `scripts/lib/local-or-docker.sh`. `scripts/test-http` always needs
Docker. Optional: the `rsync` program;
without it a few tests are skipped.

**On Windows,** clone the repository inside WSL2 (for example to `~/chat-cms` in Ubuntu on WSL) and work from there,
with PHP installed in WSL or with Docker Desktop's WSL integration. A clone on the Windows drive works, but Docker
reaches its files through slow file sharing: the full `scripts/test` takes many times longer than on Linux. Line
endings need no setup: `.gitattributes` checks every file out with LF.

```bash
scripts/test              # the test suite (PHPUnit; local PHP or the dev container)
scripts/test --group site # only the tests of the site in app/ (the Shipped* tests), in seconds
scripts/test-http         # the .htaccess set and the end-to-end chat flow on real Apache (mod_php and PHP-FPM)
scripts/test-s3           # the S3 client against a throw-away RustFS (or the service CHATCMS_S3_ENDPOINT names)
scripts/css               # build the stylesheet (see Styling; after a tailwind.lock change: docker compose build dev)
scripts/js                # build the islands bundle (see Interactive islands; local pnpm or Docker)
scripts/lint              # complexity check (phpcs.xml): fails at cyclomatic complexity 20, warns from 15
scripts/release [version] # dist/chat-cms-<version>.zip from the committed HEAD (--dir: the folder, not zipped)
scripts/deploy [--dry-run] [--yes] # the committed HEAD to an SSH host (docs/operating.md, Deploy from a fork)
```

`scripts/css`, `scripts/js` and `scripts/release` are described in [Styling](docs/recipes.md#styling),
[Interactive islands](docs/islands.md) and
[Build your own release zip](docs/customizing.md#build-your-own-release-zip). A local site for trying changes is in
[Local preview with Docker](docs/customizing.md#local-preview-with-docker).

The core tests do not use the site in `app/`, which a fork rewrites. Tests that need an installed site
(`TempSite::createDemo()`, the MCP and OAuth harnesses, `scripts/test-http`) use the demo site frozen in
`tests/fixtures/demo/`: its `schema.php`, `seed.php` and `templates/` (with the built `site.css` and islands bundle).
Only the Shipped* tests (`ShippedThemeTest`, `ShippedStylesTest`, `ShippedIslandsTest`) and the packaging and
deploy tests (`DeployScriptTest` installs and renders the fork's own `app/`, seed included) check `app/`, and they
name no demo block or page, so a fork never edits them (`ShippedThemeTest` builds sample content from the schema with
`tests/Support/SampleContent.php`). The demo theme itself is tested by `DemoThemeTest` on the fixture. A change to the
demo in `app/` leaves the fixture as it is, unless a core test needs the change.

`scripts/test-http` starts its own throw-away hosts on ports 18080 and 18081 (`CHATCMS_HTTP_PORT_PHP`,
`CHATCMS_HTTP_PORT_FPM`) with a copy of the code and the demo site. It never touches your `data/`, `app/config.php`
or the `web` container. Its end-to-end test signs in with the dev provider, on those throw-away hosts only.

`scripts/test-s3` starts a throw-away RustFS on port 19000 (`CHATCMS_S3_PORT`) with random keys and removes it at the
end. With `CHATCMS_S3_ENDPOINT` set (and `CHATCMS_S3_REGION`, `CHATCMS_S3_BUCKET`, `CHATCMS_S3_ACCESS_KEY`,
`CHATCMS_S3_SECRET_KEY`, `CHATCMS_S3_PATH_STYLE`), it runs the same tests against that service instead, for example
a Cloudflare R2 bucket; the test objects go under a random `t-<hex>/` prefix and are removed. `CHATCMS_S3_PRIVATE_BUCKET`
names a second bucket for the listed downloads and `incoming/` of the `direct` mode tests. On its own RustFS the script
also sets a bucket policy making `media/*` of `chatcms-test` readable by anyone and a CORS rule on
`chatcms-test-private` for `https://site.example`, and exports `CHATCMS_S3_PUBLIC_MEDIA=1` and `CHATCMS_S3_CORS=1`
for those RustFS takes; `DirectModeTest` skips the tests that need a flag without it, saying which setting was
refused. Against another service, set them yourself once the bucket has that policy and that rule.

## Continuous integration

Every push to `main` and every pull request runs `.github/workflows/ci.yml`: lint and the test suite on PHP 8.3 (the
oldest supported) and 8.6 (the newest release), `scripts/test-http` and `scripts/test-s3` in Docker, and on a pull
request the commit message check (see Commit messages). A change to Markdown files alone (`*.md`) skips lint and the
tests; their checks still report, so such a pull request can merge.

## Pull requests

`main` takes changes only through a pull request whose checks pass; it is merged by rebase (or squash), so history
stays linear and every commit lands on `main` as written. Keep each commit one change that builds and passes the tests
on its own. A maintainer approves the CI run of a pull request from a fork once (GitHub asks before it runs code from
outside collaborators). To update an out-of-date branch, use **Update branch** on the pull request or rebase it.

Security problems go through a private report, not a pull request or an issue: see [SECURITY.md](SECURITY.md).

Actions in the workflows are pinned to a commit SHA, with the version in a comment; Dependabot
(`.github/dependabot.yml`) updates them, and the Composer, pnpm and Docker dependencies, once a week.

## Releasing

Pushing a tag `v*` (e.g. `git tag -a v1.2.0 -m v1.2.0 && git push origin v1.2.0`) runs `.github/workflows/release.yml`:
lint, both test suites, then a GitHub release with the zip and `SHA256SUMS`. A tag with a hyphen (`v1.2.0-rc.1`)
becomes a pre-release.

## Commit messages

Commit messages follow Conventional Commits; see `.agents/skills/commit-messages/SKILL.md` (linked from `.claude/skills`).

CI checks every commit of a pull request too, and names the one that fails, so the hook is optional: it only tells
you earlier. Install it once per clone: `app/vendor/bin/captainhook install -f --only-enabled`, or without a local PHP
`docker compose run --rm dev app/vendor/bin/captainhook install -f --only-enabled`. The hook runs through
`scripts/captainhook`, which uses the local PHP when it can run it and otherwise the dev container, like `scripts/test`
(`CHATCMS_DOCKER=1` forces the container). A hook installed before `scripts/captainhook` existed always starts the
container: install it again.

## Specs and plans

Internal design specs and implementation plans live in `docs/superpowers/`. They are not part of the release zip.
