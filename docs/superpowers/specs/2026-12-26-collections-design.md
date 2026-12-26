# Collections: records that templates list

Date: 2026-12-26. Status: draft, waiting for approval.

## Intent

chat-cms is a template that many developers fork for their own sites. An ordinary site has sets of similar records:
news, events, team members, references, opening-hour exceptions. Today there is no good place for them. A list of
events is text or blocks inside a page, repeated by hand wherever else it is shown, and no template can say "the next
three events".

This design lets a fork declare such records, lets the chat edit them one by one, and lets any template list, filter
and sort them. It fills the `collection` kind that the original design reserved (2026-12-03, §6 and §12).

## Goals

- A type of kind `collection` in `app/schema.php`: many entries, typed fields, no URL.
- Templates read entries of collections **and** of page types with one function, so "latest news" (each with its own
  page) and "our team" (no pages) are written the same way.
- Two new field types: `date` and `reference` (the id of another entry, which must exist).
- The agent can find and list entries when a type has hundreds of them.
- Existing forks see no change until they use the new kind, field types or functions.

## Non-goals

- URLs for collection entries. A record that needs a page is an entry of a `page` type with its own fields and
  template, which works today.
- Paged lists, archives by year, feeds, `.ics` files.
- Re-rendering on a schedule. Pages are rendered on publish, so a list filtered by today's date is as old as the last
  publish. The docs say so.
- A date-and-time type and time zones. A time of day is a `string` field with a `pattern`.
- Rendering only the pages a change affects. The "few hundred pages" limit stays.
- Changing a type from `collection` to `page` or back with its content kept.
- Full-text search.
- Demo content: the shipped demo site stays as it is.

## Anti-goals (a failure even if it works)

- A deleted record breaks the next publish, or leaves a page pointing at nothing.
- A typo in a template (type, field or option name) gives an empty list instead of an error.
- One `list_entries` or `describe_site` answer fills the agent's context on a site with hundreds of entries.

## Constraints

- PHP 8.3+, no new Composer packages. `ext-intl` is optional on the host and stays optional.
- Storage, manifests, history, releases, rollback and export already work for any `type/id` and do not change.
- The core tests use the frozen demo in `tests/fixtures/demo/`; the Shipped* tests must pass for any fork's schema.

## Approaches

| | Approach | Trade-off |
|---|---|---|
| **A (picked)** | `collection` for records without URLs; `entries()` reads both collections and page types | The fork's author chooses the kind per type; changing it later means moving the content |
| B | Collections with an optional route that gives each record a page | Sitemap, redirects, link checker and slug conflicts all need to learn the routes; two ways to make a page |
| C | No new kind, only `entries()` over page types | Every team member gets a public URL and a sitemap entry nobody wants |

The user picked A on 2026-12-26: it covers both needs with the least new machinery, and an optional route (B) can be
added later without breaking sites.

Everything below is the author's proposal within A.

## The schema

```php
'types' => [
    'venue' => [
        'kind' => 'collection',
        'fields' => [
            'name' => ['type' => 'string', 'maxLength' => 80],
            'address' => ['type' => 'string', 'maxLength' => 200],
        ],
        'required' => ['name'],
    ],
    'event' => [
        'kind' => 'collection',
        'fields' => [
            'title' => ['type' => 'string', 'maxLength' => 120],
            'date' => ['type' => 'date'],
            'venue' => ['type' => 'reference', 'to' => 'venue'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 30]],
        ],
        'required' => ['title', 'date'],
    ],
],
```

- **`collection`** takes `fields`, `required` and `write_role` like the other kinds. All field types are allowed,
  including arrays of blocks. `template` on a collection is a `SchemaError`, because it would never be used.
- **Entry ids** follow today's rule (`[a-z0-9-]{1,64}`) and are chosen by the agent, for example `summer-concert-2027`.
- **`date`** is a string `YYYY-MM-DD` that is a real calendar date (`2027-02-30` is refused).
- **`reference`** needs `to`: the name of one declared type of kind `page` or `collection`. A missing `to`, an unknown
  type, a singleton or `media` is a `SchemaError`. The value is the id alone (`"town-hall"`). A type may refer to
  itself, and types may refer to each other, in any order of declaration.
- Both field types work wherever a field does: in page types, singletons, collections, blocks, objects and arrays.
- The top-level field names `_id`, `_type` and `_url` are refused in `page` and `collection` types, because
  `entries()` adds them.
- `describe_site` shows the agent the JSON schema, so a date and a reference each carry a `description` there: the
  format, and which type's id is expected.

## Reading entries in templates

Two new Twig functions, available in every template including the layout, blocks and `404.html.twig`.

### `entries(type, options = {})`

```twig
{% for e in entries('event', {where: {date: {from: '2027-01-01'}}, sort: 'date', limit: 3}) %}
  <li>{{ e.date|date('j. n. Y') }}: {{ e.title }}{% if e.venue is defined %}, {{ entry('venue', e.venue).name }}{% endif %}</li>
{% endfor %}

{% for n in entries('news', {sort: '-date', limit: 5}) %}
  <a href="{{ n._url }}">{{ n.title }}</a>
{% endfor %}
```

It returns a list. Each item is the entry's data, plus `_id`, `_type` and `_url`. `_url` is `null` for a collection.
For a page it is the finished link, preview prefix included, used as it is like `media().url`. (Passing it through
`url()` again fails the link check in the preview, so the mistake is caught.)

