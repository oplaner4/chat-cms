# Collections Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A fork can declare records without URLs (`kind: collection`), the chat edits them, and any template lists, filters and sorts them together with page types.

**Architecture:** The schema registry learns the kind and two field types; dates and references are marked in the JSON schema (`format: date`, `x-reference`) and checked by the schema walk that already checks links. One class, `EntryQuery`, implements `where`/`sort`/`limit`/`offset` for both the Twig functions and `list_entries`. `ContentSnapshot` holds the entries of a release for the Twig functions. Storage does not change.

**Tech Stack:** PHP 8.3, Twig 3, opis/json-schema, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-26-collections-design.md`

## Global Constraints

- PHP 8.3+, `declare(strict_types=1)` in every file, namespace `ChatCms\`, PSR-4 from `app/src/`.
- No new Composer packages. `ext-intl` stays optional.
- `scripts/lint`: cyclomatic complexity under 15 per method.
- Files in `tests/fixtures/demo/` and the demo site in `app/` (schema, seed, templates) do not change.
- No mention of any real site in code, tests or docs; examples are events, venues, news, team.
- Each commit passes `scripts/test` and `scripts/lint` on its own. Commit messages follow `.agents/skills/commit-messages/SKILL.md` and end with `Co-Authored-By: Claude Opus 5.6 <noreply@anthropic.com>`.
- Work on branch `feat/collections`. Do not push.

## Review Focus

1. **Entry ids made of digits (`2024`):** PHP turns them into int array keys; listing, `entry()` and references must still work and return string ids. (Task 5, Task 6)
2. **Two block types in one array with a same-named reference field to different types:** each is checked against its own type. (Task 2)
3. **An entry in the draft whose type was removed from the schema:** deleting another entry must still work. (Task 3)
4. **An empty optional reference in a template (`entry('venue', null)`):** gives `null`, not an error. (Task 6)
5. **The home page in `entries('page')`:** `_url` is `/` live and `/_preview/` in the preview. (Task 6)

## File Structure

| File | Responsibility |
|---|---|
| `app/src/Schema/Kind.php`, `TypeDef.php`, `SchemaRegistry.php` | the kind, the field types, top-level field types per type |
| `app/src/Schema/ContentValidator.php` | date and reference checks; finds the references in an entry's data |
| `app/src/Error/EntryInUse.php` (new) | a delete refused because of references |
| `app/src/Draft/DraftService.php`, `EntrySummary.php` | save, delete and list with references and collections |
| `app/src/Query/EntryQuery.php`, `QueryError.php` (new) | the one implementation of `where`, `sort`, `limit`, `offset` |
| `app/src/Render/ContentSnapshot.php` | the entries of a release |
| `app/src/Render/EntryView.php` (new) | the shape templates see: data plus `_id`, `_type`, `_url` |
| `app/src/Render/EntryFunctions.php` (new) | the Twig functions `entries()` and `entry()` |
| `app/src/Install/Installer.php` | the seed order rule |
| `app/src/Mcp/Tools/EntryTools.php`, `SiteTools.php`, `app/src/Mcp/Instructions.php` | the tools and their texts |

The schema used in tests from Task 3 on, called **the events schema** below. Put it in `tests/Support/EventsSchema.php` in Task 3 as `EventsSchema::array(): array`; it is the array of `tests/fixtures/site/schema.php` (`require` it) with these types added:

```php
'venue' => ['kind' => 'collection', 'fields' => [
    'name' => ['type' => 'string', 'maxLength' => 80],
], 'required' => ['name']],
'event' => ['kind' => 'collection', 'fields' => [
    'title' => ['type' => 'string', 'maxLength' => 300],
    'date' => ['type' => 'date'],
    'price' => ['type' => 'number'],
    'venue' => ['type' => 'reference', 'to' => 'venue'],
    'related' => ['type' => 'array', 'items' => ['type' => 'reference', 'to' => 'event']],
    'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
    'body' => ['type' => 'markdown'],
], 'required' => ['title', 'date']],
```

---

### Task 1: The schema knows collections, dates and references

**Files:**
- Modify: `app/src/Schema/Kind.php`, `app/src/Schema/TypeDef.php`, `app/src/Schema/SchemaRegistry.php`
- Test: `tests/Unit/Schema/SchemaRegistryTest.php`

**Interfaces:**
- Produces: `Kind::Collection` (`'collection'`).
- Produces: `TypeDef::$fieldTypes`, a new last constructor parameter `public array $fieldTypes = []`: `array<string,string>`, top-level field name → declared type (`'string'`, `'markdown'`, `'media'`, `'date'`, `'reference'`, `'number'`, `'integer'`, `'boolean'`, `'object'`), and for an array the item type plus `[]` (`'string[]'`, `'object[]'`, `'array[]'`, and `'block[]'` for blocks). Page types include `'slug' => 'string'`. For `media` it stays `[]`.
- Produces: JSON schema nodes `['type' => 'string', 'format' => 'date', 'description' => 'A date, YYYY-MM-DD']` and `['type' => 'string', 'pattern' => '^[a-z0-9-]{1,64}$', 'x-reference' => 'venue', 'description' => "The id of an entry of type 'venue'"]`.

- [ ] **Step 1: Write the failing tests** in `SchemaRegistryTest`

Remove the rows `'collection kind'` (`broken()`) and `'collection before write_role'` (`brokenExact()`). Add these rows to `brokenExact()`, in the existing row style, with the exact messages:

| Schema | Message |
|---|---|
| collection `p` with `'template' => 'p.html.twig'` | `Type 'p': a collection has no template` |
| singleton `s`, field `a` = `['type' => 'reference']` | `type 's', field 'a': reference needs 'to'` |
| collection `p`, field `a` = reference to `ghost` | `Type 'p': a reference must point to a page or collection type, not 'ghost'` |
| collection `p`, reference to a declared singleton `s` | `Type 'p': a reference must point to a page or collection type, not 's'` |
| collection `p`, reference to `media` | `Type 'p': a reference must point to a page or collection type, not 'media'` |
| block `b` (used by no type), reference to `ghost` | `Block 'b': a reference must point to a page or collection type, not 'ghost'` |
| collection `p`, field `_id`; likewise page `p`, field `_url` | `Type 'p': '_id' is added automatically; do not declare it` (and `'_url'`) |

```php
public function test_collection_with_dates_and_references(): void
{
    $r = SchemaRegistry::fromArray(['types' => [
        'event' => ['kind' => 'collection', 'write_role' => 'publisher', 'fields' => [
            'date' => ['type' => 'date'],
            'venue' => ['type' => 'reference', 'to' => 'venue'],   // declared below: order does not matter
            'related' => ['type' => 'array', 'items' => ['type' => 'reference', 'to' => 'event']],
            'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'fields' => []]],
            'text' => ['type' => 'markdown'],
        ], 'required' => ['date']],
        'venue' => ['kind' => 'collection', 'fields' => ['name' => ['type' => 'string']]],
    ]]);
    $t = $r->type('event');
    self::assertSame(Kind::Collection, $t->kind);
    self::assertSame(Role::Publisher, $t->writeRole);
    self::assertNull($t->template);
    self::assertSame(['date' => 'date', 'venue' => 'reference', 'related' => 'reference[]', 'rows' => 'object[]', 'text' => 'markdown'], $t->fieldTypes);
    self::assertSame(['type' => 'string', 'format' => 'date', 'description' => 'A date, YYYY-MM-DD'], $t->jsonSchema['properties']['date']);
    self::assertSame(['type' => 'string', 'pattern' => '^[a-z0-9-]{1,64}$', 'x-reference' => 'venue', 'description' => "The id of an entry of type 'venue'"], $t->jsonSchema['properties']['venue']);
    self::assertSame('collection', $r->describe()['types']['event']['kind']);
}

