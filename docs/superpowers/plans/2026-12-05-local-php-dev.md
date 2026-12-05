# Local PHP for Development Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `scripts/test` and `scripts/lint` run on a qualifying local PHP and fall back to Docker; Composer resolves for
PHP 8.3 everywhere; the commit hook works without Docker; CI tests PHP 8.3 and 8.6 on every push and pull request.

**Architecture:** A small PHP check (`tools/dev-php-check.php`, logic in `ChatCms\Tools\DevPhpCheck`) says whether the
local PHP qualifies. A POSIX sh helper (`scripts/lib/dev-php.sh`) runs it and then execs the tool locally or in the dev
container. Both scripts source the helper. Tests run the real scripts with fake `php` and `docker` executables.

**Tech Stack:** POSIX sh, PHP 8.3, PHPUnit 12, Composer, CaptainHook 5, GitHub Actions with `shivammathur/setup-php@v2`.

**Spec:** `docs/superpowers/specs/2026-12-05-local-php-dev-design.md`

## Global Constraints

- User requirement stays `"php": "^8.3"`; Docker images stay on PHP 8.3.
- Local PHP qualifies when `PHP_VERSION_ID >= 80300` and `json`, `mbstring`, `openssl`, `curl`, `gd` (with JPEG and
  WebP support), `fileinfo` are loaded. `exif`, `zip` and `rsync` stay optional (tests skip as today).
- Order: `--docker` as the first argument (removed before the tool sees the rest) or `CHATCMS_DOCKER=1` → Docker;
  else qualifying local PHP → local; else Docker installed → Docker with one line saying why; else exit 2.
- Every run prints one line to stderr naming what it uses. Messages go to stderr, never stdout.
- `scripts/test-http`, `scripts/release` and the local preview stay Docker-only.
- `composer.json`: `"config": {"platform": {"php": "8.3.0"}}`.
- `captainhook.json` keeps run mode `docker`; developers without Docker install with `--run-mode=shell`.
- CI matrix: PHP `8.3` and `8.6`. `release.yml` sets `CHATCMS_DOCKER=1`.
- Composer and PHPUnit for this repo's own work run via `docker compose run --rm dev …` until Task 2 lands, as today.
- Commit messages: Conventional Commits (the `commit-messages` skill in `.agents/skills`).

## Review Focus

- Arguments with spaces reach phpunit/phpcs unchanged (`scripts/test --filter 'a b'`) — Task 2 test.
- `--docker` later in the arguments is not treated as the flag and goes to the tool — Task 2 test.
- `CHATCMS_DOCKER=1` on a machine without Docker fails with exit 2 instead of quietly using local PHP — Task 2 test.
- The tool's exit code is the script's exit code (a failing test run must fail CI) — Task 2 test.
- Local PHP with `gd` but no WebP falls back to Docker and says why, instead of 3 failing image tests — Task 1 and 2 tests.

---

### Task 1: Local PHP check

**Files:**
- Create: `tools/DevPhpCheck.php`, `tools/dev-php-check.php`
- Test: `tests/Unit/Tools/DevPhpCheckTest.php`

**Interfaces:**
- Produces: `final class ChatCms\Tools\DevPhpCheck` with `public const int MIN_VERSION_ID = 80300;`,
  `public const array REQUIRED = ['json', 'mbstring', 'openssl', 'curl', 'gd', 'fileinfo'];` and
  `/** @param callable(string): bool $loaded @param array<string, mixed> $gdInfo @return list<string> */
  public static function problems(int $versionId, string $version, callable $loaded, array $gdInfo): array`.
- Produces: `php tools/dev-php-check.php` → exit 0 and stdout `PHP_VERSION` + newline when there are no problems;
  exit 1 and stdout the problems joined with `; ` + newline otherwise. It `require`s `DevPhpCheck.php` directly (no
  autoloader: it must work before `composer install`).

- [ ] **Step 1: Write the failing tests** (`problems()` with a `$loaded` closure over a list and a fake `$gdInfo`)

