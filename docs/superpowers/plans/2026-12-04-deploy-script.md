# Deploy Script and Workflow Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `scripts/deploy` puts the committed HEAD of a fork onto an SSH host (build, preview, confirm, sync, render,
verify), and `.github/workflows/deploy.yml` runs the same script from GitHub Actions.

**Architecture:** One bash script holds every rule that protects the server (rsync flags, excludes, the `cms` calls);
the workflow only sets up SSH and calls `scripts/deploy --yes`. Tests run the real script and the real rsync against a
temporary "server" folder through a fake `ssh` that runs commands locally.

**Tech Stack:** bash, rsync, ssh, curl; PHPUnit 12 integration tests in the dev Docker image; GitHub Actions.

**Spec:** `docs/superpowers/specs/2026-12-04-deploy-script-design.md`

## Global Constraints

- Settings: `DEPLOY_TARGET` (required, `[user@]host`), `DEPLOY_PORT`, `DEPLOY_APP` (default `app`), `DEPLOY_PUBLIC`
  (default `public_html`), `DEPLOY_DATA` (default: next to `app/`), `DEPLOY_PHP` (default `php`), `DEPLOY_URL`
  (`https://…`, optional). Locally from a gitignored `deploy.env` (`KEY=value` lines, read, never sourced); a
  variable already in the environment wins.
- `app/`: `rsync -rlt -z -s --delete --delay-updates --exclude /config.php`. Web root: `rsync -rlt -z -s
  --delay-updates`, **never `--delete`**, plus `--exclude /<app relative to web root>/` when `app/` is inside it.
  `app/` is synced first.
- Every `cms` call over SSH: `cd ~ && CHATCMS_PUBLIC=<abs web root> [CHATCMS_DATA=<abs data>] <DEPLOY_PHP>
  <DEPLOY_APP>/bin/cms …`, server paths quoted with `printf %q`.