public function test_page_field_types_include_slug_and_blocks(): void
{
    self::assertSame(['slug' => 'string', 'title' => 'string', 'description' => 'string', 'blocks' => 'block[]'],
        SchemaRegistry::fromArray($this->demo())->type('page')->fieldTypes);
}
```

- [ ] **Step 2: Run them:** `scripts/test --filter SchemaRegistryTest`. Expected: the new tests and rows FAIL.

- [ ] **Step 3: Implement**

Add the enum case, the `TypeDef` property and the two arms in `SchemaRegistry::field()`. `kind()` accepts `collection`; `'template'` and `_id`/`_type`/`_url` are refused in `typeDef()` after the `slug` check (the reserved names only for page and collection types). The target of a reference is checked in `fromArray()` after all types are built, blocks first, then types: walk the built JSON schema arrays and look at every string-valued `x-reference`. A field that is itself named `x-reference` has an array there, so it is not mistaken for one.

- [ ] **Step 4: Run** `scripts/test --filter SchemaRegistryTest`, then `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(schema): accept collections and the date and reference field types`

---

### Task 2: Dates and references are validated

**Files:**
- Modify: `app/src/Schema/ContentValidator.php`
- Test: `tests/Unit/Schema/ContentValidatorTest.php`

**Interfaces:**
- Consumes: the JSON schema nodes of Task 1.
- Produces: `ContentValidator::validate(string $type, array $data, callable $mediaExists, ?callable $entryExists = null): array`, with `$entryExists(string $type, string $id): bool`. `null` means that no entry exists, so a forgotten argument refuses references instead of letting them through.
- Produces: `ContentValidator::references(string $type, array $data): array`, a `list<array{path:string, type:string, id:string}>` in document order. It never throws on data that does not fit the schema; what is not a string at a reference is skipped.

- [ ] **Step 1: Write the failing tests**

Use a registry with collections `venue` (`name`), `person` (`name`) and `event`: `date` (date), `venue` (reference to `venue`), `related` (array of references to `event`), and `blocks` (array of the blocks `place` and `guest`, which both have a field `who`: in `place` a reference to `venue`, in `guest` one to `person`).

```php
#[DataProvider('dates')]
public function test_dates(mixed $value, ?string $error): void   // validates ['date' => $value]
// rows: '2027-06-12' => null, '2028-02-29' => null
//       '2027-02-29', '2027-6-1', '2027-06-12T10:00', "2027-06-12\n", '', 'tomorrow' => '/date: must be a date like 2027-06-12'
//       20270612 => '/date: must be a string'