```php
public function test_qualifying_php_has_no_problems(): void
{
    self::assertSame([], DevPhpCheck::problems(80600, '8.6.0', fn() => true, self::GD_OK));
}
public function test_old_php_reports_only_the_version(): void
{
    self::assertSame(['PHP 8.2.29 is older than 8.3'], DevPhpCheck::problems(80229, '8.2.29', fn() => false, []));
}
public function test_missing_extensions_are_listed_in_required_order(): void
{
    $loaded = fn(string $e) => !in_array($e, ['curl', 'gd'], true);
    self::assertSame(['PHP 8.6.0 lacks the extensions curl, gd'], DevPhpCheck::problems(80600, '8.6.0', $loaded, []));
}
public function test_gd_without_webp(): void
{
    $gd = ['JPEG Support' => true, 'WebP Support' => false];
    self::assertSame(['PHP 8.6.0 has gd without WebP support'], DevPhpCheck::problems(80600, '8.6.0', fn() => true, $gd));
}
public function test_gd_without_jpeg_and_webp(): void
{
    self::assertSame(['PHP 8.6.0 has gd without JPEG and WebP support'], DevPhpCheck::problems(80600, '8.6.0', fn() => true, []));
}
public function test_script_prints_the_version_on_this_php(): void
{
    exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../../../tools/dev-php-check.php'), $out, $code);
    self::assertSame(0, $code, implode("\n", $out));
    self::assertSame([PHP_VERSION], $out);
}
```
(`GD_OK = ['JPEG Support' => true, 'WebP Support' => true]`. The last test runs in the dev container, which qualifies.)

- [ ] **Step 2: Run them, expect failure** — `docker compose run --rm dev app/vendor/bin/phpunit tests/Unit/Tools/DevPhpCheckTest.php`: class not found.
- [ ] **Step 3: Implement `DevPhpCheck::problems()` and `tools/dev-php-check.php`** — `declare(strict_types=1)`; the
  script passes `PHP_VERSION_ID`, `PHP_VERSION`, `'extension_loaded'` and `function_exists('gd_info') ? gd_info() : []`.
- [ ] **Step 4: Run them, expect PASS**, then `scripts/lint tools`.
- [ ] **Step 5: Commit** — `feat(dev): check whether the local PHP can run the tests`.

### Task 2: Scripts choose local PHP or Docker

**Files:**
- Create: `scripts/lib/dev-php.sh`, `tests/Support/fake-php`, `tests/Support/fake-docker` (executable)
- Modify: `scripts/test`, `scripts/lint`, `CONTRIBUTING.md` (Development section), `docs/customizing.md:97`
- Test: `tests/Integration/Tools/DevScriptsTest.php`

**Interfaces:**
- Consumes: `tools/dev-php-check.php` (Task 1).
- Produces: `dev_php_exec LABEL DOCKER_FLAGS TOOL [ARGS...]` in `scripts/lib/dev-php.sh` (sourced, POSIX sh). `LABEL`
  is `test`/`lint`, `DOCKER_FLAGS` is `""` or `-T`, `TOOL` is `app/vendor/bin/phpunit` or `app/vendor/bin/phpcs`; the
  caller has already `cd`ed to the repo. It execs `"$php" TOOL ARGS` or
  `"$docker" compose run --rm [DOCKER_FLAGS] dev TOOL ARGS`. Internal test overrides, named in the helper's header
  comment and not in user docs: `CHATCMS_PHP_BIN` (default `php`), `CHATCMS_DOCKER_BIN` (default `docker`); a binary
  counts as present when `command -v` finds it.
- Messages (stderr, exact): `test: local PHP 8.6.0` · `test: Docker dev container` · `test: local PHP 8.2.29 is older
  than 8.3; using Docker` (i.e. `LABEL: local <check output>; using Docker`) · `test: no local PHP; using Docker` ·
  `test: Docker was requested but is not installed` (exit 2) · `test: needs PHP 8.3+ with json, mbstring, openssl,
  curl, gd (JPEG, WebP) and fileinfo, or Docker (<check output, or "no local PHP">)` (exit 2).
- `scripts/test`: `dev_php_exec test "" app/vendor/bin/phpunit "$@"`; `scripts/lint`: `dev_php_exec lint -T
  app/vendor/bin/phpcs "$@"` (keep its header comment, add the `--docker` usage line to both).
