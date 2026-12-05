# A skill for building a site with chat-cms: design

Date: 2026-12-05
Status: proposed (builder-checked)

## 1. Intent

People who build a website with chat-cms usually build it from scratch: their own content model, templates, look
and, where needed, interactive parts. The shipped demo site is an example of how the pieces fit, not the starting
point to extend. Most creators will do this with a coding agent (Claude Code or similar) in their fork.

The skill makes that agent a good site builder for chat-cms: it first interviews the creator about the site
(purpose, audience, content, look), proposes a site plan in plain words, and after approval builds it in the order
and with the checks this project expects, without the traps that break a site (escaping, CSP, stale bundles,
content that doesn't fit the schema).

At the same time the docs stop promising what the release zip can't do. Customizing means a fork; the official
release zip is for trying chat-cms or running it with the stock look, with all content edited through the chat.

## 2. Decisions made with the owner

- **Scope of the skill:** the site's look and structure: `app/schema.php`, `app/seed.php` (new, §6.3),
  `app/templates/`, `app/styles/`, `app/islands/`. Not configuration, deployment basics or day-to-day content
  editing (docs and the chat).
- **From scratch, demo as example.** The skill treats the demo theme as reference material and builds the
  creator's own site. It starts with questions that help build that site: design, intended content, purpose.
- **Fork only.** The zip has no `scripts/`, no Tailwind binary and no Node tooling; customizing is documented as a
  fork activity.
- **The official release zip stays,** positioned as "try chat-cms, or run it with the stock look". A fork builds
  its own zip with `scripts/release` (or deploys with `scripts/deploy`).
- **Approach A:** one skill carries the agent's workflow, interview, checks and traps, and links to the docs for the
  how-to. Recipes go into `docs/customizing.md`. Nothing is said twice.
- **No long skill:** `SKILL.md` well under 300 lines (aim about 120); the rest in separate files read on demand.
- **Seed content moves to `app/seed.php`** (option B), a plain data file the fork owns next to `schema.php`; the
  skill writes it from the interview.
- **Follow-up, not in this work:** making logo, favicon, page language and a primary colour editable through the
  chat for stock zip sites.

## 3. Goals, non-goals, anti-goals

Goals
- Asked "build our site" (or "add an opening-hours block", "use our brand colours", "add a logo", "add a FAQ
  accordion"), the agent asks the questions it needs, proposes a plan, gets a yes, and builds end to end: schema,
  seed, templates, styles, islands, build, tests, local preview, then tells the creator how to release.
- The fork is never left with `scripts/test`, `cms check` or `scripts/release` failing without the agent saying
  why and what to do.
- The first install of the creator's fork shows their own site skeleton: their site name, menu, guidelines for the
  chat agent, and starter pages built from their blocks.
- `docs/customizing.md` gains recipes humans need too; `docs/getting-started.md` and `README.md` say what the zip
  is for and that customizing means a fork.

Non-goals
- Changing chat-cms beyond the seed move (no collections, form handling or third-party scripts). The skill names
  such needs during the interview as "needs changes to chat-cms itself" and leaves them out of the plan.
- The settings follow-up (§2).
- Shipping the skill in the release zip (dotfiles are never bundled, so `.agents/` and `.claude/` stay out with no
  change).

Anti-goals
- A skill that copies the docs.
- An agent that starts editing before it knows what the site is for, or that quietly extends the demo instead of
  building the creator's site.
- A questionnaire dumped in one message, or questions the creator can't answer (implementation jargon).
- A skill followed blindly into a broken site: `|raw` on content, inline scripts, third-party script origins,
  stale `site.css`/`islands.js`, a schema the seed or the live content doesn't fit.
- A long `SKILL.md` that buries the workflow.

## 4. Constraints (from the current project, verified)

- Skills live in `.agents/skills/<name>/`, linked from `.claude/skills/<name>` (existing: `commit-messages`,
  `php-best-practices`, `tailwind-design-system`). Tailwind design-system questions hand over to
  `tailwind-design-system`. `CONTRIBUTING.md` lists no skills (it is for chat-cms developers), so only
  `docs/customizing.md` mentions the new one.
- Content model: `app/schema.php`, entry kinds `page` and `singleton` only (`collection` is refused), block and
  field types as in `docs/customizing.md`. Every save is validated; `describe_site` gives the chat agent the schema;
  the `guidelines` singleton is the chat agent's standing instructions for the site.
- Install: `Installer::install()` saves the seed entries to the draft and publishes them as the first release.
  Today the seed is `app/src/Install/SeedContent.php`; `ShippedThemeTest::test_seed_content_is_valid_against_shipped_schema`
  checks it against the schema.
- Rendering refuses content that doesn't fit the schema (`ContentSnapshot` throws `ContentInvalid`); the old
  release stays live and `site_health` reports `content_valid: fail`.
- Health checks that exist in `app/src/Ops/Health/LocalChecks.php`: `content_valid`, `templates_raw`,
  `styles_built`, `islands_built` (and others); tests `ShippedThemeTest`, `ShippedStylesTest`,
  `ShippedIslandsTest`.
- Stylesheet: `scripts/css` after any change in `app/templates/`, `app/styles/` or `app/islands/`. Islands:
  `scripts/js` after any change in `app/islands/` or the Node tooling, then `scripts/css`. Layouts must call
  `islands_script()`.
- Security: Twig autoescape stays on; `|raw` only after `|markdown`; Markdown escapes raw HTML; live CSP allows only
  same-origin scripts; `csp_origins` add origins for images, styles and frames, never scripts.
- `ShippedThemeTest` pins the demo theme (block list, template count, layout assertions); a fork owns these tests
  and rewrites them for its theme.
- Local preview: Docker (`docs/customizing.md`, "Local preview with Docker"), dev sign-in, `cms init`.
- Release: a zip built with `scripts/release` and uploaded by FTP, then `rerender` in the chat; or `scripts/deploy`
  over SSH, which re-renders itself (`docs/getting-started.md`, `docs/operating.md`).

## 5. Approaches considered

- **A. One workflow skill with pointers; recipes in the docs (chosen).**
- **B. Recipes inside the skill.** Humans don't get them; the two drift apart.
- **C. Several small skills** (schema, templates and styles, islands). Most context is shared: duplication or a
  fourth shared skill.

Seed content:
- **In core (`SeedContent.php`), edited by the fork.** Merge conflicts on every upstream change to that file.
- **In `app/seed.php`, owned by the fork (chosen).**

## 6. Design

### 6.1 The skill: `.agents/skills/chat-cms-site-builder/`

```
SKILL.md        # ~120 lines: when to use, the three phases, always-on rules, where to read more
interview.md    # what to find out and how to ask it; turning answers into a site plan
checks.md       # what to run after each kind of change, what a failure means, the fix
pitfalls.md     # the traps and the right way for each
```

Linked as `.claude/skills/chat-cms-site-builder`. The description triggers on building or reshaping a site in a
chat-cms fork (a new site, the content model, blocks, pages, templates, styles, colours, fonts, layout, logo,
islands, interactive widgets) and says it is not for writing content (the chat does that) or for changing chat-cms
itself.

`SKILL.md`, in order:
1. **Use it for / not for** (a few lines).
2. **Before you start:** confirm a fork with the tooling (`scripts/` present; local PHP or Docker per
   CONTRIBUTING). On the release zip: explain that building your own site needs a fork, point to
   `docs/getting-started.md`, stop. Read the demo (`app/schema.php`, `app/seed.php`, `app/templates/`,
   `app/styles/site.css`) as an example of the conventions, not as the plan.
3. **Phase 1, understand the site** (details in `interview.md`): ask one question at a time; at the end, a site
   plan in plain words for approval. Skip what the creator already said; for a small request ("add a logo") ask only
   what that change needs.
4. **Phase 2, build** (checklist; each step links to `docs/customizing.md` and to `checks.md`): content model in
   `app/schema.php` → `app/seed.php` (starter content and the `guidelines` text from the interview) → templates
   (layout, page type, one per block, 404) → styles (`app/styles/site.css` tokens, `scripts/css`; use
   `tailwind-design-system`) → islands only where the plan needs them (`scripts/js`, `scripts/css`) → rewrite the
   fork's theme tests for the new theme → `scripts/test`, `scripts/lint` → local preview with `cms init` on a fresh
   `data/`, checked page by page against the plan.
5. **Phase 3, hand over:** what was built against the plan; how to release (zip and FTP then `rerender`, or
   `scripts/deploy`; link to the docs); that the content is written through the chat from now on and the
   `guidelines` entry tells the chat agent how; what was left out because it needs chat-cms changes.
6. **Always-on rules:** never `|raw` except after `|markdown`; no inline scripts, no third-party script origins;
   seed and schema always agree (the seed test); on a site that is already live, never make live content invalid
   (`pitfalls.md`); commit rebuilt `site.css`/`islands.*` with their sources; keep `config.php` out of Git.
7. **Read more:** the three files and the docs sections.

`interview.md` (aim under 120 lines):
- What to find out, in a sensible order, as goals rather than a script: purpose and audience; what a visitor should
  do; the pages and what each holds; repeating things (opening hours, people, products, events) and which become a
  block type or a field; site-wide details (contact, social links, logo); look (brand colours, fonts, mood, sites
  they like or dislike, light and dark); language; interactive parts; who edits and in what tone (feeds
  `guidelines`); images they have.
- How to ask: one question per message, in the creator's words, no jargon (say "a section type for opening hours",
  not "a block with an array field"); offer a concrete proposal when they're unsure; play back what you understood.
- Needs that require chat-cms changes (blog or news list, forms, analytics and other third-party scripts) are
  named when they come up, with what the site can do instead (a page per article, a contact `cta` with `mailto:`,
  an embed through a frame origin), and kept out of the plan.
- The site plan: pages and their sections; the new or changed block types and fields with limits; the
  settings fields; the look (tokens, fonts, logo); islands; starter content for the seed; what's out of scope.
  Approved by the creator before Phase 2.

`checks.md` (aim under 120 lines): a table from change to commands and the expected result (schema and seed →
`scripts/test` incl. the seed test; templates → `scripts/css`, `scripts/test`; styles → `scripts/css`; islands →
`scripts/js`, `scripts/css`, `scripts/test`; anything → `scripts/lint`, local preview), and for each failure (stale
stylesheet, stale bundle, broken link in a render, seed not fitting the schema, theme test failing, `content_valid`)
what it says and the fix. Links to the docs instead of repeating them.

`pitfalls.md` (aim under 120 lines): escaping and `|raw`; CSP (frames via `csp_origins`, never scripts); the
layout's `islands_script()`; media (alt text required, variants and `srcset`); schema limits (`maxLength`,
`maxItems`) chosen for real content; the demo-theme tests a fork owns; a site that is already live: additive
changes by default (new optional fields, new block types), breaking changes in two releases (add the new shape,
the creator moves the content through the chat, then remove the old), and a short note for the creator naming what
to ask the chat; what needs chat-cms changes.