public function test_references_must_exist(): void
// entryExists knows only venue/town-hall and event/2024
// ['venue' => 'town-hall', 'related' => ['2024']]  => []
// ['venue' => 'ghost']                             => ["/venue: venue 'ghost' does not exist"]
// ['related' => ['2024', 'ghost']]                 => ["/related/1: event 'ghost' does not exist"]
// ['venue' => 'No Such']                           => ['/venue: has an invalid format']   (the pattern error only)
// without the fourth argument, ['venue' => 'town-hall'] => ["/venue: venue 'town-hall' does not exist"]

public function test_same_field_in_two_blocks_refers_to_different_types(): void
// entryExists knows only venue/x and person/y
// blocks [place who=x, guest who=y] => []
// blocks [place who=y, guest who=x] => ["/blocks/0/who: venue 'y' does not exist", "/blocks/1/who: person 'x' does not exist"]

public function test_references_lists_them(): void
{
    self::assertSame([
        ['path' => '/venue', 'type' => 'venue', 'id' => 'town-hall'],
        ['path' => '/related/0', 'type' => 'event', 'id' => '2024'],
        ['path' => '/blocks/0/who', 'type' => 'person', 'id' => 'ann'],
    ], $v->references('event', ['venue' => 'town-hall', 'related' => ['2024', 7], 'blocks' => [['type' => 'guest', 'who' => 'ann'], 'junk']]));
    self::assertSame([], $v->references('event', ['related' => 'junk', 'blocks' => null]));
}
```

- [ ] **Step 2: Run** `scripts/test --filter ContentValidatorTest`. Expected: FAIL.

- [ ] **Step 3: Implement**

Turn `checkLinks()` into one walk over schema and data that calls a visitor for every string value with its schema node and path. The walk already picks the `oneOf` branch by the block's `type`, which is what the two-blocks test needs. `validate()` uses it for links, dates and references; `references()` uses it to collect. A date is valid when it matches `/^\d{4}-\d{2}-\d{2}$/D` and `checkdate()` agrees. Update the comment in `register()`: `date` is checked here too.

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(schema): validate dates and references to other entries`

---

### Task 3: References stay valid in the draft and in releases

**Files:**
- Create: `app/src/Error/EntryInUse.php`, `tests/Support/EventsSchema.php`
- Modify: `app/src/Draft/DraftService.php`, `app/src/Mcp/ErrorPresenter.php`, `app/src/Render/ContentSnapshot.php`
- Test: `tests/Integration/Draft/CollectionsTest.php` (new), `tests/Unit/Mcp/ErrorPresenterTest.php`

**Interfaces:**
- Consumes: `validate(..., $entryExists)` and `references()` of Task 2.
- Produces: `EntryInUse(string $key, list<string> $usedBy)` extends `DomainError`, message `Entry venue/town-hall is still referenced in the draft by: event/concert, event/fair`; presented with details `['entry' => $key, 'used_by' => $usedBy]`.
- Produces: `ContentSnapshot::type(string $name): ?TypeDef` (page and collection types only, else `null`), `ContentSnapshot::entries(string $type): list<array{id:string, data:array}>` ordered by id with `strcmp`, and `ContentSnapshot::entry(string $type, string $id): ?array` (the data).

