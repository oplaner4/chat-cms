---
name: chat-cms-site-builder
description: Use when building or reshaping a website in a chat-cms fork - a new site, the content model, block types, pages, starter content, templates, styles, colours, fonts, layout, logo, page language, islands or interactive widgets. Not for writing or editing the site's content (the creator does that through the chat) and not for changing chat-cms itself.
---

# Building a site with chat-cms

You build the creator's own site: what its pages can hold and how it looks. The words, hours, prices and photos
come later, written by the creator through the chat. The shipped demo theme shows the conventions; it is not the
plan, so build the site the creator describes instead of extending the demo.

Not for: writing the site's content (the chat does that) or changing chat-cms itself.

## Before you start

1. **Is this a fork?** Look for a `scripts/` folder in the project root.
   - **No `scripts/` folder:** this is the release zip. It runs the stock look; its templates, schema and styles
     cannot be rebuilt there. Tell the creator in plain words that their own design needs a fork of chat-cms, point
     to [Fork path](../../../docs/getting-started.md#fork-path), and stop: no plan, no edits.
   - **`scripts/` present:** go on. Tooling (local PHP or Docker) is in
     [Development](../../../CONTRIBUTING.md#development).
2. Read the demo as an example of the conventions: `app/schema.php`, `app/seed.php`, `app/templates/`,
   `app/styles/site.css`, and [Content and templates](../../../docs/customizing.md#content-and-templates).
3. Your sources are this skill and `docs/`. `docs/superpowers/` is internal to chat-cms development: don't use it.

## Phase 1: understand the site

Details and wording: [interview.md](interview.md).

- **Every message you send in this phase holds exactly one question.** Shape: an optional one-line playback of what
  you understood, the question, and a concrete suggestion they can just accept. Then wait for the answer.
- **Ask about structure, not facts.** "Should the site show your opening hours?" is yours to ask; "What are your
  opening hours?" is not: the creator types the hours into the chat after the build. Use facts they volunteer.
- **Speak the creator's language, without technical words** (the word list is in interview.md).
- **Skip what they already told you.** For a small request ("add a logo", "add an FAQ") ask only what that change
  needs: often one question, sometimes none.
- **Needs outside what a chat-cms site can do** (feeds, archives by year, forms, analytics or other outside scripts,
  font files of its own): say "That needs changes to chat-cms itself, so it isn't part of building your site", then
  what the site can do instead ([pitfalls.md](pitfalls.md#outside-what-a-site-can-do)). Leave it out of the plan.
  Changing chat-cms is not an option you offer.
- **End with a plan and wait for a yes.** A new site gets the site plan from interview.md; a small change gets
  two to four plain lines ("I'll add …, it will look …, you then …") and "Shall I go ahead?". No file is edited
  before the creator says yes.

## Phase 2: build

In this order, each step with its checks from [checks.md](checks.md). How-to for each step:
[Recipes](../../../docs/recipes.md).

1. **Content model**, `app/schema.php`: the block types and fields of the plan, with limits sized for real content
   ([Add a block type](../../../docs/recipes.md#add-a-block-type),
   [Add a settings field](../../../docs/recipes.md#add-a-settings-field)). News, events, a team or anything else that is
   listed: [List news, events or a team](../../../docs/recipes.md#list-news-events-or-a-team). Remove demo blocks the plan doesn't use,
   but only on a site that isn't online. On a live site keep the old block types until the content has moved, over two
   releases ([pitfalls.md](pitfalls.md#a-site-that-is-already-live)).
2. **Starter content**, `app/seed.php`: the settings (site name, menu), the `guidelines` text from the interview, and
   the planned pages built from the new blocks, in the site's language
   ([Write the starter content](../../../docs/recipes.md#write-the-starter-content)). Every new block type
   appears at least once.
3. **Templates**: layout, page, one per block, 404
   ([Content and templates](../../../docs/customizing.md#content-and-templates),
   [Change the page language](../../../docs/recipes.md#change-the-page-language),
   [Add a logo](../../../docs/recipes.md#add-a-logo)).
4. **Styles**: tokens in `app/styles/site.css`, then `scripts/css`
   ([Change colours and fonts](../../../docs/recipes.md#change-colours-and-fonts),
   [Styling](../../../docs/recipes.md#styling)). Use the `tailwind-design-system` skill for tokens and classes.
5. **Islands**, only where the plan has an interactive part that plain HTML can't do (an FAQ is `<details>`, no
   script): [Add an island](../../../docs/islands.md), then `scripts/js` and `scripts/css`.
6. **Fresh install (required):** the starter site installed into `dist/fresh/` and every page checked against the
   plan ([checks.md](checks.md#fresh-install-required)). Can't run it? Say so in the hand-over; never claim it.
7. **Full `scripts/test` and `scripts/lint` on the final state**, as the last commands after your last edit (not
   just the test you fixed, and not only `--group site`, the quick check used while building); report the result as
   run ([checks.md](checks.md#done)).
8. **Commit** the sources together with the rebuilt `app/templates/site.css` (and `islands.*`), following the
   `commit-messages` skill.

## Phase 3: hand over

Tell the creator, in plain words:

- **What was built**, page by page against the plan, and anything that differs; the fresh install and the full
  `scripts/test` and `scripts/lint` results as run.
- **How to put it online:** `scripts/release`, upload the zip as in
  [Deploy on FTP-only hosting](../../../docs/getting-started.md#deploy-on-ftp-only-hosting), then ask the chat to
  `rerender`; or, with SSH, `scripts/deploy` ([Deploy from a fork](../../../docs/operating.md#deploy-from-a-fork)).
  A new site installs from the zip and shows the starter content. If you added origins to `csp_origins`, the
  creator adds them to the server's own `app/config.php` (it is not in Git) **before** the `rerender` or deploy (on
  a new site, before the setup): each release carries the policy it was rendered with.
- **What to ask the chat next:** the content is theirs from now on (for example "set the logo", "fill in the
  opening hours"); the `guidelines` entry tells the chat how to write for this site.
- **What was left out** because it needs chat-cms changes, with what the site does instead.
- On a site that is already live: the release order and the content moves from
  [pitfalls.md](pitfalls.md#a-site-that-is-already-live); the starter pages don't appear there (the seed runs only
  on a new install), so the creator asks the chat to create them.

## Always

- Output content with `{{ … }}`; markdown fields with `|markdown`. Never `|raw` on content.
- Link fields get `'format' => 'url'` in the schema and are printed with `url(…)`, never as a raw `href="{{ … }}"`
  ([Add a block type](../../../docs/recipes.md#add-a-block-type), step 2).
- No inline scripts, no `on…=` attributes, no script from another site. `csp_origins` is for images, styles, fonts
  and frames only.
- Seed and schema agree (`scripts/test` checks it). On a live site, never ship a schema the live content doesn't fit.
- Images come only through the chat's media library: JPEG, PNG, WebP or GIF, never SVG, always with alt text. Files
  for download too; their types are chosen in `media.types` in `app/config.php`.
- Rebuilt `site.css` and `islands.*` are committed with their sources. `app/config.php` is never committed.
- Change only the site: `app/schema.php`, `app/seed.php`, `app/templates/`, `app/styles/`, `app/islands/` and
  the local `app/config.php` (git-ignored). Never edit tests: the Shipped* tests check any site in `app/` by themselves.
  Leave `app/src/`, `scripts/`, `public_html/` and `docs/` as they are.

## Red flags

| Thought | Instead |
|---|---|
| "I'll ask everything at once to save time" | One question per message. |
| "I need their hours, prices, phone number" | That's content for the chat. Ask whether the site shows it. |
| "It's a small change, I'll just do it" | Two to four plain lines, "Shall I go ahead?", wait. |
| "We could change chat-cms to support it" | Name it as outside the site, offer what the site can do. |
| "An SVG logo file in the theme" | A `media` field in settings; the creator uploads a PNG or WebP in the chat. |
| "Small change, tests and preview can wait" | The checks in [checks.md](checks.md) for that change. |
| "One test passes now, that's enough" | A full `scripts/test` and `scripts/lint` last, then report. |
| "I'll skip the fresh install" | Run it, or say plainly that it couldn't run. |
| "Upload the changed files by FTP" | `scripts/release` + upload + `rerender`, or `scripts/deploy`. |
| "I'll document my new block in docs/" | The fork's docs stay as they are; tell the creator instead. |

## Read more

- [interview.md](interview.md): what to find out, how to ask, the word list, the site plan.
- [checks.md](checks.md): what to run after each change, what a failure means, the fresh install.
- [pitfalls.md](pitfalls.md): the traps, live-site changes, and what a site can't do with the alternatives.
- Docs: [Customizing](../../../docs/customizing.md), [Recipes](../../../docs/recipes.md),
  [Interactive islands](../../../docs/islands.md), [Images and files](../../../docs/media.md),
  [Getting started](../../../docs/getting-started.md),
  [Operating](../../../docs/operating.md), [Configuration](../../../docs/configuration.md),
  [Known limitations](../../../docs/reference.md#known-limitations),
  [Security notes](../../../docs/reference.md#security-notes).