### 6.2 Docs changes

- `docs/customizing.md`:
  - "Content and templates" states that customizing happens in a fork and describes the loop: edit, build
    (`scripts/css`, `scripts/js`), `scripts/test`, local preview, commit, then `scripts/release` (upload, then
    `rerender`) or `scripts/deploy`. It names `app/seed.php` as the starter content for new installs, and mentions
    the `chat-cms-site-builder` skill for agents.
  - New **"Recipes"** section, one short subsection each: add a block type; add a field to the settings (with the
    template change); change the brand colours and fonts; add a logo (settings `media` field plus layout); change
    the page language (`<html lang>`); write the starter content (`app/seed.php`); add an island (link to
    "Interactive islands", no copy). Each recipe is tried in a scratch copy of the fork before it is written down.
  - A short note on schema changes for a site that is already live (what `site_health` reports, the two-release
    way).
- `docs/getting-started.md`: reword the intro's two paths ("**Zip:** try chat-cms or run it with the stock look;
  all content through the chat"; "**Fork:** your own look and structure") and the Fork section (mention
  `app/seed.php` and the skill). No restructure.
- `README.md` "Where to start": the same positioning, one line each.

### 6.3 Seed content in `app/seed.php`

- New file `app/seed.php` returning the list of entries in today's shape (`[['type' =>, 'id' =>, 'data' =>], …]`),
  with the current demo content moved over unchanged. `Paths` gets `seedFile()` (`app/seed.php`).