- [ ] **Step 1: Write the failing tests** in `CollectionsTest`, with `TempSite::create()`, `writeSchema(EventsSchema::array())` and `new SiteServices($site, new FixedClock('2026-12-26T10:00:00Z'))`

```php
public function test_save_checks_references(): void
// saving event/concert with venue 'town-hall' before the venue exists: ValidationFailed, errors[0] is /venue "venue 'town-hall' does not exist"
// after saving venue/town-hall it returns version 1

public function test_an_entry_may_refer_to_itself_on_its_first_save(): void
// event/a with related ['a'] saves; deleting event/a then works

public function test_delete_is_refused_while_referenced(): void
// venue/town-hall used by event/fair and event/concert: EntryInUse with usedBy ['event/concert', 'event/fair'] (sorted)
// the venue is still in the draft and the revision did not move; after both events drop the field, delete works

public function test_delete_reports_a_stale_base_version_before_references(): void
// wrong base_version on a referenced venue: Conflict

public function test_a_referenced_page_cannot_be_deleted(): void
// schema plus collection 'link' with 'page' => reference to 'page'

public function test_restore_with_a_missing_reference_is_refused(): void
// event v1 refers to the venue, v2 does not, the venue is deleted, restore v1: ValidationFailed on /venue

public function test_delete_ignores_entries_of_a_type_the_schema_lost(): void
// save venue + event (without references), rewrite the schema without 'event', new SiteServices, delete the venue: works

public function test_singletons_still_cannot_be_deleted(): void
// NotAllowed 'singletons cannot be deleted'

public function test_snapshot_holds_collections_and_checks_references(): void
// ContentSnapshot::load($draft, ...): entries('event') has ids ['2024', 'concert'] as strings, entry('event', '2024') is its data,
// entry('event', 'ghost') and type('settings') and type('ghost') are null, type('venue')->kind is Kind::Collection
// with $m->entries['venue/town-hall'] unset: ContentInvalid, byEntry['event/concert'][0] is /venue "venue 'town-hall' does not exist"
```

In `ErrorPresenterTest` add `EntryInUse` in the style of `MediaInUse`.

- [ ] **Step 2: Run** `scripts/test --filter 'CollectionsTest|ErrorPresenterTest'`. Expected: FAIL.

- [ ] **Step 3: Implement**

- `DraftService::write()` passes an `$entryExists` that is true for the entry being written or when `$draft->version($type, $id) !== null`. Restore and patch go through `write()` and need nothing more.
- `DraftService::delete()`: refuse singletons by `Kind::Singleton`; after the base version check, collect the keys of draft entries whose `references()` name this entry, leaving out the entry itself and entries of unknown types, sorted; throw `EntryInUse` when there are any. Only page deletions touch redirects.
- `ContentSnapshot::load()` passes an `$entryExists` over `$m->entries`, handles `Kind::Collection`, and keeps the page and collection types and entries. Cast ids with `(string)`: digits become int keys.

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(draft): keep references between entries valid`

---

### Task 4: Seeds with references, and sample content for any schema

**Files:**
- Modify: `app/src/Install/Installer.php`, `tests/Support/SampleContent.php`, `tests/Integration/ShippedThemeTest.php`
- Test: `tests/Integration/Install/SeedReferencesTest.php` (new), `tests/Integration/SampleContentTest.php` (new)

**Interfaces:**
- Consumes: `validate(..., $entryExists)`; `ContentSnapshot` handling of collections.
- Produces: `SampleContent::id(string $type): string`, `'sample-' . strtolower($type)`.

- [ ] **Step 1: Write the failing tests**

`SeedReferencesTest` uses `TempSite::createDemo()` with the demo schema plus the `venue` and `event` types, and a `seed.php` made of the demo seed plus the entries named here:

```php
public function test_a_seed_may_refer_to_earlier_entries_and_to_itself(): void
// venue/hall, then event/a with venue 'hall' and related ['a']: install() publishes r_0001

