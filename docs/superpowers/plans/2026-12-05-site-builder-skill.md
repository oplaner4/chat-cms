# Site Builder Skill Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Seed content moves to a fork-owned `app/seed.php`; the docs say customizing means a fork and gain recipes;
a short, multi-file `chat-cms-site-builder` skill interviews the creator, plans the site and builds it.

**Architecture:** One small core change (installer reads `app/seed.php` through a loader like the schema's), docs
changes in `docs/customizing.md`, `docs/getting-started.md`, `README.md`, and a skill in
`.agents/skills/chat-cms-site-builder/` (linked from `.claude/skills/`) that links to the docs instead of repeating
them.

**Tech Stack:** PHP 8.3, PHPUnit 12, Markdown; agent skills (front matter + Markdown).

**Spec:** `docs/superpowers/specs/2026-12-05-customize-skill-design.md`

## Global Constraints

- Skill folder `.agents/skills/chat-cms-site-builder/` with `SKILL.md` (aim ~120 lines, hard limit 300),
  `interview.md`, `checks.md`, `pitfalls.md` (each aim < 120 lines); symlink `.claude/skills/chat-cms-site-builder ->
  ../../.agents/skills/chat-cms-site-builder` (same style as the existing links).
- Front matter `name: chat-cms-site-builder`; the description says when to use it (building or reshaping a site in a
  chat-cms fork: new site, content model, blocks, pages, templates, styles, colours, fonts, layout, logo, islands,
  interactive widgets) and when not (writing content: the chat; changing chat-cms itself).
- The skill never repeats docs content; it links to sections (`docs/customizing.md#…`, `docs/getting-started.md#…`,
  `docs/operating.md#…`, `CONTRIBUTING.md#development`).
- `app/seed.php` returns `list<array{type: string, id: string, data: array}>`, today's demo content unchanged.
- Out-of-scope needs (collections/blog, forms, third-party scripts) are named, with alternatives, never planned.
- Docs: plain language, the existing style (sentence-case headings, wrapped at 120 columns).
- PHP and tests via `scripts/test` / `scripts/lint`; commit messages per the `commit-messages` skill.

## Review Focus

- A missing, non-array or malformed `app/seed.php` (an entry without `type`/`id`/`data`) fails the install with a
  message naming the file, and leaves no draft entries behind — Task 1 tests.
- `ShippedThemeTest`'s seed test reads `app/seed.php`, so a fork changing the schema without the seed fails in
  development — Task 1 test.
- Every docs link in the skill points at a heading that exists (anchor check) — Task 3 step.
- The skill's `SKILL.md` stays under 300 lines and reads as a workflow, not a copy of the docs — Task 3 review.
- On the release zip (no `scripts/`), the skill stops and points to the fork path instead of editing — Task 3
  scenario.

---

### Task 1: Seed content in `app/seed.php`

**Files:**
- Create: `app/seed.php`, `app/src/Install/SeedFile.php`
- Modify: `app/src/Paths.php` (`seedFile(): string` = `app/seed.php`), `app/src/Install/Installer.php`,
  `tests/Integration/ShippedThemeTest.php` (seed test)
- Delete: `app/src/Install/SeedContent.php`
- Test: `tests/Unit/Install/SeedFileTest.php` (new), existing installer tests

**Interfaces:**
- Produces: `final class ChatCms\Install\SeedFile` with
  `/** @return list<array{type: string, id: string, data: array<string, mixed>}> */ public static function load(string $file): array`;
  throws `\RuntimeException` naming the file when it is missing, does not return a list, or an entry lacks a string
  `type`, a string `id` or an array `data`.
- `Installer::install()` calls `SeedFile::load($this->p->seedFile())` before creating any directory or saving any
  entry, so a broken file leaves nothing behind.

- [ ] **Step 1: Failing tests** — `SeedFileTest`: `test_loads_entries_in_order`, `test_missing_file_names_it`,
  `test_non_list_is_refused`, `test_entry_without_type_id_or_data_is_refused` (data provider: each key missing, and
  `data` a string). An installer test (next to the existing ones): a site whose `app/seed.php` is broken fails
  `install()` with that message and has no draft entries and no `data/installed`. `ShippedThemeTest` seed test loads
  `app/seed.php` via `SeedFile::load` (expected keys unchanged).
- [ ] **Step 2: Run, expect failure** — `scripts/test tests/Unit/Install/SeedFileTest.php tests/Integration/ShippedThemeTest.php` + the installer test file.
- [ ] **Step 3: Implement** — move the four entries from `SeedContent::entries()` into `app/seed.php` verbatim
  (`declare(strict_types=1); return [...];`), add `SeedFile` and `Paths::seedFile()`, switch the installer, delete
  `SeedContent.php`. Test fixtures that install a site (`tests/fixtures/site`, `TempSite`) need an `app/seed.php`
  matching their schema if they install: add it there.
- [ ] **Step 4: Run, expect PASS**; full `scripts/test`, `scripts/lint`; `scripts/release test` and check the zip has
  `app/seed.php` (delete the zip).
- [ ] **Step 5: Commit** — `refactor(install): read the seed content from app/seed.php`.

### Task 2: Docs: customizing means a fork, recipes

**Files:**
- Modify: `docs/customizing.md`, `docs/getting-started.md`, `README.md`

- [ ] **Step 1: Try each recipe in a scratch copy of the repository** (`git worktree add` in the scratchpad or a copy;
  never in the working tree): add a block type (e.g. `hours` with an array of day/time rows) incl. template, seed
  and theme test; add a settings field (e.g. `phone`) with the layout change; change the brand colour and font tokens
  in `app/styles/site.css`; add a logo (`logo` media field in settings, layout `<img>` with alt); change
  `<html lang>`; write starter content in `app/seed.php`. For each: `scripts/css`, `scripts/test`, and `cms init` +
  render in the scratch copy succeed. Note the exact edits; delete the scratch copy afterwards.
- [ ] **Step 2: `docs/customizing.md`** —
  - "Content and templates": customizing happens in a fork; the loop (edit, `scripts/css` / `scripts/js`,
    `scripts/test`, local preview, commit, `scripts/release` then upload and `rerender`, or `scripts/deploy`);
    `app/seed.php` is the starter content of a new install; agents use the `chat-cms-site-builder` skill in
    `.agents/skills` (linked from `.claude/skills`). Remove the "edit on your computer, upload by FTP" framing as the
    way to customize.
  - New "Recipes" section after "Content and templates": one short subsection per recipe from Step 1 (minimal
    snippet each) plus "Add an island" linking to "Interactive islands".
  - "Schema changes on a live site": `content_valid` in `site_health`, the render refusing content that doesn't fit
    (the old release stays live), additive changes first, breaking changes in two releases with the content moved
    through the chat in between.
- [ ] **Step 3: `docs/getting-started.md`** — intro paths reworded ("Zip: try chat-cms or run it with the stock look;
  all content through the chat" / "Fork: your own look and structure"); Fork section mentions `app/seed.php` and the
  skill. `README.md` "Where to start": the same in one line each.
- [ ] **Step 4: Verify** — every relative link and `#anchor` in the three files resolves (script it: extract
  `](…)` targets, check files and GitHub-style heading slugs); lines ≤ 120 columns where the files already follow it.
- [ ] **Step 5: Commit** — `docs: customize in a fork, with recipes`.

### Task 3: The `chat-cms-site-builder` skill

**Files:**
- Create: `.agents/skills/chat-cms-site-builder/{SKILL.md,interview.md,checks.md,pitfalls.md}`,
  symlink `.claude/skills/chat-cms-site-builder`

**Interfaces:**
- Consumes: the docs sections and anchors from Task 2 (`docs/customizing.md` recipes and the fork loop), and
  `app/seed.php` (Task 1).

- [ ] **Step 1: Load superpowers:writing-skills** and follow it (baseline first, then the skill, then re-test).
- [ ] **Step 2: Baseline runs (RED)** — in a scratch copy of the repository, fresh subagents without the skill get:
  (a) "Build a website for my bakery" with a role-played creator (instructions for the role-player: a small bakery,
  wants hours, location, a few products, warm colours, Czech language, no technical vocabulary); (b) "Add an opening
  hours section"; (c) "Use #0b5fff as the primary colour and Inter as the font"; (d) "Add our logo to the header";
  (e) "Add a FAQ accordion"; (f) "Add a blog". Record what each does wrong (edits before asking, extends the demo,
  jargon, skips `scripts/css`, breaks the seed or the theme tests, plans a blog). Also (g): the same bakery request in
  a folder that looks like the release zip (no `scripts/`).
- [ ] **Step 3: Write the skill** per spec §6.1, aimed at the failures from Step 2, within the size limits, linking to
  the docs instead of repeating them; create the symlink.
- [ ] **Step 4: Re-run the scenarios with the skill (GREEN)** — expected: (a) interviews one question at a time
  without jargon, proposes a plan and waits, then builds in order with a fitting seed, passing `scripts/test` and a
  successful `cms init`; (b)–(e) ask only what the change needs and run the matching checks; (f) says a blog needs
  chat-cms changes and offers alternatives; (g) stops and points to the fork path. Close loopholes found, re-run
  the affected scenario. Summarize the runs in the report (not in the repository).
- [ ] **Step 5: Verify** — line counts (`wc -l`), every docs link and anchor in the skill resolves, the symlink
  resolves, front matter valid.
- [ ] **Step 6: Commit** — `feat(skills): add chat-cms-site-builder`.

### Task 4: Core tests independent of the fork's site (added 2026-12-05 after the scenario runs)

A scenario run building a real site had to edit nine of chat-cms's own test files (CLI, installer, MCP tools…),
because they install the shipped demo (`app/schema.php`, `app/seed.php`, `app/templates/`) and assert its pages
(`about`, the entry count, the `/about/` → `/about-us/` redirect in the HTTP tests). A fork owns those files, so the
core tests must not depend on them.

**Files:**
- Create: `tests/fixtures/demo/` — a frozen copy of today's demo: `schema.php`, `seed.php`, `templates/` (incl. the
  built `site.css`, and the islands files if any core test needs them), and whatever else the core tests read from
  `app/` (check `TempSite::createFromShipped`, `tests/Support/*Harness.php`, `seed_http_redirect.php`,
  `scripts/test-http`, `DeployScriptTest`).
- Modify: `tests/Support/TempSite.php` (a `createDemo()` that copies the fixture; `createFromShipped()` stays for the
  tests that check the fork's own site), every core test that used `createFromShipped()` only to get a working site,
  the harnesses, and the HTTP test setup (`scripts/test-http`, `tests/Support/seed_http_redirect.php`) so the
  throwaway hosts run the demo fixture.
- Keep on `app/`: `ShippedThemeTest`, `ShippedStylesTest`, `ShippedIslandsTest`, and packaging/deploy tests whose
  point is the real `app/` (`ReleaseBundleTest`, `DeployScriptTest` where it ships the app).

- [ ] **Step 1: Prove the coupling (RED)** — in a scratch copy, replace `app/seed.php`, `app/schema.php` and
  `app/templates/` with a small different site (e.g. one page type, one block, a seed without `about`) plus matching
  Shipped* test edits; run `scripts/test` and list the core tests that fail. Keep that small site as the check for
  Step 3.
- [ ] **Step 2: Add the fixture and switch the core tests** to it.
- [ ] **Step 3: Verify (GREEN)** — `scripts/test`, `scripts/test-http`, `scripts/lint` pass in the repository; in the
  scratch copy with the different site, only the Shipped* tests (which that copy rewrote) are affected and the whole
  suite passes; delete the scratch copy.
- [ ] **Step 4: Docs** — `docs/customizing.md` (fork loop / "Add a block type"): the fork owns the Shipped* tests;
  the rest of the suite runs against a frozen demo in `tests/fixtures/demo/` and needs no changes. CONTRIBUTING.md
  (Development): core tests use `tests/fixtures/demo/`; the Shipped* tests check `app/`.
- [ ] **Step 5: Commit** — `test: run the core tests against a frozen demo fixture`.
