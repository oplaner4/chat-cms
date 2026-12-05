# Local PHP for development, Docker optional

Date: 2026-12-05. Status: proposed.

## Intent

A developer with a working PHP 8.3+ should be able to install, test, lint and commit without Docker. Docker is no
longer a requirement for everyday work. It stays the reference environment and the only way to run the web-server
tests and build releases. This follows what popular PHP projects do (Laravel, Symfony, Guzzle, CommonMark, PHPUnit,
Twig, Composer, Doctrine, Statamic, Kirby): local PHP for development, a CI matrix over the supported PHP versions as
the safety net, and `config.platform.php` set to the minimum.

## Goals

- `scripts/test` and `scripts/lint` run on local PHP when it qualifies, otherwise in the dev container.
- The commit-msg hook works without Docker.
- `composer install` / `composer update` on any local PHP picks dependencies that install on PHP 8.3.
- CI runs lint and tests on PHP 8.3 (the minimum) and 8.6 (the newest release) on every push and pull request.

## Non-goals

- No change to the user-facing requirement (`"php": "^8.3"`) or to the Docker images (they stay on 8.3).
- No local replacement for `scripts/test-http`, `scripts/release` or the local preview site: they need Apache,
  PHP-FPM and `.htaccess` and stay Docker-only.
- No pinned developer PHP version (`.php-version`, `.tool-versions`): none of the surveyed projects has one.
- No PHPCompatibility lint in this change (could come later).

## Anti-goals

- CI silently testing on the GitHub runner's own PHP instead of the intended version.
- A developer with Docker who used to get the 8.3 container and now gets an unexplained different result: the
  scripts say which PHP they use.

## Approaches considered

- **A. Docker first, local PHP when Docker is missing** (like `scripts/css`). Safest default, but unusual for PHP
  projects and keeps the container start on every run for developers who have both.
- **B. Local PHP first, Docker as fallback, CI matrix as the safety net.** What nearly all surveyed projects do.
  **Chosen.**
- **B + `.php-version` pin with warnings.** Rejected: no surveyed project pins a developer PHP version; CI catches
  code that only works on newer PHP.

## Design

**PHP choice in `scripts/test` and `scripts/lint`** (shared helper, sourced by both):

1. `--docker` as the first argument (removed before the rest goes to phpunit/phpcs) or `CHATCMS_DOCKER=1`: dev
   container.
2. Otherwise local `php` qualifies when it is PHP ≥ 8.3 with the required extensions: `json`, `mbstring`, `openssl`,
   `curl`, `gd` with JPEG and WebP, `fileinfo`, `zip` (export, restore and release-bundle tests), and `dom`,
   `xmlwriter`, `tokenizer` (PHPUnit, phpcs). Then it runs locally. (zip and the last three were added after review.)
3. Otherwise, with Docker available: dev container, after one line saying why local PHP was not used (e.g.
   `test: local PHP 8.2 is older than 8.3; using Docker`).
4. Otherwise: fail, naming what is missing and both ways out (install PHP 8.3+ with the extensions, or Docker).

Each run prints one line naming the PHP it uses (e.g. `test: local PHP 8.5.4`). Optional pieces keep their current
behaviour: tests that need `exif` or `rsync` skip.

**Composer:** `"config": {"platform": {"php": "8.3.0"}}` in `composer.json`, lock file refreshed (`composer update
--lock`, no version changes expected).

**Commit hook:** `captainhook.json` keeps the Docker run mode. Developers without Docker install the hook with
`app/vendor/bin/captainhook install -f --only-enabled --run-mode=shell`. The commit-messages skill gets the local
validation command next to the Docker one.

**CI:** a new workflow `.github/workflows/ci.yml` on push to `main` and on pull_request (after review: a branch push is
tested through its pull request, so it does not run twice):

- job `test`, matrix PHP 8.3 and 8.6, `shivammathur/setup-php` with the required extensions plus `exif` and `zip`:
  a step that fails unless `php tools/dev-php-check.php` accepts the PHP, then `composer install`, `scripts/lint`,
  `scripts/test` (exercises the local path);
- job `test-http`: Docker, `scripts/test-http`.

`release.yml` sets `CHATCMS_DOCKER=1` so the release keeps testing on the 8.3 image.

**Docs:** CONTRIBUTING's "Everything runs in Docker" becomes: local PHP 8.3+ with the listed extensions and Composer,
or Docker; `scripts/test-http` and `scripts/release` need Docker; `--docker` / `CHATCMS_DOCKER=1`; the hook install
for both. `docs/customizing.md` keeps "Local preview with Docker" (it needs Apache).

## Left to the builder

- Name and place of the shared helper; exact wording of the messages.
- How the WebP/JPEG support of `gd` is detected.
- Exact setup-php extension list and caching in the workflow.
