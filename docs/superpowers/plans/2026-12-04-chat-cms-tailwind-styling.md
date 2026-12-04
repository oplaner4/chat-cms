# Tailwind default styling Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the hand-written CSS of the shipped site templates with Tailwind CSS v4. The CSS is built without Node, committed, inlined into each page, and guarded against going stale.

**Architecture:**
- A pinned standalone Tailwind executable, installed in the `dev` image, builds `app/styles/site.css` into `app/templates/site.css`.
- The new `./css` script runs the build in Docker, or on the host when the executable there has the pinned version.
- The layout inlines the built file through a new Twig function.
- The first line of the built file carries a fingerprint of the styles and templates. `StyleFingerprint` (PHP) and `./css` compute it the same way, and a test, `cms check` and `./release` compare it.

**Tech Stack:** PHP 8.3, Twig 3, PHPUnit 12, POSIX sh, Docker, Tailwind CSS v4 standalone CLI with `@tailwindcss/typography`.

**Spec:** `docs/superpowers/specs/2026-12-04-tailwind-default-styling-design.md` (amends `docs/superpowers/specs/2026-12-03-chat-managed-website-design.md`).

**Style guide:** `.agents/skills/tailwind-design-system/SKILL.md` (also linked from `.claude/skills/`), as adapted by the spec's decisions 4–6.

## Global Constraints

- **No Node, ever.** No `package.json`, no npm, and no Play CDN or other `<script>` on the live site.
- PHP 8.3 with `declare(strict_types=1)` in every PHP file, namespace `ChatCms\`, PSR-4 from `app/src/`.
- Every command runs through `docker compose run --rm dev …`. Tests: `./t` (PHPUnit). HTTP tests: `./t-http`.
- The live CSP in `FixedRoutes::csp()` stays unchanged.
- Today's look carries over one-to-one, light and dark. The only exception is OKLCH rounding, which must not be visible.
  (Note: the user relaxed this on 2026-12-04; see the styling spec.)
- Templates use semantic tokens only: no palette colours (`bg-blue-500`) and no arbitrary values (`max-w-[70ch]`). Missing values are added to `@theme`.
- Dark mode is driven by `@media (prefers-color-scheme: dark)`. There is no `.dark` class and no JavaScript.
- **Fingerprint banner, exact first line of `app/templates/site.css`:** `/*! chat-cms-styles <64 lower-case hex> */`
- **Fingerprint algorithm (exact):**
  1. Take every file under `<app>/styles` and `<app>/templates`, recursively.
  2. Skip any file or folder whose name starts with `.`, and skip `templates/site.css`.
  3. Each file's path is relative to `<app>` with `/` separators, e.g. `styles/site.css`.
  4. Sort the paths by byte order.
  5. For each file, write the line `<sha256 hex of the file>␠␠<relative path>\n` (two spaces, the format `sha256sum` prints).
  6. The fingerprint is the SHA-256 hex of all lines concatenated.
  7. A path containing a backslash or a newline is an error in both implementations.
- `app/styles/tailwind.lock` is the only place the Tailwind version and checksums are written down. It has three lines:
  ```
  version 4.x.y
  sha256 linux-x64 <hex>
  sha256 linux-arm64 <hex>
  ```
- Commits follow the repository's `commit-messages` skill (Conventional Commits), end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`, and never include `app/config.php`, `data/` or `.env`.

## Review Focus

1. **A template edited without running `./css`.** `cms check`, `./t` and `./release` must all fail and name `./css` as the fix (Task 4).
2. **Output from `./css --watch`, which has no banner.** It must count as stale, not pass silently (Task 4).
3. **A forker who removes Tailwind** (deletes `app/styles/site.css`). The check must report "not used" as ok, not fail (Task 2 and Task 4).
4. **Template file names with spaces.** The shell and PHP fingerprints must still agree (Task 2).
5. **Markdown content in dark mode.** Headings, links, code and quotes must stay readable through `prose dark:prose-invert` (Task 5, visual check).

---

### Task 1: Pinned Tailwind in the dev image

