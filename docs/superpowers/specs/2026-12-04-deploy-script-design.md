# Deploy script and workflow for forks: design

Date: 2026-12-04
Status: draft, reviewed by a builder check

## 1. Intent

A forker whose host offers SSH should be able to put the committed state of their fork onto the server with one
command, from their own machine or from GitHub Actions, without learning the rsync rules that keep the live site and
its uploads safe. The template ships both: `scripts/deploy` and a workflow that calls it.

The manual path (`docs/operating.md`, "Upgrade with rsync") stays for zip users; this automates the same steps for
forks (`scripts/` is not in the release zip).

Prior art: the maintainer's other project (farakurim) deploys a static site the same way: one `scripts/deploy.sh`
holds the SSH target, the rsync flags and the server-only folders and is used by both the maintainer's machine and
`deploy.yml`; a `Production` environment holds `DEPLOY_SSH_KEY` (secret) and `DEPLOY_KNOWN_HOSTS`; the deploy job has
a concurrency group and a timeout; a `verify` step checks the live site. Unlike there, a template can't hard-code the
target: it comes from settings.

## 2. Goals, non-goals, anti-goals

### Goals
- `scripts/deploy` deploys the committed HEAD of the fork: build, show what will change, ask, sync, re-render, verify.
- The same script runs unattended in `.github/workflows/deploy.yml`.
- Both server layouts: `app/` next to the web root, and `app/` inside it.
- A dry run that changes nothing.

### Non-goals
- First installation. The deploy is for a site that is installed (setup by `/setup` or `cms init`); on a site that
  isn't, it syncs the files and then says how to install instead of rendering.