- The server's PHP must be ≥ 8.3 (`<DEPLOY_PHP> -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);'`), checked before the build.
- Installed = the first line of `cms status` is not `Live release: none`.
- Verify: `cms check` failures are warnings; the deploy fails only on a failed render, or `DEPLOY_URL/` not answering 200.
- Never deploy, overwrite or delete: `public_html/releases/`, `public_html/media/`, `data/`, `app/config.php`.
- Internal test overrides, named in the script's header comment, not in the user docs: `DEPLOY_SSH` (default `ssh`,
  used for ssh calls and `rsync -e`) and `DEPLOY_SOURCE` (a prepared folder to deploy; skips `scripts/release` and
  the unzip). The spec's `DEPLOY_ZIP` becomes `DEPLOY_SOURCE`: a folder avoids zipping `vendor/` in every test.
- Workflow: manual (`workflow_dispatch`), push to `main` as a commented opt-in; the not-configured check is a step,
  never a job-level `if:`; never `StrictHostKeyChecking=no` or `ssh-keyscan`.
- Commit messages: Conventional Commits (the `commit-messages` skill in `.agents/skills`).

## Review Focus

- A web root not named `public_html` (`www/`): the render must land in it, not next to `app/`.
- Server paths with a space: rsync, `cd` and the `cms` call must all work.
- A run without a terminal and without `--yes` (CI misconfigured, piped input): refuse, change nothing.
- A host whose CLI `php` is old: stop before building, naming `DEPLOY_PHP`.
- `DEPLOY_PUBLIC` equal to `DEPLOY_APP`, or the web root inside `app/`: refuse before any rsync (`--delete` on `app/`
  would wipe the site).

---

### Task 1: Settings, server check and dry run

**Files:**
- Create: `scripts/deploy`, `tests/Support/fake-ssh`, `tests/Integration/Tools/DeployScriptTest.php`
- Modify: `Dockerfile.dev` (add `rsync` to the `apt-get install` list)

**Interfaces:**
- Produces: `scripts/deploy [--dry-run] [--yes]`; exit 0 success, 1 failure, 2 bad usage or settings.
  Internal functions later tasks extend: `load_settings`, `remote <command string>` (runs over `$DEPLOY_SSH` with
  port and, without a terminal, `-o BatchMode=yes`), `cms_cmd <args…>` (echoes the remote `cms` command string per
  Global Constraints), `rsync_app <extra flags…>`, `rsync_public <extra flags…>`, `prepare_source` (sets `src` to
  `DEPLOY_SOURCE`, or builds and unzips into `dist/.deploy/`).
- Produces (tests): `tests/Support/fake-ssh`: skips options (`-p X`, `-o X`, `-e`, other `-x`), drops the host
  argument, then `exec sh -c "$*"` with `HOME` unchanged. `DeployScriptTest::deploy(array $env, string ...$args):
  array{int, string, string}` (code, stdout, stderr; stdin is a pipe, never a terminal) and
  `DeployScriptTest::server(string $layout = 'next-to'): void`, which builds the fake server under a temp `HOME`:
  `app/` (the repository's `bin`, `src`, `schema.php`, `templates`, `templates-system`, `styles`, `vendor` as a
  symlink to the repository's, plus `config.php` with `base_url`), installed with `cms init`, then a stale
  `app/src/Obsolete.php`; and a source folder (same `app/` without `config.php`, without `Obsolete.php`, with one
  changed file; `public_html/index.php`, `.htaccess`, `media/.htaccess`). Layouts: `next-to` (`~/app`,
  `~/public_html`), `inside` (`~/public_html/app`, data in `~/public_html/data`), `www` (`~/app`, `~/www`),
  `spaces` (`~/my site/app`, `~/my site/public_html`).

- [ ] **Step 1: Rebuild the dev image with rsync**

Run: `docker compose build dev && docker compose run --rm -T dev rsync --version`
Expected: `rsync  version 3.x`

- [ ] **Step 2: Write the failing tests**

Each sets `DEPLOY_SSH=<repo>/tests/Support/fake-ssh`, `DEPLOY_SOURCE`, `HOME`, `DEPLOY_TARGET=test@server` unless
the test is about it.

```php
public function test_missing_target_is_refused_before_anything(): void
// DEPLOY_TARGET unset → code 2, stderr contains 'DEPLOY_TARGET', server unchanged
public function test_unsafe_settings_are_refused(): void
// each separately → code 2, server unchanged:
// DEPLOY_TARGET='-oProxyCommand=x', DEPLOY_APP='../app', DEPLOY_PUBLIC='app' (equal to DEPLOY_APP),
// DEPLOY_PUBLIC='app/public' (inside app/), DEPLOY_URL='http://x', DEPLOY_APP="a\nb"
public function test_old_server_php_is_refused_before_the_build(): void
// DEPLOY_PHP='/bin/false' → code 1, stderr contains 'DEPLOY_PHP'
public function test_dry_run_lists_changes_and_deletions_and_changes_nothing(): void
// '--dry-run' → code 0; stdout lists 'app/src/Obsolete.php' under a 'Will be deleted' heading
// and the changed file; a hash of every file under HOME is identical before and after
public function test_settings_come_from_deploy_env_and_environment_wins(): void
// a deploy.env in the working dir with DEPLOY_TARGET=test@server and DEPLOY_APP=wrong;
// environment DEPLOY_APP=app → '--dry-run' code 0 (deploy.env is read relative to the repository root:
// the test points DEPLOY_ENV_FILE, a third internal override, at its temp file)
```

- [ ] **Step 3: Run them to see them fail**

Run: `docker compose run --rm -T dev app/vendor/bin/phpunit --filter DeployScriptTest`
Expected: FAIL (`scripts/deploy` does not exist)

- [ ] **Step 4: Implement settings, validation, `remote`, `cms_cmd`, the PHP check, `prepare_source` and the preview in `scripts/deploy`**

Order in the script: parse args → `load_settings` (file then environment; validate per spec §5.1; derive
`app_in_public` when `DEPLOY_APP` is under `DEPLOY_PUBLIC`) → `command -v rsync ssh` → warn on `git status
--porcelain` output → PHP check → `prepare_source` (`scripts/release "deploy-$(git rev-parse --short HEAD)"`, unzip
into an emptied `dist/.deploy/`, `trap` removes it) → preview (both rsyncs with `--dry-run --itemize-changes`;
`*deleting` lines under "Will be deleted from app/ (N):", the rest under "Will change (N):") → `--dry-run` exits 0.
Add `DEPLOY_ENV_FILE` to the overrides comment. Update the spec's §5.6 `DEPLOY_ZIP` mention to `DEPLOY_SOURCE`.

- [ ] **Step 5: Run the tests**

Run: `docker compose run --rm -T dev app/vendor/bin/phpunit --filter DeployScriptTest`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add scripts/deploy tests/Support/fake-ssh tests/Integration/Tools/DeployScriptTest.php Dockerfile.dev docs/superpowers/specs/2026-12-04-deploy-script-design.md
git commit  # feat(deploy): add scripts/deploy settings, server check and dry run
```

