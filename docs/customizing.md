# Customizing

[chat-cms](../README.md) › Customizing

## Content and templates

The content model is `app/schema.php`: entry types (pages, singletons such as `settings` and `guidelines`), their
fields, and the blocks a page is built from (`hero`, `text`, `gallery`, `cta`, `columns`). Field types: `string`,
`markdown`, `media`, `number`, `integer`, `boolean`, `object` and `array`, with limits such as `maxLength`.
The agent reads the schema through `describe_site` and must keep to it, because every save is validated against it.

Templates are Twig files in `app/templates/`: `layout.html.twig`, one template per page type (`page.html.twig`),
one per block in `blocks/`, and `404.html.twig`. Twig escapes output by default. Keep it that way.

Customizing means a fork. The release zip is for trying chat-cms or running the stock look: all its content comes
through the chat, and its templates, schema and styles stay as shipped. To change the look or the content model, fork
the repository (see [Fork path](getting-started.md#fork-path)); the fork owns `app/schema.php`, `app/seed.php`,
`app/templates/`, `app/styles/` and `app/islands/`. `app/seed.php` is the starter content of a new install: a list of
`['type' => …, 'id' => …, 'data' => […]]` entries that must fit the schema.

The loop:

1. Edit the schema, the templates, the styles or the seed.
2. Build: `scripts/css` for styles (and `scripts/js` if you changed an island).
3. `scripts/test`. The Shipped* tests (`ShippedThemeTest`, `ShippedStylesTest` and `ShippedIslandsTest` in
   `tests/Integration/`) check your `app/` and are yours to change with it. The rest of the suite runs against a
   frozen copy of the demo site in `tests/fixtures/demo/` and needs no changes.
4. Look at it in the [local preview](#local-preview-with-docker).
5. Commit.
6. Ship it: `scripts/release`, upload the zip and ask the agent to **`rerender`** (that builds a new release from the
   same content with the new templates and makes it live), or run `scripts/deploy` on a host with SSH, which
   re-renders by itself.

`site_health` reports when the code has changed since the live release was rendered, and when content no longer
fits a changed schema (see [Schema changes on a live site](#schema-changes-on-a-live-site)).

Agents that build or reshape a fork follow the `chat-cms-site-builder` skill in `.agents/skills` (linked from
`.claude/skills`). Writing content is not part of it: that is the chat's job.

The live site is a draft-and-release system. Saves go to the draft, `preview` renders the draft at
`{base_url}/_preview/` (for signed-in users), and `publish` makes it the live release. Each entry keeps its version
history (`entry_history`, `restore_entry_version`), and `rollback` makes an earlier release live again.


## Recipes

Each recipe is a small change in a fork. After any of them run `scripts/css` (when classes changed) and
`scripts/test`, then follow the loop above.

### Add a block type

An opening-hours block, for example. Four edits:

1. Declare it in `app/schema.php`: add `'hours'` to the page's list of `blocks`, and define the block at the end of
   `'blocks'` (the order there is the order `describe_site` lists them in).

   ```php
   'hours' => [
       'fields' => ['rows' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 7, 'items' => [
           'type' => 'object',
           'fields' => [
               'day' => ['type' => 'string', 'maxLength' => 40],
               'time' => ['type' => 'string', 'maxLength' => 40],
           ],
           'required' => ['day', 'time'],
       ]]],
       'required' => ['rows'],
   ],
   ```

2. Add the template `app/templates/blocks/hours.html.twig`. The block's fields are under `block`. Keep the
   `block block-hours` classes on the outer element, and output text with plain `{{ … }}` (Twig escapes it). A link
   field gets `'format' => 'url'` in the schema and is printed with `url(…)`, as in `href="{{ url(block.href) }}"`:
   the schema then refuses links such as `javascript:`, and `url()` keeps links in the preview inside the preview.

   ```twig
   <section class="block block-hours my-8">
   <table class="w-full">
   <caption class="mb-2 text-left text-lg font-bold">Opening hours</caption>
   <tbody>
   {% for row in block.rows %}
   <tr class="border-b border-border">
     <th scope="row" class="py-2 text-left font-normal">{{ row.day }}</th>
     <td class="py-2 text-right">{{ row.time }}</td>
   </tr>
   {% endfor %}
   </tbody>
   </table>
   </section>
   ```

3. Put one into `app/seed.php`, on a page's `blocks`, if the starter site should show it:
   `['type' => 'hours', 'rows' => [['day' => 'Monday to Friday', 'time' => '9:00 to 17:00']]]`.
4. Update `tests/Integration/ShippedThemeTest.php`: the block list in `test_shipped_schema_loads`, the block in
   `test_every_block_type_renders_and_escapes` (and its list of `block-…` classes), and the template count in
   `test_shipped_templates_use_raw_only_after_markdown` (one more). No other test changes: the rest of the suite
   uses the frozen demo in `tests/fixtures/demo/`.

### Add a settings field

A phone number in the footer, for example. Add the field to `settings` in `app/schema.php`:

```php
'phone' => ['type' => 'string', 'maxLength' => 40],
```

Leave it out of `required` and a site that is already live keeps working. Show it in `app/templates/layout.html.twig`
(`settings` is available in every template), for example inside the footer after the markdown:

```twig
{% if settings.phone ?? '' %}
<p class="mt-2"><a href="tel:{{ settings.phone|replace({' ': ''}) }}">{{ settings.phone }}</a></p>
{% endif %}
```

### Change colours and fonts

Colours and fonts are tokens in the `@theme` block of `app/styles/site.css`, so one edit restyles every template.
Change the light value in `@theme` and the dark one in the `prefers-color-scheme: dark` block below it:

```css
--color-primary: oklch(45% 0.12 155);   /* in @theme */
--font-sans: Georgia, "Times New Roman", serif;
```

(and `--color-primary: oklch(78% 0.13 155);` in the dark block). Keep enough contrast between a colour and the one drawn
on it (`primary` and `primary-foreground`, `background` and `foreground`). Run `scripts/css`.

Fonts come in two ways that work:

- **A system font stack:** fonts the visitor already has, as in the example above. Nothing else to do.
- **A web font from an outside service**, such as Google Fonts: add its origins (for Google Fonts
  `https://fonts.googleapis.com` and `https://fonts.gstatic.com`) to `csp_origins` in `app/config.php`, and add a
  `<link rel="stylesheet" href="…">` to `layout.html.twig`. The render accepts links to other sites. Visitors'
  browsers then contact that service, which can matter for privacy rules such as the GDPR.

  Each release carries the Content-Security-Policy it was rendered with, so add the origins to the server's
  `app/config.php` too, before the `rerender` (or, on a new site, before the setup). Otherwise the font stays blocked
  and `site_health` reports a CSP mismatch until the next render.

Hosting font files with the site is not supported yet. The shipped theme loads nothing from other sites, and its test
(`test_layout_has_no_external_requests_or_scripts`) checks that: if you add a font link, change both its `https?://`
assertion and its `rel="stylesheet"` one.

### Add a logo

A `logo` field of type `media` in `settings` (`'logo' => ['type' => 'media']` in `app/schema.php`; optional), and the
header link in `layout.html.twig` shows it when it is set. `media()` gives `url`, `alt`, `width` and `height`; the
alt text is the one stored with the image in the media library.

```twig
{% set logo = (settings.logo ?? null) ? media(settings.logo) : null %}
<a class="text-lg font-bold text-foreground no-underline" href="{{ url('/') }}">
  {% if logo %}
    <img class="h-8 w-auto" src="{{ logo.url }}" alt="{{ logo.alt }}">
  {% else %}
    {{ settings.siteName ?? '' }}
  {% endif %}
</a>
```

The header shows the logo instead of the site name, so the logo needs real alt text when it is uploaded through the
chat, for example the bakery's name.

Then ask the agent to set the logo from the chat. Run `scripts/css` if you used classes that are new.

### Change the page language

Change `<html lang="en">` in `app/templates/layout.html.twig` to your language, for example `lang="cs"`. Screen readers
and search engines use it. The words of the layout itself ("Skip to content", the preview bar) are in the template:
translate them there.

### Write the starter content

`app/seed.php` returns the entries a new install starts with, and must fit `app/schema.php`:

```php
return [
    ['type' => 'settings', 'id' => 'settings', 'data' => ['siteName' => 'My shop', 'menu' => [], 'footer' => '…']],
    ['type' => 'page', 'id' => 'home', 'data' => [
        'slug' => '', 'title' => 'Home', 'description' => '…', 'blocks' => [],
    ]],
];
```

The `slug` of a page is its address; the home page has the empty one. Seed content cannot refer to uploaded images,
since a new install has none: add those from the chat. The seed only runs on a new install (`cms init`, or the setup
page); `scripts/test` checks it against the schema (`ShippedThemeTest`), and that test also pins the list of entries
(`settings/settings`, `guidelines/guidelines`, `page/home`, `page/about`): update the list in
`test_seed_content_is_valid_against_shipped_schema` to match yours. Content that is already live is never touched.

### Add a favicon

Like the logo: an optional `favicon` field of type `media` in `settings` (`'favicon' => ['type' => 'media']`), and in
the `<head>` of `layout.html.twig` a link that appears only when the field is set:

```twig
{% set favicon = (settings.favicon ?? null) ? media(settings.favicon) : null %}
{% if favicon %}<link rel="icon" href="{{ favicon.url }}">{% endif %}
```

Then upload a square PNG through the chat and ask the agent to set it as the favicon. Files of your own in the theme
are not supported, so the favicon is an image in the media library.

### Add an island

An interactive widget on a page: see [Interactive islands](#interactive-islands).

## Schema changes on a live site

Rendering refuses content that does not fit the schema: `rerender` or `publish` fails, the old release stays live,
and `site_health` reports `content_valid: fail`. Nothing visitors see breaks, but
nothing new goes live until the content and the schema agree again.

- **Additive changes first.** A new optional field, a new block type or a new template is safe: existing content still
  fits. Ship it, then use it from the chat.
- **Breaking changes in two releases.** To rename or remove a field or block, or to make one required: first ship a
  schema that allows both the old and the new shape, then move the content through the chat (the agent edits the
  entries, `publish`), and only then ship the release that drops the old shape.
- Check with `site_health` after every upload or deploy.


## Styling

The default styles are written with Tailwind CSS v4. The source is `app/styles/site.css`: tokens in `@theme`,
`@plugin "@tailwindcss/typography"`, and `@source "../templates"`, so the classes in your Twig templates decide
what is built. The result is `app/templates/site.css` (first line `/*! chat-cms-styles <hash> */`), which
`{{ inline_css('site.css') }}` in `layout.html.twig` inlines into every page. Markdown uses the typography
defaults (`prose dark:prose-invert`) with colours mapped to the tokens; dark mode follows `prefers-color-scheme`.

```bash
scripts/css               # build app/templates/site.css
scripts/css --watch       # rebuild while you edit; writes no fingerprint
scripts/css --fingerprint # print the hash of the built stylesheet
```

`scripts/css` uses Docker when it is available, unless `TAILWINDCSS=/path/to/tailwindcss` is set: then that executable
is used and Docker is skipped. Without Docker it uses a host `tailwindcss` executable. Either way its version must match
`app/styles/tailwind.lock`. After pulling a change to `app/styles/tailwind.lock`, run `docker compose build dev` (the
dev image holds the pinned Tailwind). Run `scripts/css` (without `--watch`) before you commit, and commit `app/styles/`
and `app/templates/` together (the server's check fingerprints both; build the zip with `scripts/release`). `cms check`
reports `styles_built`, and `scripts/test` (`ShippedStylesTest`) and `scripts/release` fail on a stale stylesheet.

To drop Tailwind, delete `app/styles/site.css` and write plain CSS; the check then reports "not used" and
`ShippedStylesTest` skips itself. Also remove the Tailwind-specific assertions in
`tests/Integration/ShippedThemeTest.php` (`chat-cms-styles` and `.prose` in
`test_layout_has_no_external_requests_or_scripts`, and the `prefers-color-scheme` one if your CSS has none).
Agents that style templates should use the `tailwind-design-system` skill in `.agents/skills`
(linked from `.claude/skills`).


## Images and files

The chat adds images (JPEG, PNG, WebP, GIF) and PDFs to the media library; pages refer to them by id.
The type is decided from the file's content, never its name; SVG and every other type are refused.

- **Upload links.** For a file on your device, the agent calls `request_upload` and gives you a link
  `{base_url}/upload?t=…`. Open it, pick the file and send it; the agent then calls `check_upload`.
  A link is for one file and the person who asked for it, works for 15 minutes and allows 3 attempts
  (a refused file can be retried with the same link). No sign-in is needed on that page: the link is the key,
  so do not share it.
- **Import from a URL.** `import_media_from_url` downloads a file from a public `https://` address
  (plain `http://` only with `'media' => ['allow_http_import' => true]`). Addresses inside your network are refused,
  at most 3 redirects are followed, and the download stops after 15 seconds or at the size limit.
- **Alt text.** Every image needs alt text (1–500 characters) describing it; captions are optional (≤ 1000).
- **Processing.** Images are re-encoded (metadata dropped) and get smaller variants (`variant_widths`, default
  800 and 1600 px, as WebP when PHP's GD supports it) for `srcset`. Animated GIFs and PDFs are stored as they are;
  PDFs are served as downloads. Animated WebP is not accepted (upload a GIF or a still image). The same file uploaded
  twice is stored once.

**Limits.** `'media' => ['max_bytes' => …, 'max_pixels' => …]` in `app/config.php` (defaults 10 MB and 25 megapixels;
see `app/config.example.php`). PHP caps them further: the size limit is the smallest of `max_bytes`, `post_max_size` and
`upload_max_filesize` from `php.ini`, and the pixel limit is lowered to fit `memory_limit` (12 bytes per pixel above 48
MB). With PHP's default `memory_limit = 128M` that is about 7 megapixels, so a 12-megapixel phone photo is refused;
**use `memory_limit = 256M` or more** (256M allows about 18 megapixels, 384M the full 25). PHP's defaults
(`upload_max_filesize = 2M`) are often lower than you want: raise both `php.ini` values to allow larger files.
`describe_site` reports the limits in effect.

**Public before publish.** Uploaded files are reachable by their direct link (`{base_url}/media/…`) immediately,
before the page using them is published. Do not upload anything that must stay secret until launch.

**Removing files.** `delete_media` only removes a file from the draft's library (refused while a page uses it); the
file stays reachable, because older releases may still show it. For a takedown, a publisher runs `purge_media`:
without `confirm` it reports which live pages and releases use the file, and which draft entries still do (`confirm`
is refused until they no longer use it); with `confirm: true` it deletes the file for good (old releases then show a
broken image). Uploads that no page has ever used become eligible for automatic
clean-up after 7 days.

**`exif` recommended.** With PHP's `exif` extension, photos are turned the right way up from their camera orientation;
without it they are kept as stored and the upload reports `orientation_not_checked`.


## Interactive islands

Pages are static HTML. An *island* is a small React component that a template mounts into one spot of a page; the
rest of the page stays plain HTML, and the server needs nothing new (no Node, no build: the built bundle is committed
and served as a file). The shipped gallery block uses one: a lightbox that opens the images of a gallery.

What islands are: progressive enhancement. The island's own markup stays in the page, so with JavaScript off, or
before the script has loaded, the page looks and works as it did. What they are not: an app framework. There is no
server rendering, no routing and no data fetching; an island gets its props as JSON from the template, and only
pages that use an island load the script (one same-origin file, `/assets/islands-<hash>.js`, cached for a year).

Add a component:

1. Write it in `app/islands/`, for example `app/islands/Counter.tsx`. It receives its props plus `island`, the
   element it is placed on.
2. Register it in `app/islands/registry.ts`: `Counter` in the imports and in the `registry` object. The name must
   start with a capital letter and use letters and digits only.
3. Wrap the markup in a block template (`app/templates/blocks/*.html.twig`): `{{ island('Counter', {start: 3}) }}`,
   the markup, `{{ end_island() }}`. Props must be JSON-able; they go into the page as JSON, escaped. A layout of
   your own must call `{{ islands_script() }}` before `</body>`; on pages that use an island it links the bundle and
   the stylesheet (`islands.css`, served as a release asset, never inlined). Without that call the islands stay plain
   markup, silently.
4. Build with `scripts/js` (it writes `app/templates/islands.js` and `islands.css`, each with a fingerprint on its first
   line), then `scripts/css`, because class names in island sources feed the stylesheet.
5. Commit `app/islands/` and `app/templates/` together (the zip comes from `scripts/release`): the server's check
   compares the fingerprints and `scripts/release` refuses a stale bundle.

`scripts/js --watch` rebuilds while you edit (without the fingerprint). Building needs Node tooling, but only on
your machine. With Docker, `scripts/js` runs in the `node` service, which has pnpm preinstalled; after a change of
`packageManager` in `package.json`, run `docker compose build node`. Without Docker, install pnpm yourself with
`npm install -g pnpm@<the version in package.json's packageManager>`; `scripts/js` uses the host's pnpm and wants
exactly that version. `package.json` uses caret ranges; `pnpm-lock.yaml` pins the exact versions. The release zip holds
`app/islands/` and the two built files, never `node_modules/`, `package.json` or the lockfile.

To remove islands entirely, delete `app/islands/`, `app/templates/islands.js` and `app/templates/islands.css`, and
take the `island()` / `end_island()` lines out of `blocks/gallery.html.twig` (the gallery then renders as a plain
grid). Without those files no page links a script, `cms check` reports the islands as "not used", and nothing needs
Node. Then run `scripts/css`: the stylesheet's fingerprint covers `app/islands/`, so `app/templates/site.css` is
stale until rebuilt, and `cms check` and `scripts/release` refuse it. Also drop the island assertions in
`tests/Integration/ShippedThemeTest.php` (its template count drops from 12 to 10). The Node tooling in the project
root (`package.json`, `pnpm-lock.yaml`, `tsconfig.json`, `vite.config.ts`, `Dockerfile.node` and the `node` service
in `compose.yaml`) can go too; keep `@source "../islands"` in the stylesheet source, Tailwind accepts a missing folder.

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
scripts/release [version] # dist/chat-cms-<version>.zip from the committed HEAD
```

It needs Docker. The zip holds what goes onto FTP-only hosting, and is built from the committed HEAD, so commit your
changes first. Upload it as described in [Getting started](getting-started.md#deploy-on-ftp-only-hosting).