- Fakes log to `$FAKE_LOG`: their name (`php`/`docker`) on one line, then each argument on its own line, then `--`.
  `fake-php` called with a first argument ending in `dev-php-check.php` prints `$FAKE_PHP_CHECK_OUT` and exits
  `${FAKE_PHP_CHECK_STATUS:-0}` without logging; otherwise it logs and exits `${FAKE_PHP_EXIT:-0}`.

- [ ] **Step 1: Write the failing tests.** Helper `run(string $script, array $args, array $env): array{int, string,
  string}` runs `scripts/<script>` with `proc_open` and the env (`CHATCMS_PHP_BIN`/`CHATCMS_DOCKER_BIN` pointing at
  the fakes, or at a missing path; `FAKE_LOG` in a temp dir) and returns exit code, log, stderr. Cases:
  - `test_qualifying_local_php_runs_phpunit_locally`: check out `8.6.0`, status 0, args `['--filter', 'a b']` → exit 0,
    log `"php\napp/vendor/bin/phpunit\n--filter\na b\n--\n"`, stderr contains `test: local PHP 8.6.0`.
  - `test_docker_flag_forces_the_container`: args `['--docker', '--filter', 'x']` → log
    `"docker\ncompose\nrun\n--rm\ndev\napp/vendor/bin/phpunit\n--filter\nx\n--\n"`, stderr `test: Docker dev container`.
  - `test_docker_env_forces_the_container`: `CHATCMS_DOCKER=1`, no args → log starts `"docker\n"`.
  - `test_docker_flag_later_goes_to_the_tool`: args `['--filter', 'x', '--docker']` → local; log ends `"--docker\n--\n"`.
  - `test_unqualified_php_falls_back_and_says_why`: check out `PHP 8.6.0 has gd without WebP support`, status 1 →
    docker log, stderr `test: local PHP 8.6.0 has gd without WebP support; using Docker`.
  - `test_missing_php_falls_back`: `CHATCMS_PHP_BIN` missing → docker log, stderr `test: no local PHP; using Docker`.
  - `test_neither_fails_with_both_ways_out`: both missing → exit 2, empty log, stderr contains `PHP 8.3+` and `Docker`.
  - `test_forced_docker_without_docker_fails`: `CHATCMS_DOCKER=1`, docker missing, qualifying php → exit 2, empty log.
  - `test_tool_exit_code_is_kept`: qualifying php, `FAKE_PHP_EXIT=3` → exit 3.
  - `test_lint_runs_phpcs_without_a_tty_in_docker`: `scripts/lint --docker` → log
    `"docker\ncompose\nrun\n--rm\n-T\ndev\napp/vendor/bin/phpcs\n--\n"`.
- [ ] **Step 2: Run them, expect failure** — `docker compose run --rm dev app/vendor/bin/phpunit tests/Integration/Tools/DevScriptsTest.php`.
- [ ] **Step 3: Implement the helper and the two scripts; write the fakes.**
- [ ] **Step 4: Run them, expect PASS.** Then for real: `scripts/test` (inside-out check: on this machine it picks
  Docker when local PHP lacks gd and says so), `scripts/test --docker` (full suite passes), `scripts/lint`.
- [ ] **Step 5: Docs.** CONTRIBUTING Development: replace "Everything runs in Docker…" with: local PHP 8.3+ with the
  extensions above plus Composer (`composer install`), or Docker (`docker compose run --rm dev composer install`);
  `scripts/test` and `scripts/lint` use local PHP when it qualifies, otherwise Docker, `--docker` or
  `CHATCMS_DOCKER=1` forces the container; `scripts/test-http`, `scripts/release` and `scripts/css`'s pinned Tailwind
  need Docker (or `TAILWINDCSS`). `docs/customizing.md:97`: "The local preview runs in Docker (it needs Apache)."
- [ ] **Step 6: Commit** — `feat(dev): run tests and lint on local PHP when it qualifies`.

### Task 3: Composer resolves for PHP 8.3

**Files:** Modify: `composer.json`, `composer.lock`