public function test_a_reference_to_a_later_entry_stops_before_anything_is_created(): void
// event/a (venue 'hall') before venue/hall: RuntimeException whose message contains 'Seed entry event/a',
// "/venue: venue 'hall' does not exist" and 'may refer only to itself and to entries above it'; data/entries does not exist
```

`SampleContentTest`: with `TempSite::createDemo()` and a schema of the demo plus two collections that refer to each other in **required** fields, a required `date`, and a camel-case page type `newsItem` that uses `page.html.twig`, the sample entries written as in Step 3 publish without an error.

- [ ] **Step 2: Run** `scripts/test --filter 'SeedReferencesTest|SampleContentTest'`. Expected: FAIL.

- [ ] **Step 3: Implement**

- `Installer::checkAgainstSchema()` passes an `$entryExists` that knows the entry itself and the seed entries before it. When it answered `false` at least once for an entry, end the exception message with ` (a seed entry may refer only to itself and to entries above it)`.
- `SampleContent`: `date` gives `'2027-01-15'`, `reference` gives `self::id($def['to'])`.
- `ShippedThemeTest::test_seed_fits_the_schema_and_has_a_home_page` applies the same order rule: `$entryExists` knows the entries seen so far, including the current one.
- `ShippedThemeTest::test_every_block_renders_with_content_escaped` makes one sample entry of every page and collection type. It appends them with `$app->entries->append()` and puts them all in the draft with one `saveDraft()` (as `TempSite::addMedia()` does), because entries that refer to each other cannot be saved one by one; publish validates them all. Put this in `TempSite::addSamples(App $app, SampleContent $sample): list<string>` returning the page slugs, and use it in `SampleContentTest` too.

- [ ] **Step 4: Run** `scripts/test --group site`, then `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(install): let seed entries refer to earlier ones`

---

### Task 5: One query for templates and tools

**Files:**
- Create: `app/src/Query/EntryQuery.php`, `app/src/Query/QueryError.php`
- Test: `tests/Unit/Query/EntryQueryTest.php`

**Interfaces:**
- Consumes: `TypeDef::$fieldTypes`.
- Produces: `QueryError(string $option, string $problem)` extends `\InvalidArgumentException`; public readonly `$option` (a JSON pointer such as `/where/date/from`) and `$problem`; message `"$option: $problem"`.
- Produces: `EntryQuery::from(TypeDef $type, array $options, bool $intl = true): EntryQuery`. Options `where`, `sort`, `limit`, `offset`; an absent or `null` option is its default. Throws `QueryError`.
- Produces: `EntryQuery::apply(array $rows): array{rows: list<array>, total: int}`. Each row is an array with at least `id` (string) and `data` (array); rows come back untouched. `total` counts the matches before `offset` and `limit`.

- [ ] **Step 1: Write the failing tests** with the `event` type of the events schema plus `'free' => ['type' => 'boolean']` and `'seats' => ['type' => 'integer']`. A helper `ids(array $options, bool $intl = true): list<string>` runs a query over fixed rows.

Results to assert:
- Default order is by id with `strcmp`, ids as strings, including `'2024'`.
- `where`: `['title' => 'A']` exact and case-sensitive; `['price' => 10]` matches `10.0`; `['free' => false]` does not match a row without `free`; `['tags' => 'jazz']` matches a row whose list contains it; `['venue' => 'hall']`; two fields are both required.
- `where` ranges: `['date' => ['from' => '2027-01-01', 'to' => '2027-12-31']]` includes both ends; `from` alone; `['price' => ['to' => 10]]`; a row without the field never matches.
- `sort`: `'date'`, `'-date'`, `['-date', 'title']`, `'price'` with 9 before 10, `'free'` with `false` first, `'-_id'`. Rows without the field are last for `'price'` **and** `'-price'`. Ties are in ascending id order, also when descending.
- `sort: 'title'` with `intl` orders `apple, Čapek, Dvořák, zebra`, ignoring case (skip when `Collator` does not exist); with `$intl = false` it orders `apple, zebra, Čapek` for those three.
- `limit: 0` gives no rows and the full `total`; `offset` past the end gives no rows; `limit` and `offset` together cut the right window.

Errors as `option: problem`, exact:

| Options | Message |
|---|---|
| `['order' => 'date']` | `/order: is not an option; use where, sort, limit or offset` |
| `['where' => 'x']` | `/where: must be an object` |
| `['where' => ['dat' => 'x']]` | `/where/dat: is not a field of 'event'` |
| `['where' => ['body' => 'x']]` | `/where/body: cannot be filtered (markdown)` |
| `['where' => ['price' => '10']]` | `/where/price: must be a number` |
| `['where' => ['title' => null]]` | `/where/title: must be a string` |
| `['where' => ['date' => 'today']]` | `/where/date: must be a date like 2027-06-12` |
| `['where' => ['date' => ['from' => 'today']]]` | `/where/date/from: must be a date like 2027-06-12` |
| `['where' => ['date' => []]]` and `['where' => ['date' => ['since' => '2027-01-01']]]` | `/where/date: must have from, to or both` |
| `['where' => ['title' => ['from' => 'a']]]` | `/where/title: from and to work only for date, number and integer fields` |
| `['sort' => 'dat']` | `/sort: 'dat' is not a field of 'event'` |
| `['sort' => 'tags']` | `/sort: 'tags' cannot be sorted (string[])` |
| `['sort' => 5]` | `/sort: must be a field name or a list of field names` |
| `['limit' => -1]`, `['offset' => '2']` | `/limit: must be a whole number, 0 or more` (and `/offset`) |

- [ ] **Step 2: Run** `scripts/test --filter EntryQueryTest`. Expected: FAIL.

- [ ] **Step 3: Implement**

Filterable: `string`, `date`, `reference`, `media`, `number`, `integer`, `boolean`, and arrays of these. Sortable: `string`, `date`, `number`, `integer`, `boolean`, and `_id`. Numbers compare with `<=>`, dates and `_id` with `strcmp`, strings with `new \Collator('root')` at strength `\Collator::SECONDARY`, or `strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8'))` without `intl`. A missing value is moved last before the direction is applied. A stored value of the wrong type counts as missing (the draft may hold entries that no longer fit the schema).

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(query): filter, sort and cut lists of entries`

---

### Task 6: `entries()` and `entry()` in templates

**Files:**
- Create: `app/src/Render/EntryView.php`, `app/src/Render/EntryFunctions.php`
- Modify: `app/src/Render/TwigFactory.php`, `app/src/Render/PageRoutes.php`
- Test: `tests/Integration/Render/EntriesTest.php` (new)

**Interfaces:**
- Consumes: `ContentSnapshot::type()/entries()/entry()` (Task 3), `EntryQuery`, `QueryError` (Task 5).
- Produces: `EntryView::of(TypeDef $type, string $id, array $data, string $prefix): array`, the data plus `_id`, `_type` and `_url` (`null` for a collection; `Links::withPrefix()` of `/` or `/<slug>/` for a page).
- Produces: `EntryFunctions(ContentSnapshot $c, string $prefix)` with `entries(string $type, array $options = []): list<array>` and `entry(string $type, mixed $id): ?array`, registered as the Twig functions `entries` and `entry`. The `page` variable of `PageRoutes` is an `EntryView` too.

- [ ] **Step 1: Write the failing tests** with the events schema and `SiteServices`; each writes `page.html.twig` with the snippet under test and reads the rendered file

```php
public function test_lists_sorts_and_limits(): void
// {% for e in entries('event', {where: {date: {from: '2027-01-01'}}, sort: 'date', limit: 2}) %}[{{ e._id }}|{{ e._type }}|{{ e.date|date('j. n. Y') }}|{{ e._url is null ? 'none' : 'url' }}]{% endfor %}