**Files:**
- Create: `app/styles/tailwind.lock`
- Modify: `Dockerfile.dev`, `compose.yaml` (dev service environment)
- Commit as-is (already present, untracked): `.agents/skills/tailwind-design-system/**`, `.claude/skills/tailwind-design-system` (symlink), `skills-lock.json`

**Interfaces:**
- Produces:
  - `/usr/local/bin/tailwindcss` inside the `dev` image, at the version in `tailwind.lock`.
  - The environment variable `CHATCMS_IN_DOCKER=1` in the `dev` service.

- [ ] **Step 1: Choose the version.** Take the latest stable v4 release from `https://github.com/tailwindlabs/tailwindcss/releases`. Download `tailwindcss-linux-x64` and `tailwindcss-linux-arm64` for that tag into a scratch folder and record their SHA-256 in `app/styles/tailwind.lock` in the exact three-line format. If the download is blocked by permissions, stop and report BLOCKED. Don't look for a workaround.
- [ ] **Step 2: Install it in the image.** In `Dockerfile.dev`:
  - add `curl ca-certificates` to the apt list;
  - `COPY app/styles/tailwind.lock /tmp/tailwind.lock`;
  - map `TARGETARCH` (`amd64` → `x64`, `arm64` → `arm64`; anything else fails the build);
  - download `https://github.com/tailwindlabs/tailwindcss/releases/download/v<version>/tailwindcss-linux-<arch>` to `/usr/local/bin/tailwindcss`;
  - verify it with `sha256sum -c` against the lock line, so a mismatch fails the build;
  - `chmod 0755` it.
- [ ] **Step 3: Mark the dev container.** In `compose.yaml`, add `CHATCMS_IN_DOCKER: "1"` to the dev service's environment.
- [ ] **Step 4: Build and confirm the typography plugin.**
  - Run `docker compose build dev`, then `docker compose run --rm dev tailwindcss --help | head -1`. Expected: a line containing `v<version>`.
  - Write a two-line probe outside the repository, e.g. in `/tmp` inside the container: `@import "tailwindcss"; @plugin "@tailwindcss/typography";` plus an HTML file using `prose`. Build it with the image's executable and `--minify`.
  - Expected: the build succeeds and the output contains `.prose`.
  - If the plugin can't be loaded, stop and report BLOCKED with the error text (spec: don't vendor or work around it).
  - Record the probe's output size in the report.
- [ ] **Step 5: Run the suite.** `./t`. Expected: the same pass count as before (889 tests, 10 skipped), because nothing else changed.
- [ ] **Step 6: Commit.** Two commits:
  1. `build(dev): pin the standalone Tailwind CLI in the dev image`: lock file, Dockerfile, compose.
  2. `chore(skills): add the Tailwind design-system skill`: the three untracked skill paths.

### Task 2: StyleFingerprint and the `./css` script

**Files:**
- Create: `app/src/Render/StyleFingerprint.php`, `css` (repository root, executable, POSIX sh), `tests/Unit/Render/StyleFingerprintTest.php` (it may be an Integration test if it touches the filesystem: put it under `tests/Integration/Render/`)
- Modify: `app/src/Paths.php` (add `styles()`)

**Interfaces:**
- Consumes:
  - `Paths::templates()`;
  - `Paths::$app`;
  - the `dev` image from Task 1;
  - `CHATCMS_IN_DOCKER`.
