# Pitfalls

## Escaping

Twig escapes `{{ … }}`; keep autoescape on. Formatted text is `{{ block.body|markdown }}` (Markdown escapes raw HTML).
Never `|raw` on content, never build HTML from content in a string. Attributes get `{{ … }}` too. A link from content
needs the `url` format and `url(…)` in the template
([Add a block type](../../../docs/recipes.md#add-a-block-type), step 2).

## Scripts and outside resources

The live pages run only scripts from the site itself
([Security notes](../../../docs/reference.md#security-notes)). So: no inline `<script>`, no `onclick=` and similar,
no script tags pointing at another site. `csp_origins` in `app/config.php`
([Configuration](../../../docs/configuration.md)) adds origins for images, styles, fonts and frames, never scripts.
Each origin must also be in the server's `app/config.php`, before the `rerender` or deploy that ships the link
([timing](../../../docs/recipes.md#change-colours-and-fonts)). Tell the creator.

## Fonts

A fork can't host font files or other static files of its own; the two ways that work are in
[Change colours and fonts](../../../docs/recipes.md#change-colours-and-fonts). Ask the creator which one they want
(one question, in plain words: "a similar font every device already has, or the exact font from Google, which
visitors' browsers then contact"), then build it.

## Interactive parts

Plain HTML first: an FAQ or accordion is `<details>`/`<summary>`, a map is a link or an embedded frame. An island
only for behaviour HTML can't give, and then as progressive enhancement
([Interactive islands](../../../docs/islands.md)). A layout of your own calls
`{{ islands_script() }}` before `</body>`, or islands silently stay plain markup.

## Images and the logo

Images come through the chat's media library: JPEG, PNG, WebP, GIF; SVG is refused. Files for download (PDF by
default; ZIP, Office, OpenDocument, CSV, text and MP4 when `media.types` in `app/config.php` lists them) come the same
way and are always served as downloads ([Images and files](../../../docs/media.md)). Each image has alt text stored with it; templates
print `media(id).alt`. Use `variants` for `srcset` as the gallery template does.

Formats chat-cms cannot check (IFC, DWG) go in `media.download_extensions` in `app/config.php`: they are stored
unchecked, accepted by file name only, and downloaded from `/_files/`.

- **The logo** is an optional `media` field in `settings` plus the header markup
  ([Add a logo](../../../docs/recipes.md#add-a-logo)). The creator uploads it through the chat after the release:
  a PNG or WebP (an SVG logo has to be exported first). Never put a logo file into the theme.
- **A favicon** works the same way ([Add a favicon](../../../docs/recipes.md#add-a-favicon)); the creator
  uploads a square PNG through the chat.
- **The seed can't refer to images**: a new install has none. Media fields in the seed stay unset, so every template
  must look right without its images.

## Schema limits

`maxLength` and `maxItems` decide what the chat may save; every save is validated. Size them for real content in the
site's language, with room to spare, and so the design still holds at the limit. Make a field `required` only when
the section makes no sense without it. Optional fields keep a live site valid when added.

## Dates

`'now'|date(…)` in a template is the time of the render, not of the visit, and without `timezone` in `app/config.php`
it follows the host's zone, so "today" can change at the wrong hour. A list of coming events needs both settings of the
[daily re-render](../../../docs/operating.md#daily-re-render); tell the creator, they are set on the server.

## The tests

Don't edit tests. `ShippedThemeTest` reads your schema and seed: it needs a home page in the seed, a template for
every page type and block, content escaped in every block (no `|raw` except after `|markdown`), and no outside or
inline scripts. When it fails, fix the site, not the test ([checks.md](checks.md#failures-and-fixes)).

## Page language

`<html lang>` in the layout, the layout's own words ("Skip to content"), the 404 page, the seed and the `guidelines`
text, all in the site's language ([Change the page language](../../../docs/recipes.md#change-the-page-language)).

## A site that is already live

Live content must keep fitting the schema, or `rerender`/`publish` fails and nothing new goes live
([Schema changes on a live site](../../../docs/customizing.md#schema-changes-on-a-live-site)). If you don't know
whether the site is live, ask.

Follow that section's two rules (additive first, breaking changes in two releases). What the skill adds:

- **Tell the creator** in one or two lines what to ask the chat between the releases ("ask the chat to move the
  opening hours on the home page into the new hours section, then publish"), and to check `site_health` after each
  upload or deploy.
- The seed runs only on a new install; changing it never touches a live site, so new starter pages don't appear:
  the creator asks the chat to create them.
- Don't remove old block types, or make a field required, until the content has moved (two releases).

## Outside what a site can do

Say: "That needs changes to chat-cms itself, so it isn't part of building your site." Then offer what fits:

| Need | What the site can do instead |
|---|---|
| RSS feeds, archives by year, long lists split into pages | one list of everything, newest first, and the newest few on the home page ([List news, events or a team](../../../docs/recipes.md#list-news-events-or-a-team)) |
| a contact or order form | a contact section with email (`mailto:`) and phone (`tel:`) links; or a form from an outside form service in a frame, its origin in `csp_origins` |
| analytics, chat widgets, outside scripts | the hosting's own visitor statistics; no scripts from other sites |
| a map | a link to the map; or an embedded map frame, its origin in `csp_origins` |
| font files or other files of its own | a system font stack or an outside font service; images, a logo, a favicon and files for download through the chat |
| a shop, payments, member log-in, search | a link to an outside service that does it |

Leave these out of the plan and list them under "Not included". Don't offer to change chat-cms, and don't change
`app/src/`, `scripts/` or `public_html/`: the fork then takes in upstream releases cleanly
([Upgrading an existing site](../../../docs/operating.md#upgrading-an-existing-site)).

## Other

- `app/config.php` holds secrets: never commit it.
- The fork's `docs/` describe chat-cms; don't add the new site's blocks there.
- More limits of the platform: [Known limitations](../../../docs/reference.md#known-limitations).