public function test_page_urls_live_and_in_the_preview(): void
// entries('page')|map(p => p._url)|join(' ') is '/about/ /' live and '/_preview/about/ /_preview/' in the preview (ids about, home)

public function test_a_page_url_passed_through_url_again_is_reported_in_the_preview(): void
// <a href="{{ url(entries('page')|first._url) }}">: RenderFailed, a problem contains 'broken link /_preview/_preview/about/'

public function test_entry_follows_a_reference(): void
// entry('venue', e.venue).name gives the name; entry('venue', null), entry('venue', 'ghost') and entry('venue', 7) are null; entry('event', '2024')._id is '2024'

public function test_page_knows_its_own_id(): void
// {{ page._id }} {{ page._type }} {{ page._url }} on the about page: 'about page /about/'
// entries('link', {where: {page: page._id}}) lists the entries that refer to this page (collection 'link' as in Task 3)

public function test_a_declared_type_without_entries_is_an_empty_list(): void

public function test_content_is_escaped(): void
// an event titled '<b>x</b>' is printed as '&lt;b&gt;x&lt;/b&gt;'

public function test_works_in_the_layout_blocks_and_404(): void

#[DataProvider('mistakes')]
public function test_mistakes_stop_the_render(string $twig, string $part): void   // RenderFailed; a problem contains $part and 'page.html.twig'
// entries('evnt')                          "entries(): 'evnt' is not a page or collection type"
// entries('settings')                      "entries(): 'settings' is not a page or collection type"
// entry('media', 'x')                      "entry(): 'media' is not a page or collection type"
// entries('event', {sort: 'dat'})          "entries('event'): /sort: 'dat' is not a field of 'event'"
```

- [ ] **Step 2: Run** `scripts/test --filter EntriesTest`. Expected: FAIL.

- [ ] **Step 3: Implement** the two classes. `EntryFunctions` turns `QueryError` and an unknown type into `Twig\Error\RuntimeError` with the messages above, so that the renderer collects them as `RenderFailed` with the template's name and line.

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(render): list entries from templates`