### Task 2: Confirm, sync, render and verify

**Files:**
- Modify: `scripts/deploy`, `tests/Integration/Tools/DeployScriptTest.php`

**Interfaces:**
- Consumes: Task 1's functions and test helpers.

- [ ] **Step 1: Write the failing tests**

```php
public function test_without_a_terminal_and_without_yes_nothing_changes(): void
// no flags → code 1, stderr contains '--yes', server unchanged
/** @dataProvider layouts  ('next-to', 'inside', 'www', 'spaces') */
public function test_deploy_keeps_server_only_files_and_renders(string $layout): void
// '--yes' → code 0; config.php content unchanged; data/ files unchanged; the release folder r_0001 and
// releases/.live still there; a file put in media/ before still there; Obsolete.php gone; changed file updated;
// a new release r_0002 exists in THIS layout's web root (www: ~/www/releases/r_0002, and no ~/releases)
public function test_not_installed_site_gets_files_but_no_render(): void
// server() without `cms init` → '--yes' code 0; stdout contains '/setup' and 'cms init'; no releases/r_* folder
public function test_check_failures_are_warnings(): void
// server with allow_setup => true in config.php (a failing check) → '--yes' code 0; output contains 'FAIL'
public function test_unreachable_url_fails_after_deploying(): void
// DEPLOY_URL='https://127.0.0.1:9/' → '--yes' code 1; stderr says the files are already deployed; r_0002 exists
```

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose run --rm -T dev app/vendor/bin/phpunit --filter DeployScriptTest`
Expected: the five new tests FAIL

- [ ] **Step 3: Implement confirm → sync → render → verify in `scripts/deploy`**

Confirm: with `--yes` skip; `[ -t 0 ]` false → error "Not a terminal: pass --yes to deploy without asking", exit 1;
else `read -r -p "Deploy to $DEPLOY_TARGET? [y/N] "`, anything but `y`/`Y` exits 0 with "Nothing deployed."
Sync: `rsync_app`, then `rsync_public`. Render: `remote "$(cms_cmd status)"`; first line `Live release: none` →
print the install steps and exit 0; else `remote "$(cms_cmd render)"`, failure exits 1. Verify: `remote "$(cms_cmd
check)"` with its exit code ignored and a `warning:` line when non-zero; `DEPLOY_URL` set → `curl -fsS -o /dev/null
-w '%{http_code}' --max-time 20 "$DEPLOY_URL/"` must print `200`, else stderr "The files are deployed, but
DEPLOY_URL/ answered <code>…" and exit 1.

- [ ] **Step 4: Run the tests**

Run: `docker compose run --rm -T dev app/vendor/bin/phpunit --filter DeployScriptTest`
Expected: PASS

- [ ] **Step 5: Run the full suite and lint**

Run: `docker compose run --rm -T dev app/vendor/bin/phpunit && scripts/lint`
Expected: OK (skipped allowed), lint exit 0

- [ ] **Step 6: Commit**

```bash
git add scripts/deploy tests/Integration/Tools/DeployScriptTest.php
git commit  # feat(deploy): sync, render and verify
```

### Task 3: Workflow, settings example and docs

**Files:**
- Create: `.github/workflows/deploy.yml`, `deploy.env.example`
- Modify: `.gitignore` (add `/deploy.env`), `docs/operating.md`, `CONTRIBUTING.md`,
  `tests/Integration/Tools/ReleaseBundleTest.php`

- [ ] **Step 1: Write the failing test**

In `ReleaseBundleTest`, add `scripts/deploy`, `deploy.env.example` and `.github/workflows/deploy.yml` to the source
tree of `setUp` (the existing `test_bundle_holds_only_what_goes_onto_the_server` list stays as it is, proving they
are left out).

Run: `docker compose run --rm -T dev app/vendor/bin/phpunit --filter ReleaseBundleTest`
Expected: PASS already (it guards against a future change). If it fails, fix `ReleaseBundle`, not the test.

- [ ] **Step 2: Write `deploy.env.example` and `.gitignore`**

Every setting from Global Constraints, commented, with its default; the header says to copy it to `deploy.env`, that
`deploy.env` is never committed, and that the GitHub workflow takes the same names from the `Production` environment.

- [ ] **Step 3: Write `.github/workflows/deploy.yml`**

Per spec §5.3: triggers (manual, push to `main` commented with a pointer to the docs); `permissions: contents:
read`; job `deploy` with `environment: { name: Production, url: ${{ vars.DEPLOY_URL }} }`, `concurrency: {group:
production, cancel-in-progress: false}`, `timeout-minutes: 20`. Steps: checkout → "Check the deploy is configured"
(empty `vars.DEPLOY_TARGET` → `::notice::` and set an output `skip=true`; every later step has `if:
steps.configured.outputs.skip != 'true'`) → UID/GID, buildx and the dev image exactly as `release.yml` →
`composer install` in the dev container → SSH setup (fail on an empty `secrets.DEPLOY_SSH_KEY` or `secrets.DEPLOY_KNOWN_HOSTS
|| vars.DEPLOY_KNOWN_HOSTS`; `install -d -m 700 ~/.ssh`, key to `~/.ssh/id_ed25519` mode 600, `known_hosts`) →
`scripts/deploy --yes` with `env:` `DEPLOY_TARGET`, `DEPLOY_PORT`, `DEPLOY_APP`, `DEPLOY_PUBLIC`, `DEPLOY_DATA`,
`DEPLOY_PHP`, `DEPLOY_URL` from `vars`. Header comment like `release.yml`'s.

- [ ] **Step 4: Check the workflow**

Run: `docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:latest -color .github/workflows/deploy.yml`
Expected: no output, exit 0

- [ ] **Step 5: Write the docs**

`docs/operating.md`: a section **"Deploy from a fork"** after "Upgrade with rsync", per spec §5.5 (machine setup
incl. Windows/rsync, key pair, host key fingerprint check, `deploy.env`, `scripts/deploy --dry-run` first;
GitHub `Production` environment with the variables and `DEPLOY_SSH_KEY` (a key only for the deploy) and
`DEPLOY_KNOWN_HOSTS`; running the workflow; enabling the push trigger; what the deploy never touches; first install
is not done by it; `DEPLOY_PHP` when the host's CLI PHP is older). Link it from the "With SSH" bullet in "Upgrading
an existing site". `CONTRIBUTING.md`: `scripts/deploy [--dry-run] [--yes]` in the scripts list.

- [ ] **Step 6: Run the full suite**

Run: `docker compose run --rm -T dev app/vendor/bin/phpunit`
Expected: OK

- [ ] **Step 7: Commit**

```bash
git add .github/workflows/deploy.yml deploy.env.example .gitignore docs/operating.md CONTRIBUTING.md tests/Integration/Tools/ReleaseBundleTest.php
git commit  # feat(deploy): add the GitHub workflow and the deploy docs
```
