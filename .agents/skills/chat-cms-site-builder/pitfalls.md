# Pitfalls

## Escaping

Twig escapes `{{ … }}`; keep autoescape on. Formatted text is `{{ block.body|markdown }}` (Markdown escapes raw HTML).
Never `|raw` on content, never build HTML from content in a string. Attributes get `{{ … }}` too.

## Scripts and outside resources

The live pages run only scripts from the site itself
([Security notes](../../../docs/reference.md#security-notes)). So: no inline `<script>`, no `onclick=` and similar,
no script tags pointing at another site. `csp_origins` in `app/config.php`
([Configuration](../../../docs/configuration.md)) adds origins for images, styles, fonts and frames, never scripts.
Each origin added there must also be in the server's `app/config.php`, which is not in Git: tell the creator.

## Fonts and files of your own

A fork can't host font files, a favicon or other static files yet; only the islands bundle and the media library are
served. Two ways that work ([Change colours and fonts](../../../docs/customizing.md#change-colours-and-fonts)):

- a system font stack that resembles the wanted font (for Inter: `Inter, system-ui, "Segoe UI", Roboto, sans-serif`
  shows Inter where it is installed);
- the font from an outside service (Google Fonts) via `csp_origins` and a `<link>` in the layout, with the privacy
  note for the creator.

Ask which one they want (one question), then build it.

## Interactive parts

Plain HTML first: an FAQ or accordion is `<details>`/`<summary>`, a map is a link or an embedded frame. An island
only for behaviour HTML can't give, and then as progressive enhancement
([Interactive islands](../../../docs/customizing.md#interactive-islands)). A layout of your own calls
`{{ islands_script() }}` before `</body>`, or islands silently stay plain markup.

## Images and the logo

Images come through the chat's media library: JPEG, PNG, WebP, GIF, and PDFs as downloads; SVG is refused
([Images and files](../../../docs/customizing.md#images-and-files)). Each image has alt text stored with it; templates
print `media(id).alt`. Use `variants` for `srcset` as the gallery template does.

- **The logo** is an optional `media` field in `settings` plus the header markup
  ([Add a logo](../../../docs/customizing.md#add-a-logo)). The creator uploads it through the chat after the release:
  a PNG or WebP (an SVG logo has to be exported first). Never put a logo file into the theme.
- **The seed can't refer to images**: a new install has none. Media fields in the seed stay unset, so every template
  must look right without its images.

## Schema limits

`maxLength` and `maxItems` decide what the chat may save; every save is validated. Size them for real content in the
site's language, with room to spare, and so the design still holds at the limit. Make a field `required` only when
the section makes no sense without it. Optional fields keep a live site valid when added.

## The theme tests

`tests/Integration/ShippedThemeTest.php` pins the demo: block list, template count, the seed's entry list, layout
checks. The fork owns it: rewrite the pins for the new theme, and keep the intent of the escaping, the `|raw` and the
no-outside-scripts checks.

## Page language

`<html lang>` in the layout, the layout's own words ("Skip to content"), the 404 page, the seed and the `guidelines`
text, all in the site's language ([Change the page language](../../../docs/customizing.md#change-the-page-language)).

## A site that is already live

Live content must keep fitting the schema, or `rerender`/`publish` fails and nothing new goes live
([Schema changes on a live site](../../../docs/customizing.md#schema-changes-on-a-live-site)). If you don't know
whether the site is live, ask.

- **Additive by default:** new optional fields, new block types, new templates. Ship, then fill in through the chat.
- **Breaking changes in two releases:** first a schema that accepts the old and the new shape; the creator moves the
  content through the chat; then the release that drops the old shape.
- **Tell the creator** in one or two lines what to ask the chat between the releases ("ask the chat to move the
  opening hours on the home page into the new hours section, then publish"), and to check `site_health` after each
  upload or deploy.
- The seed runs only on a new install; changing it never touches a live site.

## Outside what a site can do

Say: "That needs changes to chat-cms itself, so it isn't part of building your site." Then offer what fits:

| Need | What the site can do instead |
|---|---|
| a blog, news list, events archive | a page per article plus a list section on an overview page that the chat keeps up to date; or a "news" section with dated items on the home page |
| a contact or order form | a contact section with email (`mailto:`) and phone (`tel:`) links; or a form from an outside form service in a frame, its origin in `csp_origins` |
| analytics, chat widgets, outside scripts | the hosting's own visitor statistics; no scripts from other sites |
| a map | a link to the map; or an embedded map frame, its origin in `csp_origins` |
| font files, a favicon or other files of its own | a system font stack or an outside font service; images and PDFs through the chat |
| a shop, payments, member log-in, search | a link to an outside service that does it |

Leave these out of the plan and list them under "Not included". Don't offer to change chat-cms, and don't change
`app/src/`, `scripts/` or `public_html/`: the fork then takes in upstream releases cleanly
([Upgrading an existing site](../../../docs/operating.md#upgrading-an-existing-site)).

## Other

- `app/config.php` holds secrets: never commit it.
- The fork's `docs/` describe chat-cms; don't add the new site's blocks there.
- More limits of the platform: [Known limitations](../../../docs/reference.md#known-limitations).