- Produces:
  - `Paths::styles(): string`: returns `$this->app . '/styles'`.
  - `StyleFingerprint::BANNER_PATTERN`: `'#^/\*! chat-cms-styles ([0-9a-f]{64}) \*/#'`.
  - `StyleFingerprint::current(Paths $p): ?string`: the fingerprint, or `null` when `styles/site.css` does not exist (Tailwind not in use). It throws `\RuntimeException` for a path containing `\` or a newline, or for an unreadable file.
  - `StyleFingerprint::built(Paths $p): ?string`: the hash from the first line of `templates/site.css`, or `null` when the file or its banner is missing.
  - `StyleFingerprint::isCurrent(Paths $p): bool`: `current() === null || current() === built()`.
  - **The `./css` command line:**
    - `./css`: builds `app/templates/site.css` with the banner.
    - `./css --watch`: rebuilds on change, without the banner.
    - `./css --fingerprint [app-dir]`: prints the fingerprint and needs no Tailwind executable.

- [ ] **Step 1: Write the failing PHP tests.** They work against a temp app folder (`TempSite` or a plain temp dir):
  - `test_current_is_null_without_styles_source`: `current()` is null, and `isCurrent()` is true.
  - `test_current_matches_the_documented_algorithm`:
    - create `styles/site.css` = `a`, `templates/layout.html.twig` = `b`, `templates/site.css` = anything, and `templates/.hidden` = `c`;
    - the expected value is `hash('sha256', hash('sha256','a') . "  styles/site.css\n" . hash('sha256','b') . "  templates/layout.html.twig\n")`, listed in sorted order;
    - `templates/site.css` and `.hidden` are excluded.
  - `test_changing_a_template_changes_the_fingerprint`.
  - `test_built_reads_the_banner_and_is_null_without_it`: covers the banner, no banner (watch output), and no file.
  - `test_is_current_compares_banner_with_sources`.
  - `test_path_with_backslash_is_rejected`: skip it on file systems that refuse such names.
  - `test_shell_and_php_agree`:
    - give file names with spaces and a nested folder;
    - run `sh <repo>/css --fingerprint <app-dir>` with `exec` from inside the dev container;
    - assert the output equals `current()`.
- [ ] **Step 2: Run them.** `./t --filter StyleFingerprint`. Expected: they fail because the class and the `css` script don't exist. Paste the failure into the report.
- [ ] **Step 3: Implement `StyleFingerprint` and `Paths::styles()`.** Follow the exact algorithm in Global Constraints. Skipping dot names at every level mirrors `CodeHash`.
- [ ] **Step 4: Implement `css`.**
  - It starts with `set -eu`.
  - **`--fingerprint [dir]`** (default `app` next to the script):
    - `find styles templates` with dot names pruned and `templates/site.css` excluded, then `-print0`, `LC_ALL=C sort -z`, `xargs -0` and the sha256 tool, piped into the sha256 tool again; print the hex only.
    - The sha256 tool is `sha256sum`, or `shasum -a 256` when that is missing.
    - It fails on a path with a backslash or a newline.
  - **Build and watch**, when `CHATCMS_IN_DOCKER` is unset and `docker` is on `PATH`: re-run itself as `docker compose run --rm dev ./css "$@"`. Use `-T` except for `--watch`. Export `UID` and `GID` the same way `./release` does.
  - **Otherwise:**
    - Use `${TAILWINDCSS:-tailwindcss}`.
    - Compare the version from `--help` with `tailwind.lock`. On a mismatch or a missing executable, exit 1 with `css: Tailwind CSS v<pinned> is required (found: <found or none>); install it or set TAILWINDCSS`.
    - Build: `-i app/styles/site.css -o <tmp> --minify`, then write the banner line plus the tmp file to `app/templates/site.css` atomically (tmp file and `mv`).
    - `--watch` writes straight to `app/templates/site.css` without the banner, and first prints `css: watch output has no fingerprint; run ./css before committing`.
  - With `app/styles/site.css` missing, build and watch exit 1 with a clear message.
- [ ] **Step 5: Run the tests.** `./t --filter StyleFingerprint`, then `./t`. Expected: all pass.
- [ ] **Step 6: Commit.** `feat(styles): add the style fingerprint and the css build script`.

### Task 3: Tailwind source, inlined stylesheet, templates rewritten

**Files:**
- Create: `app/styles/site.css`, `app/templates/site.css` (generated by `./css`), `app/templates/components/button.html.twig`
- Modify:
  - `app/src/Render/TwigFactory.php` (add `inline_css`);
  - `app/templates/layout.html.twig`, `page.html.twig` if it carries classes, `404.html.twig`, and `blocks/*.html.twig`;
  - `tests/Integration/ShippedThemeTest.php`;
  - a Twig unit test for `inline_css` (new `tests/Integration/Render/InlineCssTest.php`).

**Interfaces:**
- Consumes: `./css` and the `StyleFingerprint` banner (Task 2).
- Produces:
  - **The Twig function `inline_css(name: string): string`**, marked `is_safe html`:
    - It reads `<templates>/<name>`. The name must match `^[a-z0-9-]+\.css$`; otherwise it throws `\Twig\Error\RuntimeError`.
    - A missing file returns `''`.
    - It throws `RuntimeError` if the content contains `</style` (case-insensitive).
  - **Tokens in `@theme`:** `--color-background`, `--color-foreground`, `--color-muted-foreground`, `--color-muted`, `--color-border`, `--color-primary`, `--color-primary-foreground`, `--color-warning`, `--color-warning-foreground`, and a container token for 70ch (e.g. `--container-content: 70ch`).

- [ ] **Step 1: Write the failing tests.**
  - In `InlineCssTest`:
    - `test_inlines_the_file_unescaped`: CSS containing `>` and `"` comes out byte-identical.
    - `test_missing_file_is_empty`.
    - `test_rejects_bad_names`: `../x.css`, `x.twig`, `X.css`.
    - `test_rejects_closing_style_tag`.
  - In `ShippedThemeTest`:
    - `test_layout_has_no_external_requests_or_scripts`: keep every assertion, but match the dark-mode media query as `/prefers-color-scheme:\s*dark/`, and also assert that the page contains `chat-cms-styles` and `.prose`.
    - `test_shipped_templates_use_raw_only_after_markdown`: the file count becomes 10, which includes `site.css` and `components/button.html.twig`. Only `.twig` files are checked for `raw`.
- [ ] **Step 2: Run them.** `./t --filter 'InlineCss|ShippedTheme'`. Expected: they fail. Paste the failure into the report.
- [ ] **Step 3: Implement `inline_css` in `TwigFactory`.**
- [ ] **Step 4: Write `app/styles/site.css`.**
  - It contains `@import "tailwindcss";`, `@plugin "@tailwindcss/typography";` and `@source "../templates";`.
  - `@theme` holds today's light values from `layout.html.twig`, converted to OKLCH (accent → `primary`, soft → `muted`, line → `border`, warn → `warning`).
  - A `@media (prefers-color-scheme: dark) { :root { … } }` block overrides the same tokens with today's dark values.
  - `@layer base` covers what Markdown and the layout need outside `prose`: body font, background and colour; `color-scheme`; links using `primary` with today's underline offset and hover thickness; the `:focus-visible` outline; and `img` max-width.
- [ ] **Step 5: Rewrite the templates with Tailwind classes, one-to-one with today's rules.**
  - Today's rules are the `<style>` block in `layout.html.twig` on main, the source of truth.
  - The `<style>` block becomes `<style>{{ inline_css('site.css') }}</style>`.
  - Markdown output (the text block, column bodies, the footer) is wrapped in `prose dark:prose-invert max-w-none`. Its colours are mapped to the tokens through the typography plugin's documented `--tw-prose-*` variables in `@layer base` or on the wrapper.
  - The CTA uses `{% include 'components/button.html.twig' with {href: …, label: …} %}`; the partial holds the button classes.
  - Keep these marker classes (no CSS attached) because tests and forkers hook onto them: `block`, `block-<type>` and `preview-bar`.
- [ ] **Step 6: Build.** `./css`. Expected: `app/templates/site.css` starts with the banner. `./css --fingerprint` prints the same hash. Record the file size and the gzipped size in the report.
- [ ] **Step 7: Run the tests.** `./t`, then `./t-http`. Expected: all pass. Update any other markup assertion only where it asserted a removed class name, and list each such change in the report.
- [ ] **Step 8: Commit.** `feat(templates): style the shipped templates with Tailwind`.

### Task 4: Stale-stylesheet guards

**Files:**
- Modify: `app/src/Ops/Health/LocalChecks.php`, `tests/Integration/Ops/LocalChecksTest.php`, `release`
- Create: `tests/Integration/ShippedStylesTest.php`

**Interfaces:**
- Consumes: `StyleFingerprint::current/built/isCurrent`.
- Produces:
  - **The local check `styles_built`**, which is part of `LocalChecks::run()`, right after `templatesRaw`:
    - `ok` / `Tailwind is not used (no app/styles/site.css)` when `current()` is null;
    - `ok` / `The stylesheet matches the templates` when they match;
    - `fail` / `app/templates/site.css is out of date or was built by ./css --watch: run ./css and upload app/templates/site.css` otherwise.

- [ ] **Step 1: Write the failing tests.**
  - `LocalChecksTest`:
    - `test_styles_built_ok_when_not_used`;
    - `test_styles_built_ok_when_current`;
    - `test_styles_built_fails_after_template_edit`;
    - `test_styles_built_fails_without_banner`.
  - `ShippedStylesTest::test_shipped_stylesheet_is_current`: `StyleFingerprint::isCurrent(Paths::fromApp(<repo>/app))` is true, and `current()` is not null. The failure message tells the developer to run `./css`.
- [ ] **Step 2: Run them.** `./t --filter 'LocalChecks|ShippedStyles'`. Expected: the new LocalChecks tests fail; `ShippedStylesTest` passes. Paste the output into the report.
- [ ] **Step 3: Implement `styles_built`.**
- [ ] **Step 4: Add the check to `./release`.**
  - After step 2 (composer install), run `docker compose run --rm -T --no-deps dev php -r` with the archive's `app/vendor/autoload.php`.
  - Exit 1 with `release: app/templates/site.css is out of date; run ./css and commit it` unless `StyleFingerprint::isCurrent(Paths::fromApp('$build/src/app'))` is true.
  - `app/styles/` stays in the bundle, because `cms check` on the server needs it.
- [ ] **Step 5: Verify.**
  - Run `./t` and expect everything to pass.
  - Then, in a scratch commit on a throwaway branch, append a space to a template. Expect `./release test` to fail with the message, and `docker compose run --rm dev php app/bin/cms check` to show `styles_built` failing.
  - Delete the throwaway branch, and record both outputs in the report.
- [ ] **Step 6: Commit.** `feat(ops): fail checks and releases on a stale stylesheet`.

### Task 5: Docs and visual check

**Files:**
- Modify: `README.md` (new "Styling" section after "Content and templates"; "Development" gains `./css`), `docs/superpowers/specs/2026-12-03-chat-managed-website-design.md` (§18 gets an amendment pointing to the styling spec), `docs/superpowers/plans/2026-12-03-chat-cms-roadmap.md` (new row 6, "Tailwind default styling", depends on 1, status done once merged)

- [ ] **Step 1: README "Styling".**
  - The styles live in `app/styles/site.css` (Tailwind v4, tokens in `@theme`).
  - Edit templates, run `./css` (Docker, or a host executable at the pinned version from `app/styles/tailwind.lock`), and commit or upload `app/templates/site.css` with the templates.
  - `./css --watch` is for editing only.
  - `cms check` reports `styles_built`.
  - To drop Tailwind, delete `app/styles/site.css` and write plain CSS in the layout.
  - Agents style templates with the `tailwind-design-system` skill.
  - No commit-message content (standing rule).
- [ ] **Step 2: Spec amendment and roadmap row.**
- [ ] **Step 3: Visual check, done by the controller.**
  - Render the home page and `/about/` from main (before) and from this branch (after) with `cms render`, and open both via the `web` service.
  - Take Playwright screenshots in light and dark colour schemes at 390 px and 1280 px.
  - Compare them. Any visible difference other than OKLCH rounding goes back to Task 3.
- [ ] **Step 4: Run the suites.** `./t`. Expected: all pass.
- [ ] **Step 5: Commit.** `docs(styles): document the Tailwind styling workflow`.