- `Installer::install()` reads it instead of `SeedContent::entries()`; `SeedContent.php` is removed. A missing or
  malformed file fails the install with a clear message (no partial install), like a broken `schema.php`.
- `ShippedThemeTest::test_seed_content_is_valid_against_shipped_schema` reads `app/seed.php`; its expected key list
  stays (the demo content is unchanged).
- The file ships in the release zip with `app/` (no bundle change). Upgrading never overwrites it on a forked site
  because the fork owns it; the docs' upgrade notes mention it next to `schema.php` if they list fork-owned files.
- `CodeHash` (what a render depends on) does not include the seed: it only matters at install.

### 6.4 Verification of the skill

Following the project's skill-writing practice, scenario runs in a scratch copy of the fork: a fresh agent gets
realistic requests first without the skill (baseline), then with it: "build a site for my bakery" (with a
role-played creator answering questions), "add an opening-hours section", "use #0b5fff and Inter", "add a logo to
the header", "add a FAQ accordion", "add a blog". With the skill the agent must interview before editing (one
question at a time, no jargon), propose a plan and wait, build in the workflow order, keep the tests and checks
passing, write a seed that fits, and for the blog say it needs chat-cms changes and offer what the site can do
instead. The runs and their results go into the implementation report, not into the repository.

## 7. Left to the builder

- Exact wording and order inside the files, within the size limits; whether `checks.md` and `pitfalls.md` merge if
  together they stay short.
- The recipe details in `docs/customizing.md` (minimal snippets, one example each).
- The error wording for a missing or malformed `app/seed.php`.