---

### Task 7: `list_entries` filters, sorts and pages

**Files:**
- Modify: `app/src/Draft/EntrySummary.php` (new last property `public array $data = []`), `app/src/Draft/DraftService.php` (`list()` fills it), `app/src/Mcp/Tools/EntryTools.php`, `tests/Support/McpHarness.php`
- Test: `tests/Integration/Mcp/ListEntriesTest.php` (new)

**Interfaces:**
- Consumes: `EntryQuery`, `QueryError`.
- Produces: `McpHarness::create(?SafeFetcher $fetcher = null, array $config = [], ?Bucket $bucket = null, array $types = [])`: `$types` are added to the demo schema before the app boots.
- Produces: the answer `['entries' => …, 'total' => int, 'next_offset' => ?int]`.

- [ ] **Step 1: Write the failing tests** with the `venue` and `event` types added to the harness, and 105 events

```php
public function test_default_is_cut_at_100(): void
// type event: 100 rows, total 105, next_offset 100; with offset 100: 5 rows, next_offset null
// the rows keep today's keys: key, type, id, version, changed, last_by, slug (no data)

public function test_where_sort_and_fields(): void
// where {date: {from: …}}, sort '-date', fields ['title', 'date', 'tags'], limit 2:
// data holds exactly those of the fields the entry has; an entry with none of them has data {} on the wire

public function test_long_strings_are_cut(): void
// a 250-character title with 'ž' at position 200 comes back as its first 200 characters plus '…'; also inside a list of strings; 200 characters stay whole

public function test_paging_without_a_type(): void
// limit 2 over all types: the order of the whole list today, right total

#[DataProvider('refused')]
public function test_refused(array $args, string $path, string $message): void   // error ValidationFailed, details.errors[0]
// {where: {title: 'x'}} without type           /where   'needs type'      (likewise /sort and /fields)
// {type: 'media', sort: 'alt'}                 /sort    'cannot be used with media; use list_media'   (likewise /where and /fields)
// {type: 'event', fields: ['body']}            /fields/0  'cannot be listed (markdown); use get_entry'
// {type: 'event', fields: ['title', 'nope']}   /fields/1  "is not a field of 'event'"
// {type: 'event', where: {dat: 'x'}}           /where/dat "is not a field of 'event'"
// {limit: 0}, {limit: 201}                     /limit   'must be between 1 and 200'
// {offset: -1}                                 /offset  'must not be negative'
```

- [ ] **Step 2: Run** `scripts/test --filter ListEntriesTest`. Expected: FAIL.

- [ ] **Step 3: Implement**

Input schema: `where` `{type: object}`; `sort` `{type: [string, array], items: {type: string}}`; `fields` `{type: array, items: {type: string}}`; `limit` 1–200; `offset` from 0. `fields` accepts the filterable types of Task 5; expose them there as `EntryQuery::isShort(string $fieldType): bool` and use it in both places. Without `type` the list is only cut. Description:

> List the entries in the draft, with their version, whether they changed since the live release and who edited them last. With type you can filter with where (a field equals a value or a list contains it, or {from, to} for dates and numbers), sort by a field (-field for descending) and get short fields in data with fields. At most limit rows (100 by default) come back; total counts all matches, and next_offset is the offset of the next page.

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS, the existing `EntryToolsTest` and `MediaToolsTest` unchanged.

- [ ] **Step 5: Commit** `feat(mcp): filter, sort and page list_entries`

---

### Task 8: The agent learns about collections

**Files:**
- Modify: `app/src/Mcp/Tools/SiteTools.php`, `app/src/Mcp/Tools/EntryTools.php` (the `delete_entry` description), `app/src/Mcp/Instructions.php`
- Test: `tests/Integration/Mcp/SiteToolsTest.php`, `tests/Integration/Mcp/EntryToolsTest.php`

**Interfaces:**
- Consumes: `McpHarness::create(..., $types)`, `EntrySummary::$data`, `EntryInUse`.
- Produces: `describe_site` keys `entry_counts` (`{type: int}` for page and collection types, zero included) and `pages_omitted` (list of type names), placed after `pages`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_describe_site_counts_entries(): void
// demo plus venue and event, 3 events: entry_counts === ['page' => 2, 'venue' => 0, 'event' => 3], pages_omitted === [], no event in pages

public function test_describe_site_leaves_out_types_with_more_than_50_pages(): void
// extra page type 'news' (template page.html.twig, fields like the demo page): with 50 entries they are in pages;
// with 51 none is, pages_omitted === ['news'], and the pages of type 'page' are still listed

