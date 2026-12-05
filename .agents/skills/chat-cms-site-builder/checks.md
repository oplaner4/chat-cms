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
| `csp_origins`, a `<link>` to a font service | `scripts/test`, local preview | no CSP errors in the browser console |
| anything | `scripts/lint`, local preview | no errors; every page looks as planned |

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
| `test_layout_has_no_external_requests_or_scripts` after a font `<link>` | the test forbids outside addresses | allow exactly your font service's address in that assertion; scripts stay forbidden |
| a Twig error about a missing key | an optional field isn't set | `{{ settings.phone ?? '' }}`, `{% if … %}` around optional parts |
| `cms init` refuses: already installed | the local copy has a site | move the local `data/` and `public_html/releases/` aside, then init again (local only, never on a server) |
| `cms init` fails with a validation message | the seed doesn't fit the schema | as for the seed test |
| on a live site: `rerender` fails, `site_health` reports `content_valid: fail` | live content no longer fits the schema | [pitfalls.md](pitfalls.md#a-site-that-is-already-live) |
| an island stays plain markup in the preview | the layout lacks `{{ islands_script() }}`, or the bundle is stale | add it before `</body>`; `scripts/js`, `scripts/css` |
| `scripts/css` or `scripts/release` can't find Docker | the tools need Docker (or a host `tailwindcss`) | tell the creator what to install ([Development](../../../CONTRIBUTING.md#development)) |

A failing test you didn't cause still gets reported to the creator with what it says; don't leave the fork with
`scripts/test`, `cms check` or `scripts/release` failing without saying why.

## Local preview

Set it up as in [Local preview with Docker](../../../docs/customizing.md#local-preview-with-docker). For a new site,
install fresh (`docker compose run --rm dev php app/bin/cms init`) so the preview shows the starter content from
`app/seed.php`. Then, at `http://localhost:8080`:

- every page of the plan answers, with its sections in the planned order;
- the menu, the buttons and the links inside the text go to pages that exist;
- the layout works without images (a new install has none) and with long text;
- light and dark (`prefers-color-scheme`), a narrow phone width, keyboard focus visible;
- the page's `lang` and the layout's own words are in the site's language;
- the browser console shows no CSP errors.

With a browser tool, look at the pages; without one, fetch them (`curl -s http://localhost:8080/…`) and check the
status, the sections' `block-…` classes and the text. If no preview can run (no Docker), say so in the hand-over.

## Done

`scripts/test` and `scripts/lint` pass, `cms init` succeeds on a fresh local install, every page was checked against
the plan, and everything is committed.