| Option | Meaning | Default |
|---|---|---|
| `where` | Conditions on fields; an entry must meet all of them | none |
| `sort` | A field name, `-field` for descending, or a list of these | by `_id` |
| `limit` | At most this many, 0 or more | no limit |
| `offset` | Skip this many first | 0 |

**`where`** maps a top-level field name to one of:

- a string, number or boolean: the field equals it, or, for an array field, contains it;
- `{from: …, to: …}`, one or both, inclusive: for `date`, `number` and `integer` fields.

An entry without the field never matches. For anything more, templates have Twig's own `filter` and `slice`.

**`sort`** takes top-level fields of type `string`, `date`, `number`, `integer`, `boolean`, and `_id`. Numbers sort as
numbers. Strings ignore case and sort accented letters next to their base letter when the host has `intl`; without it,
accented letters come after `z`. Entries without the field come last in both directions. Ties are broken by `_id`,
so the order never depends on the file system.

### `entry(type, id)`

One entry in the same shape, or `null` when `id` is not an id of that type. It is how a template follows a reference.
References are not followed automatically, so entries that refer to each other cannot loop.

### The page's own id

The `page` variable of a page template gains the same `_id`, `_type` and `_url`. A venue page can then list its events:
`entries('event', {where: {venue: page._id}})`. Blocks are included with `only` and get what the page template passes
them, as today; the recipe shows how to pass `page` on.

### Errors

An unknown type, a type of kind `singleton` or `media`, an unknown option, an unknown field, or a value of the wrong
shape stops the render with a message that names the template and the wrong word. It surfaces as today's `RenderFailed`.
A type that is declared and has no entries gives an empty list.

## References stay valid

- **On save, patch and restore:** a reference to an entry that is not in the draft is a field error
  (`/venue: venue 'town-hall' does not exist`). So the agent creates the venue first. An entry may refer to itself,
  also on its first save.
- **On install:** a seed entry may refer only to itself or to entries earlier in `app/seed.php`. The installer checks
  this before it writes anything, so a wrong order never leaves half a draft, and the message names the entry.
  Entries that refer to each other cannot both be seeded; the chat can link them afterwards.
- **On delete:** `delete_entry` refuses an entry that others in the draft refer to, with a new error `EntryInUse` that
  lists their keys, as `MediaInUse` does. It covers pages and collections. An entry's reference to itself does not
  count.
- **On preview, publish and rerender:** references are checked against the entries of that release, as media are now,
  and reported per entry as `ContentInvalid`. This catches what the two checks above cannot, such as a schema change.
- **Rollback** needs nothing: a release holds a consistent set of entries.

Collection entries can be deleted like pages; only singletons cannot. Deleting removes the entry from the draft, and
its versions stay restorable. No redirects are involved.

## The tools

### `list_entries`

New optional arguments. A call without `where`, `sort` and `fields` returns the same rows in the same order as today,
except that the list is now cut at `limit`.

| Argument | Meaning |
|---|---|
| `where`, `sort` | As in `entries()`; need `type` |
| `fields` | Top-level field names to return for each entry, under `data`; needs `type`. Only short values: `string`, `date`, `reference`, `media`, `number`, `integer`, `boolean`, and arrays of these |
| `limit` | 1 to 200, default 100 |
| `offset` | 0 or more, default 0 |

The answer gains `total` (matches before the cut) and `next_offset` (`null` on the last page). Bad arguments are
`ValidationFailed` naming the argument. `fields` refuses `markdown`, objects and arrays of blocks, and cuts strings
after 200 characters with `…`, so an answer stays small; `get_entry` has the full text. With `type` `media`, `where`, `sort` and `fields` are refused: `list_media` is
the tool for that. Templates and the tool must share one implementation of `where` and `sort`, so they cannot drift.

### `describe_site`

- New `entry_counts`: the number of draft entries for each page and collection type.
- `pages` leaves out the pages of a type that has more than 50, so a news type with 300 articles does not fill the
  answer. `pages_omitted` lists those types; the agent uses `list_entries` for them.

### Texts

The server instructions say today that "Content is pages made of blocks". They must also explain collections: records
without a page of their own, shown by templates wherever the site lists them; that a changed record can change several
pages; and that a referenced entry is created first. The descriptions of `list_entries` and `delete_entry` change to
match.

## Tests and docs

- Unit tests for the schema rules, date validation, reference checks, and `where`/`sort` with missing values, ties,
  numbers, accents and arrays.
- Integration tests for rendering both kinds in live and preview mode, delete refusal, restore with a missing
  reference, and `list_entries` paging. The two tests that expect `collection` to be refused go.
- `ShippedThemeTest` builds sample content for any fork's schema: `SampleContent` must give valid dates, and the test
  must create the entries that references need, cycles of required references excepted.
- Docs: the field types and kinds in `docs/customizing.md`; a new recipe "List news, events or a team" in
  `docs/recipes.md`, with one page type and one collection; the stale "upcoming" list in `docs/reference.md`.
- The `chat-cms-site-builder` skill now treats a news list, events or a team as something a site can do; feeds,
  archives and paged lists stay outside.

## Left to the builder

- Class names and where the query code lives; how the snapshot carries type and field information to Twig.
- How the existence checks are passed to `ContentValidator`.
- Exact wording of errors, descriptions and docs.
- The order of work, as long as each commit passes the tests on its own.

## Later

- An optional route per collection (approach B), paged lists and feeds.
- A scheduled re-render, so date-filtered lists stay current.