public function test_deleting_a_referenced_entry_is_a_clear_tool_error(): void
// error 'EntryInUse', details ['entry' => 'venue/hall', 'used_by' => ['event/a']]

public function test_instructions_explain_collections(): void
// Instructions::TEXT contains 'collection', 'list_entries' and 'Create an entry before you refer to it'
```

- [ ] **Step 2: Run** `scripts/test --filter 'SiteToolsTest|EntryToolsTest'`. Expected: FAIL.

- [ ] **Step 3: Implement**, with these texts

In `Instructions::TEXT`, replace the line `Content is pages made of blocks; layout and design are not editable.` with:

```
Content is pages made of blocks, and on some sites collections: records without a page of their own (such as events or people) that the site's templates list wherever they belong. One changed record can change several pages. Layout and design are not editable.
Find entries of a large type with list_entries (where, sort, fields, limit). Create an entry before you refer to it from another one; an entry that others refer to cannot be deleted.
```

`delete_entry`: `Remove an entry from the draft; ask the user first. Pass base_version from get_entry; the entry stays live until the next publish. Refused with EntryInUse while other entries refer to it: change those first.`

`describe_site`: `Call this first in every conversation. Returns the content types and blocks with their schemas, the pages (types with more than 50 are only counted: use list_entries), the number of entries per type, the site guidelines, what is live and who you are; takes no arguments.`

- [ ] **Step 4: Run** `scripts/test`, `scripts/lint` and, with Docker running, `scripts/test-http`. Expected: PASS. If Docker is not available, say so in the report instead of skipping silently.

- [ ] **Step 5: Commit** `feat(mcp): tell the agent about collections`

---

### Task 9: Docs and the site-builder skill

**Files:**
- Modify: `docs/customizing.md`, `docs/recipes.md`, `docs/reference.md`, `.agents/skills/chat-cms-site-builder/SKILL.md`, `pitfalls.md`, `interview.md`
- Test: `tests/Integration/Render/RecipeTest.php` (new)

**Interfaces:**
- Consumes: everything above.

- [ ] **Step 1: Write the failing test.** `RecipeTest` takes the PHP and Twig code blocks of the recipe's section out of `docs/recipes.md`, builds a site from them (demo schema plus the recipe's types, the recipe's templates) with two news pages and three people, publishes, and asserts that the overview shows the newer article first with a link to its page, and the people in the order of their `order` field. This keeps the recipe working.

- [ ] **Step 2: Run** `scripts/test --filter RecipeTest`. Expected: FAIL (no such section).

- [ ] **Step 3: Write the docs**

- `docs/recipes.md`, new section `## List news, events or a team` after "Add a settings field", linked from the list in `customizing.md`. In this order:
  1. How to choose the kind: a page of its own → a `page` type; only shown in lists → a `collection`. Changing it later means moving the content.
  2. Schema: a page type `news` (`title`, `description`, `date`, `text`) and a collection `person` (`name`, `role`, `photo`, `order`), and a block `latestNews`.
  3. Templates: `news.html.twig`, `blocks/latestNews.html.twig` with `entries('news', {sort: '-date', limit: 3})` and `_url`, and a team list sorted by `order`.
  4. References: `['type' => 'reference', 'to' => 'person']` as an author, followed with `entry('person', page.author ?? null)`, and the reverse list with `page._id`. Blocks are included with `only`, so pass `page: page` in the `include` when a block needs it.
  5. The option table of the spec, `date('j. n. Y')`, and that `_url` is used as it is, without `url()`.
  6. Limits: lists are as fresh as the last publish; a time of day is a `string` with a `maxLength` (the sample content of the Shipped* tests cannot satisfy a `pattern`).
- `docs/customizing.md`: the kinds and the field types `date` and `reference` in "Content and templates"; in the seed sentence, that an entry may refer only to entries above it; under "Schema changes on a live site", that changing a type's kind is a breaking change.
- `docs/reference.md`, "Known limitations": date-filtered lists go stale until the next publish or `rerender`; accented letters sort after `z` without `intl`; `_id`, `_type` and `_url` cannot be field names in pages and collections.
- `SKILL.md`: take "a blog or news list" out of the needs a site cannot meet. `pitfalls.md`: replace the row about blogs, news lists and archives with one for "RSS feeds, archives by year, long lists split into pages". `interview.md`: keep `collection` out of the words said to the creator; suggest "a list of events that the chat keeps up to date".

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS. Follow every new link and anchor once.

- [ ] **Step 5: Commit** `docs(collections): add the recipe and the reference for collections`