- FTP-only hosts (no SSH): they keep the manual FTP steps.
- Deploying uncommitted changes, `data/`, media or `app/config.php`.
- Rolling back code. (Content rollback stays the chat's `rollback`; a code rollback is a deploy of an older commit.)

### Anti-goals (failure even if it "works")
- A deploy deletes or overwrites anything that exists only on the server: `public_html/releases/`,
  `public_html/media/`, `data/`, `app/config.php`.
- The workflow deploys anywhere in upstream or in a fork that hasn't configured it.
- The workflow trusts an unknown host key.
- Settings or keys get committed.

## 3. Constraints (from the current code)

- `scripts/release [version]` builds `dist/chat-cms-<version>.zip` from `git archive HEAD` in the dev Docker image,
  (`git archive` on the machine; Composer, the stylesheet check and the zip in the dev image), with production
  `app/vendor`, and fails on a stale stylesheet. The zip holds `app/` (no `config.php`),
  `public_html/index.php`, `public_html/.htaccess`, `public_html/media/.htaccess`, `README.md`, `LICENSE`, `docs/*.md`.
- PHP writes only to `data/`, `public_html/releases/` and `public_html/media/` at runtime, never into `app/`.
  (`cms check` writes too: a lock test file in `data/locks/`, and it repairs the live pointer. It runs only after a
  real sync, never in a dry run.)
- The CLI finds the web root and `data/` from where `app/` is (`Paths::fromApp`): `public_html/` next to `app/` if it
  exists, else the folder `app/` sits in; `data/` next to `app/`. Only `CHATCMS_PUBLIC` and `CHATCMS_DATA` change
  that. So a web root named `www/` or `htdocs/` is invisible to a bare `cms` call over SSH.
- The command-line `php` on shared hosts is often another version than the one serving the site, and runs as the
  SSH user.
- The CLI: `php <app>/bin/cms render` re-renders the live release; `cms check` runs the local checks (exit 1 when one
  fails); `cms status` shows the live release and code changes.
- The dev image has no `ssh` or `rsync`: they run on the machine (or runner) itself.
- The upstream `release.yml` runs on `v*` tags (zip + GitHub release); forks inherit it.
- The rsync rules were checked by hand on both layouts (commit `0081d71`): `-rlt --delete --delay-updates
  --exclude /config.php` for `app/`, `-rlt --delay-updates` (never `--delete`) for the web root, plus
  `--exclude /app/` there when `app/` is inside it.

## 4. Approaches considered

- **One script used by both paths (chosen).** The workflow is a thin wrapper around `scripts/deploy --yes`, as in
  farakurim. The rules that protect the server live in one place.
- **A marketplace rsync action in the workflow plus a separate local script.** Rejected: the excludes would exist
  twice and could drift, and they are what keep releases and media safe.
- **A PHP tool.** Rejected: PHP adds nothing; rsync and ssh do the work either way.

Workflow trigger: **manual** (`workflow_dispatch`), with **push to `main`** as a documented opt-in (agreed with the
user). Tags are not used: they already mean "build a release zip" in this repository.

## 5. Design

### 5.1 Settings

Environment variables. Locally they come from a gitignored `deploy.env` at the repository root (shell
`KEY=value` lines, read by the script; a variable already set in the environment wins). A committed
`deploy.env.example` documents them. In CI they come from the `Production` environment's variables.

| Variable | Default | Meaning |
|---|---|---|
| `DEPLOY_TARGET` | (required) | `user@host` for ssh and rsync |
| `DEPLOY_PORT` | (ssh's default) | SSH port |
| `DEPLOY_APP` | `app` | path of `app/` on the server, relative to the SSH home folder or absolute |
| `DEPLOY_PUBLIC` | `public_html` | path of the web root on the server, same rules |
| `DEPLOY_DATA` | (next to `app/`) | path of `data/` on the server, only when it isn't next to `app/` |
| `DEPLOY_PHP` | `php` | the PHP command for `cms` on the server (e.g. `php8.3`, `/usr/local/bin/php83`) |
| `DEPLOY_URL` | (none) | the site's base URL; when set, verify requests it |

Validation before anything runs: `DEPLOY_TARGET` set and of the form `[user@]host` without spaces or a leading `-`;
paths without `..` segments, newlines or a leading `-`; `DEPLOY_URL` `https://…` when set. When `DEPLOY_APP` is
inside `DEPLOY_PUBLIC` (the "app/ inside the web root" layout), the script derives the relative path for the extra
exclude. The two paths must not be equal, and the web root must not be inside `app/`.

### 5.2 `scripts/deploy`

Bash. Usage:

```
scripts/deploy [--dry-run] [--yes]
```

Steps:

1. **Check** the settings (5.1) and that `rsync` and `ssh` exist. Warn (don't fail) when the working tree has
   uncommitted changes: they won't be deployed.
2. **Build:** `scripts/release deploy-<short sha>`, then unzip into `dist/.deploy/` (emptied first, removed on
   exit).
3. **Preview:** the `app/` and web-root rsync commands with `--dry-run --itemize-changes`. Print the changed files
   and, separately and prominently, the files that will be deleted from `app/`, with counts.
4. **Confirm:** "Deploy to <target>? [y/N]" unless `--yes`. `--dry-run` stops after step 3. Without a terminal
   and without `--yes`, stop with an error rather than wait.
5. **Sync:** `app/` first (with `--delete`), then the web root (never `--delete`), each with `--delay-updates`,
   `-z`. `app/` goes first so the new `index.php` never runs against old classes for long.
6. **Render:** over ssh, `cms status` (or an equivalent installed check); when installed, `cms render`. When not,
   print the install steps (`allow_setup` → `/setup`, or `cms init`) and stop with success.
7. **Verify:** `cms check` over ssh, its output shown; its failures are **warnings** only, because it tests the
   command-line PHP as the SSH user, which may differ from the site's (extensions, `writable`). The deploy fails
   when the render failed, or when `DEPLOY_URL` is set and `curl` of `DEPLOY_URL/` doesn't answer 200. A failed
   verify exits non-zero and says the files are already deployed (so the next step is to fix and deploy again, or
   ask the agent for `site_health`, which checks the site's own PHP).

Every `cms` call over SSH runs as `cd ~ && CHATCMS_PUBLIC=<DEPLOY_PUBLIC> [CHATCMS_DATA=<DEPLOY_DATA>]
<DEPLOY_PHP> <DEPLOY_APP>/bin/cms …`, the relative paths made absolute on the server first, so the CLI uses the same
web root and `data/` the sync wrote to, whatever the folders are called.

Before step 2, the script checks the server once: `<DEPLOY_PHP> -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);'` over
SSH; when it fails, stop before building and name `DEPLOY_PHP` in the message.

All ssh and rsync calls go through one function that adds the port and `-o BatchMode=yes` in CI (no password
prompts). Remote commands quote the server paths (`printf %q`), since they come from settings.

### 5.3 Workflow `.github/workflows/deploy.yml`

```yaml
on:
  workflow_dispatch:
  # Deploy every push to main: uncomment (docs/operating.md, "Deploy from a fork").
  # push:
  #   branches: [main]
```

- `permissions: contents: read`; `concurrency: { group: production, cancel-in-progress: false }`;
  `timeout-minutes: 20`; `environment: Production` (with `url: ${{ vars.DEPLOY_URL }}` when set).
- First step: when `vars.DEPLOY_TARGET` is empty, a notice ("Deploy is not configured: see …") and the job ends
  green without deploying. It must be a step, not a job-level `if:`: environment variables are only visible once
  the job has entered the `Production` environment, so a job-level `if:` would always see it empty.
- Build the dev image the way `release.yml` does (buildx with the gha cache), pass the runner's UID/GID.
- SSH setup inline: fail when `secrets.DEPLOY_SSH_KEY` or `DEPLOY_KNOWN_HOSTS` (secret or variable) is empty;
  write `~/.ssh/id_ed25519` (600) and `~/.ssh/known_hosts` in a 700 folder. Never `StrictHostKeyChecking=no`, never
  `ssh-keyscan` in the workflow.
- `scripts/deploy --yes`, with the `DEPLOY_*` variables from the environment.
- Action versions: the same style as `release.yml`.

### 5.4 Files

- `scripts/deploy` (executable), `deploy.env.example`; `.gitignore` gains `/deploy.env`.
- `.github/workflows/deploy.yml`.
- `tools/ReleaseBundle` is unchanged: the deploy script and its settings never enter the zip (`scripts/` and dotfiles
  are already excluded; `deploy.env.example` is at the repository root and not in the list of shipped files).

### 5.5 Docs

`docs/operating.md` gains **"Deploy from a fork"** next to "Upgrade with rsync":
- one-time setup on the machine: rsync and ssh (Windows: Git Bash lacks rsync), a key pair whose public key is in
  the hosting account, the host key in `known_hosts` after checking its fingerprint; `deploy.env` from the example;
  `scripts/deploy --dry-run` as the first test;
- GitHub: a `Production` environment with the variables (5.1) and the secret `DEPLOY_SSH_KEY` (a key made for the
  deploy, not a personal one) and `DEPLOY_KNOWN_HOSTS`; how to run the workflow; how to enable the push trigger;
- what the deploy never touches (anti-goals list), and that a first install is not done by it.

`CONTRIBUTING.md` lists `scripts/deploy` with the other scripts.

### 5.6 Tests

The script is tested end to end without a server: rsync accepts a remote shell (`-e`), so a test sets a
`DEPLOY_SSH` override (an internal, documented-in-the-script variable, default `ssh`) to a fake ssh that drops the
host argument and runs the rest locally. Both rsync and the remote `cms` commands then run against a temporary
"server" folder. Tests (PHPUnit, integration, like `ReleaseBundleTest`; they need rsync in the dev image, which the
image gains, or they skip without it):

- both layouts, and a web root named `www/` (`DEPLOY_PUBLIC=www`): the render lands in it; `config.php`, `data/`, `releases/`, the live marker and `media/` survive; a file dropped from
  `app/` is removed; a changed file is updated;
- `--dry-run` changes nothing and lists the deletions;
- no `--yes` and no terminal → refuses;
- bad settings (missing target, `..` in a path, equal paths) → refused before any build;
- not installed → no render, install hint;
- the remote commands are quoted (a path with a space works).

The build step (`scripts/release` and the unzip) may be replaced in the tests by a prepared folder through another internal
override (`DEPLOY_SOURCE`), so the tests don't build Docker images.

## 6. Calls made while writing (not discussed with the user)

- `DEPLOY_DATA` and `DEPLOY_PHP` settings, and every `cms` call passes `CHATCMS_PUBLIC`/`CHATCMS_DATA` (5.1, 5.2).
- `cms check` failures are warnings in verify; the deploy fails only on a failed render or a live URL that doesn't
  answer 200 (5.2, step 7).
- `deploy.env` at the repository root, gitignored; settings already in the environment win.
- The build version is `deploy-<short sha>`.
- The tests use internal overrides (`DEPLOY_SSH`, `DEPLOY_SOURCE`, `DEPLOY_ENV_FILE`) and rsync in the dev image.

## 7. Left to the builder

- The exact output format of the preview.
- How `deploy.env` is parsed (sourcing it is acceptable since it is the user's own file; reading `KEY=value` lines is
  safer and preferred).
- Whether the installed check uses `cms status` output or a new `cms` exit code.
- How rsync gets into the dev image for the tests (apt package).
