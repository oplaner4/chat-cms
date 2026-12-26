# Customizing

[chat-cms](../README.md) › Customizing

## Content and templates

The content model is `app/schema.php`: entry types, their fields, and the blocks a page is built from (`hero`, `text`,
`gallery`, `cta`, `columns`). A type has one of three kinds: `page` (each entry has an address), `singleton` (exactly
one entry, such as `settings` and `guidelines`) and `collection` (many entries without an address, such as people or
events, which templates list; see [List news, events or a team](recipes.md#list-news-events-or-a-team)). Field types:
`string`, `markdown`, `media`, `date`, `reference` (another entry), `number`, `integer`, `boolean`, `object` and `array`,
with limits such as `maxLength`.
The agent reads the schema through `describe_site` and must keep to it, because every save is validated against it.

Templates are Twig files in `app/templates/`: `layout.html.twig`, one template per page type (`page.html.twig`),
one per block in `blocks/`, and `404.html.twig`. Twig escapes output by default. Keep it that way.

Customizing means a fork. The release zip is for trying chat-cms or running the stock look: all its content comes
through the chat, and its templates, schema and styles stay as shipped. To change the look or the content model, fork
the repository (see [Fork path](getting-started.md#fork-path)); the fork owns `app/schema.php`, `app/seed.php`,
`app/templates/`, `app/styles/` and `app/islands/`. `app/seed.php` is the starter content of a new install: a list of
`['type' => …, 'id' => …, 'data' => […]]` entries that must fit the schema; one may refer only to entries above it.

Agents that build or reshape a fork follow the `chat-cms-site-builder` skill in `.agents/skills` (linked from
`.claude/skills`). Writing content is not part of it: that is the chat's job.

The live site is a draft-and-release system. Saves go to the draft, `preview` renders the draft at
`{base_url}/_preview/` (for signed-in users), and `publish` makes it the live release. Each entry keeps its version
history (`entry_history`, `restore_entry_version`), and `rollback` makes an earlier release live again.

## The loop

1. Edit the schema, the templates, the styles or the seed.
2. Build: `scripts/css` for styles (and `scripts/js` if you changed an island).
3. `scripts/test --group site` while you work (seconds), the full `scripts/test` before you commit (about two
   minutes on Linux, macOS or WSL2, see [Contributing](../CONTRIBUTING.md#development) for Windows; it also checks
   chat-cms itself, and CI runs it too). You don't edit tests: the Shipped* tests
   (`ShippedThemeTest`, `ShippedStylesTest` and `ShippedIslandsTest` in `tests/Integration/`) check whatever site is
   in your `app/` (the seed fits the schema, every block has a template and renders with its content escaped, no
   outside or inline scripts, built files current). The rest of the suite runs against a frozen copy of the demo site
   in `tests/fixtures/demo/`.
4. Look at it in the [local preview](#local-preview-with-docker).
5. Commit.
6. Ship it: `scripts/release`, upload the zip and ask the agent to **`rerender`** (that builds a new release from the
   same content with the new templates and makes it live), or run `scripts/deploy` on a host with SSH, which
   re-renders by itself.

`site_health` reports when the code has changed since the live release was rendered, and when content no longer
fits a changed schema (see [Schema changes on a live site](#schema-changes-on-a-live-site)).

## Recipes

Each one is a small change in a fork, in [Recipes](recipes.md):

- [Add a block type](recipes.md#add-a-block-type)
- [Add a settings field](recipes.md#add-a-settings-field)
- [List news, events or a team](recipes.md#list-news-events-or-a-team)
- [Change colours and fonts](recipes.md#change-colours-and-fonts), and how the stylesheet is built:
  [Styling](recipes.md#styling)
- [Add a logo](recipes.md#add-a-logo)
- [Change the page language](recipes.md#change-the-page-language)
- [Write the starter content](recipes.md#write-the-starter-content)
- [Add a favicon](recipes.md#add-a-favicon)
- [Add a download link](recipes.md#add-a-download-link)
- [Add an island](islands.md): an interactive widget on a page

Images and files come only through the chat: [Images and files](media.md).

## Schema changes on a live site

Rendering refuses content that does not fit the schema: `rerender` or `publish` fails, the old release stays live,
and `site_health` reports `content_valid: fail`. Nothing visitors see breaks, but
nothing new goes live until the content and the schema agree again.

- **Additive changes first.** A new optional field, a new block type or a new template is safe: existing content still
  fits. Ship it, then use it from the chat.
- **Breaking changes in two releases.** To rename or remove a field or block, or to make one required: first ship a
  schema that allows both the old and the new shape, then move the content through the chat (the agent edits the
  entries, `publish`), and only then ship the release that drops the old shape.
- **The kind of a type cannot be changed in place.** To turn a `collection` into pages, or the other way round, add a new
  type, move the entries through the chat, then remove the old type: a breaking change in two releases, as above.
- Check with `site_health` after every upload or deploy.

## Local preview with Docker

The local preview runs in Docker (it needs Apache). You need neither PHP nor Node on your computer.

A local site, with Claude Code as the client (any MCP client works the same way):

```bash
cp app/config.example.php app/config.php
# edit app/config.php: 'base_url' => 'http://localhost:8080', yourself in 'users' as publisher,
# and 'signin' => ['provider' => 'dev']
docker compose run --rm dev composer install
docker compose up -d web
docker compose run --rm dev php app/bin/cms init
claude mcp add --transport http website http://localhost:8080/mcp
```

Then run `/mcp` in Claude Code, sign in (the dev provider lists the people in `users`), and ask Claude to describe the
site. The `web` service sets `CHATCMS_DEV_AUTH=1`. Instead of signing in, you can add a `dev_tokens` entry and pass
`--header "Authorization: Bearer <token>"` to `claude mcp add`.

Tests, lint and the internal workflow are described in [Contributing](../CONTRIBUTING.md#development).

## Build your own release zip

```bash
scripts/release [version]       # dist/chat-cms-<version>.zip from the committed HEAD
scripts/release --dir [version] # the same files as the folder dist/chat-cms-<version>/, not zipped
```

It needs Docker. The zip holds what goes onto FTP-only hosting, and is built from the committed HEAD, so commit your
changes first. Upload it as described in [Getting started](getting-started.md#deploy-on-ftp-only-hosting). With
`--dir` you get the files ready to upload or sync with rsync, without unzipping.
