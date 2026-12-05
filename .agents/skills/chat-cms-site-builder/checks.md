# Checks: what to run, what a failure means

Commands and their options are in [Development](../../../CONTRIBUTING.md#development). Run them from the project root.

## After each kind of change

| You changed | Run | Passing means |
|---|---|---|
| `app/schema.php` | `scripts/test` | the schema loads, the seed fits it, the theme tests match |
| `app/seed.php` | `scripts/test` | `test_seed_content_is_valid_against_shipped_schema` passes with your entry list |
| `app/templates/` | `scripts/css`, then `scripts/test` | stylesheet current, every block renders and escapes |
| `app/styles/` | `scripts/css`, then `scripts/test` | `ShippedStylesTest` passes |
| `app/islands/` | `scripts/js`, `scripts/css`, then `scripts/test` | `ShippedIslandsTest` and `ShippedStylesTest` pass |
| `csp_origins`, a `<link>` to a font service | `scripts/test`, browser preview | no CSP errors in the browser console |
| anything | `scripts/lint`; at the end the [fresh install](#fresh-install-required) | no errors; every page as planned |

`scripts/css` belongs after every template change too: the classes in templates and islands decide what the
stylesheet contains.

Before committing, `git status` shows the rebuilt `app/templates/site.css` (and `islands.js`, `islands.css` after an
island change) next to their sources, and no `app/config.php`.

## Failures and fixes

| What you see | What it means | Fix |
|---|---|---|
| `ShippedStylesTest` fails, `cms check` reports `styles_built` fail, `scripts/release` refuses | the stylesheet is older than the templates, styles or islands | `scripts/css`, commit `app/templates/site.css` |
| `ShippedIslandsTest` fails, `islands_built` fail | the islands bundle is stale | `scripts/js`, then `scripts/css` |
| the seed test reports a field path | the seed doesn't fit the schema | fix the entry in `app/seed.php` (or the limit, if real content needs it) |
| the seed test lists different keys | the test pins the demo's entries | update the expected list to your entries |
| `test_shipped_schema_loads`, the block list or template count differs | the theme test pins the demo | rewrite those assertions for your theme ([Add a block type](../../../docs/customizing.md#add-a-block-type), step 4) |
| `test_shipped_templates_use_raw_only_after_markdown`, `templates_raw` | a template uses `\|raw` on content | remove it; use `\|markdown` for formatted text |
| `test_layout_has_no_external_requests_or_scripts` after a font `<link>` | the test forbids outside addresses and any `rel="stylesheet"` link | change both assertions: allow exactly your font service's address and its stylesheet link; scripts stay forbidden |
| a Twig error about a missing key | an optional field isn't set | `{{ settings.phone ?? '' }}`, `{% if … %}` around optional parts |
| the fresh install fails with a validation message | the seed doesn't fit the schema | as for the seed test |
| on a live site: `rerender` fails, `site_health` reports `content_valid: fail` | live content no longer fits the schema | [pitfalls.md](pitfalls.md#a-site-that-is-already-live) |
| an island stays plain markup in the browser preview | the layout lacks `{{ islands_script() }}`, or the bundle is stale | add it before `</body>`; `scripts/js`, `scripts/css` |
| `scripts/css` or `scripts/release` can't find Docker | the tools need Docker (or a host `tailwindcss`) | tell the creator what to install ([Development](../../../CONTRIBUTING.md#development)) |

A failing test you didn't cause still gets reported to the creator with what it says; don't leave the fork with
`scripts/test`, `cms check` or `scripts/release` failing without saying why.

## Fresh install (required)

Every build ends with a fresh install of the starter site. It writes only into `dist/fresh/` (git-ignored) and needs
an `app/config.php` (git-ignored too). With Docker:

```bash
[ -f app/config.php ] || cp app/config.example.php app/config.php
docker compose run --rm -T -e CHATCMS_DATA=/repo/dist/fresh/data -e CHATCMS_PUBLIC=/repo/dist/fresh/public dev \
  sh -c 'rm -rf dist/fresh && mkdir -p dist/fresh/public && php app/bin/cms init'
```

With a local PHP that qualifies ([Development](../../../CONTRIBUTING.md#development)), the same without Docker:

```bash
[ -f app/config.php ] || cp app/config.example.php app/config.php
rm -rf dist/fresh && mkdir -p dist/fresh/public && \
  CHATCMS_DATA=dist/fresh/data CHATCMS_PUBLIC=dist/fresh/public php app/bin/cms init
```

It prints `Installed. Live release: r_0001`. Then open `dist/fresh/public/releases/r_0001/**/index.html` and check:

- every page of the plan is there (the home page is `r_0001/index.html`, the others `r_0001/<slug>/index.html`);
- each page has its sections in the planned order (their `block-…` classes) and each new section type appears;
- the menu and button links point to pages that exist;
- `<html lang>` and the layout's own words are in the site's language.

If neither Docker nor a qualifying PHP is available, say so plainly in the hand-over; never report it as checked.

## Browser preview (optional)

For looking at the design: [Local preview with Docker](../../../docs/customizing.md#local-preview-with-docker), then
at `http://localhost:8080` check light and dark (`prefers-color-scheme`), a narrow phone width, visible keyboard
focus, the layout without images and with long text, and no CSP errors in the browser console. If you used it, tell
the creator which git-ignored files it left (`data/`, `app/config.php`, `public_html/releases/*`); they are never
committed.

## Done

In this order, on the final state:

1. The fresh install above succeeded and every page was checked against the plan.
2. **The last commands before the hand-over are a full `scripts/test` and `scripts/lint`**, after your last edit.
   Re-running one test after a fix doesn't count. Report their result as run (for example "scripts/test: OK, 212
   tests").
3. Everything is committed.