- [ ] **Step 1:** Add `"platform": {"php": "8.3.0"}` under `config` in `composer.json`.
- [ ] **Step 2:** `docker compose run --rm dev composer update --lock --no-interaction`.
- [ ] **Step 3: Verify** — `git diff composer.lock` changes only `content-hash` and adds `"platform-overrides": {"php":
  "8.3.0"}` (no package versions); `docker compose run --rm dev composer validate` reports valid;
  `docker compose run --rm dev composer install` reports nothing to install.
- [ ] **Step 4: Commit** — `build(composer): resolve dependencies for PHP 8.3 on any PHP`.

### Task 4: Commit hook without Docker

**Files:** Modify: `CONTRIBUTING.md` (Commit messages), `.agents/skills/commit-messages/SKILL.md`

- [ ] **Step 1: Verify the shell run mode works with this config** (`captainhook.json` has `run.git: /repo/.git`, meant
  for Docker). On the host: `app/vendor/bin/captainhook install -f --only-enabled --run-mode=shell`; check
  `git diff captainhook.json` is empty; commit a throwaway change on a scratch branch with an invalid message
  (`bad message`) → rejected, then a valid one → accepted; delete the branch and reinstall the Docker hook
  (`docker compose run --rm dev app/vendor/bin/captainhook install -f --only-enabled`). If the shell mode fails
  because of `run.git`, stop and report: the fix changes `captainhook.json` and needs a decision.
- [ ] **Step 2: Docs.** CONTRIBUTING Commit messages and the skill's "enable the check" line: the hook install for
  Docker (unchanged) and for local PHP (`app/vendor/bin/captainhook install -f --only-enabled --run-mode=shell`). The
  skill's validate step gets the local form next to the Docker one:
  `app/vendor/bin/conventional-commits validate --config conventional-commits.json "$(cat .git/COMMIT_DRAFT)"`.
- [ ] **Step 3: Commit** — `docs(dev): install and run the commit hook without Docker`.

### Task 5: CI on every push and pull request

**Files:** Create: `.github/workflows/ci.yml`. Modify: `.github/workflows/release.yml`, `CONTRIBUTING.md` (Releasing)

- [ ] **Step 1: `ci.yml`** — `on: push` (branches only, `tags-ignore: ['**']`) and `pull_request`; `concurrency`
  per ref with `cancel-in-progress: true`; `permissions: contents: read`.
  - job `test`: `strategy.fail-fast: false`, matrix `php: ['8.3', '8.6']`; `actions/checkout@v7`;
    `shivammathur/setup-php@v2` with `php-version: ${{ matrix.php }}`, `extensions: json, mbstring, openssl, curl, gd,
    fileinfo, exif, zip`, `tools: composer`, `coverage: none`; `composer install --no-interaction --no-progress`;
    `scripts/lint`; `scripts/test`. The scripts must print `local PHP 8.3.x` / `8.6.x`, not fall back to Docker.
  - job `test-http`: the same UID/GID, buildx and cached dev-image steps as `release.yml`, then the Docker
    `composer install` and `scripts/test-http`.
- [ ] **Step 2: `release.yml`** — job-level `env: CHATCMS_DOCKER: '1'` next to `TAG`, with a comment: the runner has
  its own PHP; the release tests on the 8.3 image.
- [ ] **Step 3: Verify locally on PHP 8.6 before pushing** —
  `docker run --rm -v "$PWD":/repo -w /repo php:8.6-cli sh -c 'apt-get update -qq && apt-get install -yqq libpng-dev libjpeg-dev libwebp-dev libzip-dev rsync >/dev/null && docker-php-ext-configure gd --with-jpeg --with-webp >/dev/null && docker-php-ext-install -j4 gd zip exif >/dev/null && scripts/test'`
  → prints `test: local PHP 8.6.x`. Report the result as it is; failures that come from PHP 8.6 itself are findings
  for the user, not something to fix in this plan.
- [ ] **Step 4: Validate both workflows' YAML** (`python3 -c 'import yaml,sys; [yaml.safe_load(open(f)) for f in sys.argv[1:]]' .github/workflows/*.yml`).
- [ ] **Step 5: Docs.** CONTRIBUTING Releasing/Development: `ci.yml` runs lint and tests on PHP 8.3 and 8.6, and
  `scripts/test-http`, on every push and pull request.
- [ ] **Step 6: Commit** — `ci: test PHP 8.3 and 8.6 on every push and pull request`.
