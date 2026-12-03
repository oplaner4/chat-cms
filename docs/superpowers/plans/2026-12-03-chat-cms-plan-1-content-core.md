# Chat CMS Plan 1: Content Core Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A new repository whose PHP domain layer stores versioned content, validates it against a forker-defined schema, and publishes, rolls back and re-renders a static Twig-rendered site, driven from a CLI.

**Architecture:** Plain PHP 8.3 library code under `app/src` with no HTTP layer yet. Content is immutable JSON version files plus manifests (draft, releases) under `data/`; a release is rendered to `public_html/releases/r_NNNN/` and made live by an atomic pointer switch. Every write goes through domain services that take an `Actor` and enforce roles, so later plans (MCP, sign-in) only add transport.

**Tech Stack:** PHP 8.3, Composer (vendor dir `app/vendor`), `twig/twig` 3, `league/commonmark` 2.10, `opis/json-schema` 2.6, PHPUnit 12, Docker Compose for all commands.

**Spec:** `docs/superpowers/specs/2026-12-03-chat-managed-website-design.md` (§18 amendments win). Roadmap: `docs/superpowers/plans/2026-12-03-chat-cms-roadmap.md`.

## Global Constraints

- **Do not open, copy or imitate the prototype repository's code** (`chat-cms-prototype`). Only its `docs/` are inputs.
- PHP ≥ 8.3; `declare(strict_types=1);` in every PHP file; namespace `ChatCms\`; PSR-4 root `app/src/`.
- Required extensions only: `json`, `fileinfo`, `gd`, `mbstring`, `openssl`. No database, no long-running process.
- Composer never runs on the host: `app/vendor/` is part of the release folder. Nothing may be required from outside `app/`.
- `data/` and `app/` are never web-reachable; nothing in this plan writes into `public_html/` except under `public_html/releases/`.
- Entry id: `[a-z0-9-]{1,64}`. Page slug: `""` or `[a-z0-9-]+(/[a-z0-9-]+)*`. Media id: `m_` + 12 hex. Release id: `r_` + 4-digit zero-padded number (`r_0001`; grows past 4 digits naturally).
- Reserved first slug segments: `mcp`, `oauth`, `upload`, `media`, `releases`, `_preview`, `.well-known`.
- Version files and release manifests are immutable except a release's `status`.
- Twig auto-escaping is never disabled. `|raw` appears in shipped templates only on the `markdown` filter's output.
- Allowed link schemes: `https:`, `http:`, `mailto:`, `tel:`, and site-relative paths starting with `/` (not `//`).
- Rendered-folder retention default: 20 releases. Stale `rendering` release timeout: 10 minutes.
- All commands run as `docker compose run --rm dev <cmd>`; tests as `./t [phpunit args]`.

## Review Focus

1. **Two PHP processes write at once** (two chat sessions saving): both saves must land as distinct versions or one must fail with a conflict; no version file may be overwritten and `draft.json` must never be half-written. → Task 4 (`two_processes_get_distinct_versions`), Task 5 (`concurrent_saves_to_one_entry_conflict`).
2. **Content containing markup or template syntax** (`<script>`, `{{ 7*7 }}`, `{% include %}`, `javascript:` links, `"><img onerror>` in alt text, Markdown with raw HTML): must appear as inert text in the rendered HTML. → Task 7 and Task 8 (`hostile_content_is_inert`).
3. **A publish that dies midway** (PHP time limit, exception in a template): the previous release must stay live and the next publish must work. → Task 10 (`failed_render_keeps_previous_live`, `stale_rendering_release_is_marked_failed`).
4. **Schema or templates changed under existing content** (forker removes a field or a block type): `rerender` and rollback-to-pruned must refuse with the list of failing entries, never render partial pages. → Task 10 (`rerender_refuses_when_content_fails_schema`, `rollback_to_pruned_release_refuses_when_invalid`).
5. **Host that forbids symlinks**: publishing and rollback must still switch the live release. → Task 9 (`falls_back_to_htaccess_when_symlink_fails`).

---

## File Structure

```
chat-cms/
├── composer.json, composer.lock, phpunit.xml, compose.yaml, Dockerfile.dev, t, .gitignore
├── docs/superpowers/{specs,plans}/…            copied from the prototype repo's docs/
├── app/
│   ├── bin/cms                                  CLI entry (init, render, status)
│   ├── config.example.php                       documented config template
│   ├── schema.php                               shipped demo schema
│   ├── templates/                               shipped demo theme (Twig)
│   │   ├── layout.html.twig, page.html.twig, 404.html.twig
│   │   └── blocks/{hero,text,gallery,cta,columns}.html.twig
│   └── src/
│       ├── Paths.php, Config.php, Actor.php, Role.php, Ids.php, Clock.php
│       ├── Error/                               typed exceptions (one class each)
│       ├── Schema/{Kind,TypeDef,SchemaRegistry,ContentValidator,FieldError}.php
│       ├── Store/{JsonFile,WriteLock,PublishLock,EntryStore,EntryVersion,VersionMeta,Manifest,ManifestStore,AuditLog}.php
│       ├── Draft/{DraftService,EntryPatcher,Redirects,EntrySummary,DraftChanges,Change}.php
│       ├── Render/{Links,Markdown,ContentSnapshot,Route,RouteProvider,PageRoutes,FixedRoutes,TwigFactory,Renderer,RenderMode,RenderReport,CodeHash}.php
│       ├── Release/{ReleaseService,LiveSwitch,Retention,PreviewService,PreviewResult}.php
│       ├── Install/{Installer,SeedContent}.php
│       └── App.php                              wires the services from Paths + Config
└── tests/
    ├── Support/{TempSite,Actors,FixedClock}.php
    ├── fixtures/site/{schema.php,templates/…}   minimal schema + templates for tests
    ├── Unit/…  Integration/…
```

Each `Error/` class extends `ChatCms\Error\DomainError` (extends `\RuntimeException`) and exposes its payload as public readonly properties:

| Class | Payload |
|---|---|
| `InvalidId` | `string $kind, string $value` |
| `SchemaError` | message only |
| `UnknownType` | `string $type` |
| `ValidationFailed` | `list<FieldError> $errors` |
| `Conflict` | `int $currentVersion, string $by, string $at` |
| `Forbidden` | `Role $required` |
| `NotFound` | `string $what` |
| `SlugTaken` | `string $slug, string $byEntry` |
| `StaleDraft` | `int $currentRevision, list<Change> $changesSince` |
| `DraftHasChanges` | `list<Change> $changes` |
| `ContentInvalid` | `array<string, list<FieldError>> $byEntry` |
| `RenderFailed` | `list<string> $problems` |
| `Busy` | message only |
| `NotRollbackable` | `string $releaseId, string $status` |

---

### Task 1: Repository, Docker dev environment, core value types

**Files:**
- Create: `composer.json`, `phpunit.xml`, `compose.yaml`, `Dockerfile.dev`, `t`, `.gitignore`, `app/config.example.php`
- Create: `app/src/{Paths,Config,Actor,Role,Ids,Clock}.php`, `app/src/Error/*.php` (all classes in the table above)
- Create: `tests/Support/{TempSite,Actors,FixedClock}.php`, `tests/fixtures/site/schema.php` (empty `['types'=>[], 'blocks'=>[]]` for now)
- Test: `tests/Unit/{IdsTest,RoleTest,ConfigTest}.php`

**Interfaces — Produces:**
```php
enum Role: string { case Editor = 'editor'; case Publisher = 'publisher';
    public function allows(Role $required): bool; }          // Publisher allows both; Editor allows Editor only
final readonly class Actor { public function __construct(
    public string $id, public string $name, public Role $role, public string $client) {} }
final readonly class Paths { public function __construct(public string $app, public string $data, public string $public) {}
    public function entries(): string;      // {data}/entries
    public function releases(): string;     // {data}/releases
    public function locks(): string;        // {data}/locks
    public function preview(): string;      // {data}/preview
    public function cache(): string;        // {data}/cache
    public function rendered(string $releaseId): string;   // {public}/releases/{id}
    public function templates(): string;    // {app}/templates
    public function schemaFile(): string;   // {app}/schema.php
}
final class Ids {
    public const RESERVED = ['mcp','oauth','upload','media','releases','_preview','.well-known'];
    public static function entryId(string $v): string;   // returns $v or throws InvalidId('entry', $v)
    public static function slug(string $v): string;      // throws InvalidId('slug', $v), also for reserved first segment
    public static function mediaId(string $v): string;
    public static function release(int $n): string;      // 1 -> 'r_0001'
    public static function releaseNumber(string $id): int; // throws InvalidId('release', $id)
    public static function typeName(string $v): string;  // [a-z][a-zA-Z0-9]{0,31}
}
interface Clock { public function now(): \DateTimeImmutable; }   // SystemClock implements it (UTC)
final readonly class Config { public static function fromFile(string $file): self;
    public string $baseUrl; public bool $allowSetup; public int $retention;   // default 20
    /** @var list<array{provider:string,id:string|int,name:string,role:string}> */ public array $users; }
// tests/Support
final class TempSite { public Paths $paths; public static function create(): self;  // temp dir with app/ (fixtures copied), data/, public_html/
    public function writeSchema(array $schema): void; public function writeTemplate(string $rel, string $twig): void; public function destroy(): void; }
final class Actors { public static function editor(string $name='ed'): Actor; public static function publisher(string $name='pub'): Actor; }
final class FixedClock implements Clock { public function __construct(string $iso); public function advance(string $interval): void; }
```
`Config::fromFile` throws `SchemaError` when `base_url` is missing, not `https://` (except `http://localhost…`), or has a path or trailing slash.

- [ ] **Step 1: Create the repository and dev environment**

```bash
mkdir ~/Documents/chat-cms && cd ~/Documents/chat-cms && git init -b main
mkdir -p docs && cp -r ../chat-cms-prototype/docs/superpowers docs/
```
`Dockerfile.dev`: `FROM php:8.3-cli`; install `git unzip libzip-dev libpng-dev libjpeg-dev libwebp-dev`; `docker-php-ext-configure gd --with-jpeg --with-webp`; `docker-php-ext-install gd zip exif`; copy Composer from `composer:2`; `WORKDIR /repo`.
`compose.yaml`: service `dev` built from `Dockerfile.dev`, volume `.:/repo`, `user: "${UID:-1000}:${GID:-1000}"`, env `COMPOSER_HOME=/tmp/composer`.
`composer.json`: name `chat-cms/chat-cms`, `require` `php:^8.3`, `ext-json`, `ext-mbstring`, `twig/twig:^3.31`, `league/commonmark:^2.10`, `opis/json-schema:^2.6`; `require-dev` `phpunit/phpunit:^12`; `config.vendor-dir: app/vendor`; autoload `ChatCms\\` → `app/src/`, autoload-dev `ChatCms\\Tests\\` → `tests/`.
`t`: `#!/bin/sh` + `exec docker compose run --rm dev app/vendor/bin/phpunit "$@"` (chmod +x).
`.gitignore`: `/data/`, `/public_html/releases/`, `/public_html/media/`, `/app/config.php`. (`app/vendor/` is committed only in release builds; ignore it in git too.)
`phpunit.xml`: suites `Unit`, `Integration`; `failOnWarning`, `failOnDeprecation` true.

Run: `docker compose build dev && docker compose run --rm dev composer install`
Expected: ends with "Generating autoload files".

- [ ] **Step 2: Write the failing tests**

```php
// tests/Unit/IdsTest.php
#[DataProvider('validSlugs')] public function test_accepts_slug(string $s): void { self::assertSame($s, Ids::slug($s)); }
public static function validSlugs(): array { return [[''], ['about'], ['a-b/c-1'], ['products/widgets/blue']]; }
#[DataProvider('badSlugs')] public function test_rejects_slug(string $s): void { $this->expectException(InvalidId::class); Ids::slug($s); }
public static function badSlugs(): array { return [['/about'], ['about/'], ['About'], ['a//b'], ['../x'], ['a b'], ['mcp'], ['media/x'], ['_preview'], ['.well-known/x'], ["a\n"]]; }
public function test_entry_id_rules(): void {
    self::assertSame('home', Ids::entryId('home'));
    foreach (['', 'Home', 'a/b', '..', str_repeat('a', 65), 'a_b'] as $bad) {
        try { Ids::entryId($bad); self::fail($bad); } catch (InvalidId $e) { self::assertSame('entry', $e->kind); } } }
public function test_media_id(): void { self::assertSame('m_0123456789ab', Ids::mediaId('m_0123456789ab'));
    $this->expectException(InvalidId::class); Ids::mediaId('m_../../etc'); }
public function test_release_ids_round_trip(): void { self::assertSame('r_0001', Ids::release(1)); self::assertSame('r_12345', Ids::release(12345));
    self::assertSame(42, Ids::releaseNumber('r_0042')); $this->expectException(InvalidId::class); Ids::releaseNumber('r_../x'); }
// tests/Unit/RoleTest.php
public function test_publisher_allows_everything_editor_only_editor(): void {
    self::assertTrue(Role::Publisher->allows(Role::Editor)); self::assertTrue(Role::Publisher->allows(Role::Publisher));
    self::assertTrue(Role::Editor->allows(Role::Editor));    self::assertFalse(Role::Editor->allows(Role::Publisher)); }
// tests/Unit/ConfigTest.php  (writes a temp config file returning an array)
public function test_loads_defaults(): void { $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com']));
    self::assertSame(20, $c->retention); self::assertFalse($c->allowSetup); self::assertSame([], $c->users); }
#[DataProvider('badBaseUrls')] public function test_rejects_base_url(string $u): void { $this->expectException(SchemaError::class); Config::fromFile($this->cfg(['base_url' => $u])); }
public static function badBaseUrls(): array { return [['http://example.com'], ['https://example.com/'], ['https://example.com/site'], ['example.com'], ['']]; }
public function test_allows_http_localhost(): void { self::assertSame('http://localhost:8000', Config::fromFile($this->cfg(['base_url' => 'http://localhost:8000']))->baseUrl); }
```

- [ ] **Step 3: Run to verify they fail** — `./t` → errors "Class … not found".
- [ ] **Step 4: Implement the classes listed under Files** with the signatures above. `Ids` uses anchored regexes with the `D` modifier (so a trailing newline fails).
- [ ] **Step 5: Run** — `./t` → all green.
- [ ] **Step 6: Commit** — `git add -A && git commit -m "Scaffold repository, dev environment and core value types"`

---

### Task 2: Schema registry

**Files:**
- Create: `app/src/Schema/{Kind,TypeDef,SchemaRegistry}.php`
- Test: `tests/Unit/Schema/SchemaRegistryTest.php`

**Interfaces — Consumes:** `Ids::typeName`, `Role`, `SchemaError`, `UnknownType`.
**Produces:**
```php
enum Kind: string { case Page = 'page'; case Singleton = 'singleton'; case Media = 'media'; }
final readonly class TypeDef { public string $name; public Kind $kind; public Role $writeRole;
    public ?string $template;          // page kinds only, relative to templates/, default "{name}.html.twig"
    public array $jsonSchema;          // complete JSON Schema (draft 2020-12) for one entry's data
    /** @var list<string> */ public array $mediaPaths, $markdownPaths; }   // JSON-pointer patterns with '*' for array items
final class SchemaRegistry {
    public static function fromFile(string $file): self;       // throws SchemaError
    public static function fromArray(array $schema): self;
    public function type(string $name): TypeDef;               // throws UnknownType
    /** @return list<TypeDef> */ public function types(): array;   // includes built-in 'media'
    /** @return list<string> */ public function blockTypes(): array;
    public function describe(): array;                         // ['types'=>[name=>['kind','write_role','schema']], 'blocks'=>[name=>schema]]
}
```

**Schema file format** (what a forker writes; this is the contract):
```php
return [
  'types' => [
    'page' => ['kind' => 'page', 'template' => 'page.html.twig',
      'fields' => ['title' => ['type' => 'string', 'maxLength' => 120],
                   'description' => ['type' => 'string', 'maxLength' => 160],
                   'blocks' => ['type' => 'array', 'items' => ['blocks' => ['hero', 'text']]]],
      'required' => ['title', 'description', 'blocks']],
    'settings' => ['kind' => 'singleton', 'fields' => [...], 'required' => [...]],
    'guidelines' => ['kind' => 'singleton', 'write_role' => 'publisher', 'fields' => ['text' => ['type' => 'markdown']], 'required' => ['text']],
  ],
  'blocks' => [
    'hero' => ['fields' => ['title' => ['type' => 'string'], 'image' => ['type' => 'media']], 'required' => ['title']],
    'text' => ['fields' => ['body' => ['type' => 'markdown']], 'required' => ['body']],
  ],
];
```
Translation rules to JSON Schema: every object gets `additionalProperties: false`; field types `string` (`maxLength`, `pattern`, `enum`, `format: url|path`), `number`, `integer`, `boolean`, `object` (`fields`, `required`), `array` (`items`, `minItems`, `maxItems`); `media` → `{type: string, pattern: ^m_[0-9a-f]{12}$}`; `markdown` → `{type: string, maxLength: 50000}`; `items: {blocks: [...]}` → `oneOf` of each block's object schema with an added required `type: {const: <block name>}`. Page kinds get an implicit required `slug` string field. The built-in `media` type has fields `file, variants (object), mime, width, height, bytes, sha256, alt, caption, hidden (boolean)`, required `file, mime, bytes, sha256, alt`.

- [ ] **Step 1: Write the failing tests**

```php
private function demo(): array { /* the format example above, complete */ }
public function test_builds_types_with_defaults(): void { $r = SchemaRegistry::fromArray($this->demo());
    self::assertSame(Kind::Page, $r->type('page')->kind); self::assertSame(Role::Editor, $r->type('page')->writeRole);
    self::assertSame(Role::Publisher, $r->type('guidelines')->writeRole); self::assertSame(Kind::Media, $r->type('media')->kind);
    self::assertSame(['hero', 'text'], $r->blockTypes()); }
public function test_page_schema_requires_slug_and_closes_objects(): void { $s = SchemaRegistry::fromArray($this->demo())->type('page')->jsonSchema;
    self::assertContains('slug', $s['required']); self::assertFalse($s['additionalProperties']);
    $hero = $s['properties']['blocks']['items']['oneOf'][0];
    self::assertSame('hero', $hero['properties']['type']['const']); self::assertContains('type', $hero['required']); self::assertFalse($hero['additionalProperties']); }
public function test_records_media_and_markdown_paths(): void { $t = SchemaRegistry::fromArray($this->demo())->type('page');
    self::assertSame(['/blocks/*/image'], $t->mediaPaths); self::assertSame(['/blocks/*/body'], $t->markdownPaths); }
public function test_unknown_type_throws(): void { $this->expectException(UnknownType::class); SchemaRegistry::fromArray($this->demo())->type('nope'); }
#[DataProvider('broken')] public function test_rejects_broken_schema(array $schema, string $messagePart): void {
    try { SchemaRegistry::fromArray($schema); self::fail(); } catch (SchemaError $e) { self::assertStringContainsString($messagePart, $e->getMessage()); } }
public static function broken(): array { return [
    'collection kind' => [['types' => ['post' => ['kind' => 'collection', 'fields' => []]], 'blocks' => []], "kind 'collection' is not supported in this version"],
    'unknown kind'    => [['types' => ['x' => ['kind' => 'weird', 'fields' => []]], 'blocks' => []], "unknown kind 'weird'"],
    'unknown block'   => [['types' => ['page' => ['kind' => 'page', 'fields' => ['blocks' => ['type' => 'array', 'items' => ['blocks' => ['ghost']]]]]], 'blocks' => []], "unknown block 'ghost'"],
    'reserved media'  => [['types' => ['media' => ['kind' => 'singleton', 'fields' => []]], 'blocks' => []], "'media' is a built-in type"],
    'bad field type'  => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['a' => ['type' => 'html']]]], 'blocks' => []], "unknown field type 'html'"],
    'slug declared'   => [['types' => ['page' => ['kind' => 'page', 'fields' => ['slug' => ['type' => 'string']]]], 'blocks' => []], "'slug' is added automatically"],
    'bad write role'  => [['types' => ['s' => ['kind' => 'singleton', 'write_role' => 'admin', 'fields' => []]], 'blocks' => []], "unknown write_role 'admin'"],
]; }
```

- [ ] **Step 2: Run** — `./t --filter SchemaRegistryTest` → FAIL, class not found.
- [ ] **Step 3: Implement** `Kind`, `TypeDef`, `SchemaRegistry` per the translation rules.
- [ ] **Step 4: Run** — `./t --filter SchemaRegistryTest` → PASS.
- [ ] **Step 5: Commit** — `git add -A && git commit -m "Add schema registry"`

---

### Task 3: Content validator

**Files:**
- Create: `app/src/Schema/{ContentValidator,FieldError}.php`
- Test: `tests/Unit/Schema/ContentValidatorTest.php`

**Interfaces — Consumes:** `SchemaRegistry`, `TypeDef`, `Render\Links::sanitizeHref` is **not** available yet: URL fields are checked here with the rule in Global Constraints through a private method; Task 7 extracts it into `Links` and this class is changed to call it.
**Produces:**
```php
final readonly class FieldError { public function __construct(public string $path, public string $message) {} }  // path like "/blocks/2/title"
final class ContentValidator { public function __construct(SchemaRegistry $schema) {}
    /** @param callable(string $mediaId): bool $mediaExists
        @return list<FieldError> empty when valid */
    public function validate(string $type, array $data, callable $mediaExists): array; }
```
Uses `Opis\JsonSchema\Validator` for the structural pass (collect **all** errors, not only the first: set max errors to 50 and flatten the error tree to leaf errors), then checks every `mediaPaths` value with `$mediaExists` (message `media 'm_…' does not exist`), and every field with `format: url|path` against the allowed schemes. For a failed `oneOf` on a block, report a single error `unknown block type 'x'; allowed: hero, text` when `type` is missing or unknown, otherwise the errors of the matching block only.

- [ ] **Step 1: Write the failing tests** (schema = Task 2's demo plus `'cta' => ['fields' => ['label' => ['type'=>'string'], 'href' => ['type'=>'string','format'=>'url']], 'required' => ['label','href']]`)

```php
private function v(array $data, array $media = []): array { return array_map(fn(FieldError $e) => "$e->path: $e->message",
    (new ContentValidator($this->registry))->validate('page', $data, fn(string $id) => in_array($id, $media, true))); }
private function page(array $blocks): array { return ['slug' => 'a', 'title' => 'T', 'description' => 'D', 'blocks' => $blocks]; }
public function test_valid_page_has_no_errors(): void { self::assertSame([], $this->v($this->page([['type' => 'hero', 'title' => 'Hi', 'image' => 'm_0123456789ab']]), ['m_0123456789ab'])); }
public function test_reports_every_problem_with_paths(): void { $e = $this->v(['slug' => 'a', 'blocks' => [['type' => 'hero']], 'extra' => 1]);
    self::assertContains('/title: is required', $e); self::assertContains('/description: is required', $e);
    self::assertContains('/blocks/0/title: is required', $e); self::assertContains('/extra: is not allowed', $e); }
public function test_unknown_block_type_is_one_clear_error(): void {
    self::assertSame(["/blocks/0: unknown block type 'video'; allowed: hero, text, cta"], $this->v($this->page([['type' => 'video']]))); }
public function test_missing_media_is_reported(): void {
    self::assertSame(["/blocks/0/image: media 'm_0123456789ab' does not exist"], $this->v($this->page([['type' => 'hero', 'title' => 'x', 'image' => 'm_0123456789ab']]))); }
public function test_max_length(): void { self::assertContains('/description: must be at most 160 characters', $this->v(['slug'=>'a','title'=>'T','description'=>str_repeat('x',161),'blocks'=>[]])); }
#[DataProvider('hrefs')] public function test_url_fields(string $href, bool $ok): void {
    $e = $this->v($this->page([['type' => 'cta', 'label' => 'Go', 'href' => $href]])); self::assertSame($ok, $e === [], implode('|', $e)); }
public static function hrefs(): array { return [['https://a.example/x', true], ['/about/', true], ['mailto:a@b.cz', true], ['tel:+420123', true],
    ['javascript:alert(1)', false], ['JaVaScRiPt:alert(1)', false], ['//evil.example', false], ['data:text/html,x', false], [" javascript:alert(1)", false], ['about', false]]; }
public function test_wrong_type_message(): void { self::assertContains('/title: must be a string', $this->v(['slug'=>'a','title'=>5,'description'=>'D','blocks'=>[]])); }
```

- [ ] **Step 2: Run** — `./t --filter ContentValidatorTest` → FAIL.
- [ ] **Step 3: Implement.** Map opis keywords to the fixed messages used in the tests: `required` → `is required` (path = parent + `/` + missing name), `additionalProperties` → `is not allowed`, `type` → `must be a/an <type>`, `maxLength` → `must be at most N characters`, `minItems`/`maxItems` → `must have at least/at most N items`, `enum`/`const` → `must be one of: …`, `pattern` → `has an invalid format`; anything else → opis's own message.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** — `"Add content validator"`.

---

### Task 4: Files, locks, entry versions, manifests, audit log

**Files:**
- Create: `app/src/Store/{JsonFile,WriteLock,PublishLock,EntryStore,EntryVersion,VersionMeta,Manifest,ManifestStore,AuditLog}.php`
- Test: `tests/Integration/Store/{JsonFileTest,EntryStoreTest,ManifestStoreTest,AuditLogTest,LockTest}.php`, helper script `tests/Support/append_version.php`

**Interfaces — Consumes:** `Paths`, `Ids`, `Actor`, `Clock`, `Busy`.
**Produces:**
```php
final class JsonFile { public static function read(string $path): ?array;        // null when missing; throws \RuntimeException on invalid JSON
    public static function writeAtomic(string $path, array $data): void; }        // mkdir -p, write "{path}.tmp.{random}", fsync, rename
final class WriteLock { public function __construct(Paths $p) {}
    /** @template T @param callable(): T $fn @return T */ public function run(callable $fn): mixed; }   // blocking flock on {locks}/write.lock; re-entrant within a process
final class PublishLock { public function __construct(Paths $p) {} public function run(callable $fn): mixed; }  // non-blocking; throws Busy('Another publish is running')
final readonly class VersionMeta { public function __construct(public string $by, public string $byName, public string $at, public string $client, public ?string $note = null) {}
    public static function from(Actor $a, Clock $c, ?string $note = null): self; }
final readonly class EntryVersion { public function __construct(public string $type, public string $id, public int $version, public array $data, public VersionMeta $meta) {} }
final class EntryStore { public function __construct(Paths $p) {}
    public function append(string $type, string $id, array $data, VersionMeta $meta): int;   // caller holds WriteLock; uses fopen 'x' so an existing file is never overwritten
    public function get(string $type, string $id, int $version): ?EntryVersion;
    /** @return list<int> ascending */ public function versions(string $type, string $id): array; }
final class Manifest {   // mutable only before it is saved as a release
    public string $id = 'draft'; public int $revision = 0;
    /** @var array<string,int> "type/id" => version */ public array $entries = [];
    /** @var array<string,string> old path => new path */ public array $redirects = [];
    public ?string $note = null, $by = null, $byName = null, $at = null, $status = null, $codeHash = null;   // status: rendering|ready|failed (releases only)
    public function toArray(): array; public static function fromArray(array $a): self;
    public function version(string $type, string $id): ?int; public static function key(string $type, string $id): string; }
final class ManifestStore { public function __construct(Paths $p) {}
    public function draft(): Manifest; public function saveDraft(Manifest $m): void;   // saveDraft does NOT bump revision; DraftService does
    public function release(string $id): ?Manifest; public function saveRelease(Manifest $m): void;
    /** @return list<Manifest> ascending by number */ public function releases(): array;
    public function nextReleaseId(): string;                 // caller holds WriteLock
    public function currentId(): ?string; public function setCurrentId(string $id): void; }
final class AuditLog { public function __construct(Paths $p, Clock $c) {}
    public function append(?Actor $actor, string $action, array $details = []): void;   // one JSON line, FILE_APPEND|LOCK_EX, file audit-{year}.log
    /** @return list<array{at:string,userId:?string,userName:?string,role:?string,client:?string,action:string,details:array}> newest first */
    public function read(int $limit = 50, ?string $userId = null, ?string $action = null): array; }
```
Version files hold `{"data": …, "meta": {"by","byName","at","client","note"}}`. All ids are passed through `Ids` inside `EntryStore`/`ManifestStore` before touching the filesystem.

- [ ] **Step 1: Write the failing tests**

```php
// JsonFileTest
public function test_round_trip_and_missing(): void { $f = $this->site->paths->data.'/a/b/c.json'; self::assertNull(JsonFile::read($f));
    JsonFile::writeAtomic($f, ['a' => 'ž', 'u' => 'https://x/y']); self::assertSame(['a' => 'ž', 'u' => 'https://x/y'], JsonFile::read($f));
    self::assertStringContainsString('ž', file_get_contents($f)); self::assertStringContainsString('https://x/y', file_get_contents($f)); self::assertSame([], glob(dirname($f).'/*.tmp.*')); }
public function test_failed_write_leaves_old_file_intact(): void { $f = $this->site->paths->data.'/x.json'; JsonFile::writeAtomic($f, ['v' => 1]);
    try { JsonFile::writeAtomic($f, ['bad' => NAN]); self::fail(); } catch (\Throwable) {} self::assertSame(['v' => 1], JsonFile::read($f)); }
// EntryStoreTest
public function test_append_assigns_increasing_versions_and_never_overwrites(): void { $s = new EntryStore($this->site->paths); $m = $this->meta();
    self::assertSame(1, $s->append('page', 'home', ['a' => 1], $m)); self::assertSame(2, $s->append('page', 'home', ['a' => 2], $m));
    self::assertSame(['a' => 1], $s->get('page', 'home', 1)->data); self::assertSame([1, 2], $s->versions('page', 'home')); self::assertNull($s->get('page', 'home', 3)); }
public function test_rejects_unsafe_ids(): void { $this->expectException(InvalidId::class); (new EntryStore($this->site->paths))->append('page', '../../x', [], $this->meta()); }
public function test_two_processes_get_distinct_versions(): void {   // Review Focus 1
    $cmd = fn(int $i) => ['php', __DIR__.'/../../Support/append_version.php', $this->site->paths->app, $this->site->paths->data, $this->site->paths->public, (string) $i];
    $procs = array_map(fn($i) => proc_open($cmd($i), [], $pipes), range(1, 8)); foreach ($procs as $p) { while (proc_get_status($p)['running']) usleep(1000); }
    $s = new EntryStore($this->site->paths); self::assertSame(range(1, 80), $s->versions('page', 'home'));
    $seen = []; foreach (range(1, 80) as $v) { $seen[] = $s->get('page', 'home', $v)->data['n']; } self::assertCount(80, array_unique($seen)); }
// append_version.php: 10 times: (new WriteLock($paths))->run(fn() => $store->append('page','home',['n' => "$argv[4]-$i"], $meta));
// ManifestStoreTest
public function test_draft_defaults_and_persists(): void { $s = new ManifestStore($this->site->paths); self::assertSame(0, $s->draft()->revision); self::assertSame([], $s->draft()->entries);
    $d = $s->draft(); $d->entries['page/home'] = 2; $d->redirects['old'] = 'new'; $d->revision = 5; $s->saveDraft($d);
    self::assertSame(2, $s->draft()->version('page', 'home')); self::assertSame(5, $s->draft()->revision); self::assertSame(['old' => 'new'], $s->draft()->redirects); }
public function test_empty_maps_serialise_as_objects(): void { (new ManifestStore($this->site->paths))->saveDraft(new Manifest());
    self::assertStringContainsString('"entries": {}', file_get_contents($this->site->paths->releases().'/draft.json')); }
public function test_release_ids_and_current(): void { $s = new ManifestStore($this->site->paths); self::assertSame('r_0001', $s->nextReleaseId()); self::assertNull($s->currentId());
    $m = new Manifest(); $m->id = 'r_0001'; $m->status = 'ready'; $s->saveRelease($m); self::assertSame('r_0002', $s->nextReleaseId());
    $s->setCurrentId('r_0001'); self::assertSame('r_0001', $s->currentId()); self::assertCount(1, $s->releases()); }
// LockTest
public function test_publish_lock_is_exclusive(): void { $l = new PublishLock($this->site->paths);
    $l->run(function () { $this->expectException(Busy::class); (new PublishLock($this->site->paths))->run(fn() => null); }); }
public function test_write_lock_is_reentrant(): void { $l = new WriteLock($this->site->paths); self::assertSame(3, $l->run(fn() => $l->run(fn() => 3))); }
// AuditLogTest
public function test_appends_and_reads_newest_first_with_filters(): void { $log = new AuditLog($this->site->paths, new FixedClock('2026-12-03T10:00:00Z'));
    $log->append(Actors::editor('ed'), 'entry.save', ['key' => 'page/home', 'version' => 2]); $log->append(Actors::publisher('pub'), 'release.publish', ['release' => 'r_0002']); $log->append(null, 'signin.denied', []);
    self::assertSame('signin.denied', $log->read()[0]['action']); self::assertCount(1, $log->read(50, Actors::editor('ed')->id)); self::assertCount(1, $log->read(50, null, 'release.publish'));
    self::assertFileExists($this->site->paths->data.'/audit-2026.log'); }
```

- [ ] **Step 2: Run** — `./t --testsuite Integration` → FAIL.
- [ ] **Step 3: Implement.** JSON is written with `JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`; empty `entries`/`redirects` are cast to objects on write.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** — `"Add file store, locks, manifests and audit log"`.

---

### Task 5: Draft service

**Files:**
- Create: `app/src/Draft/{DraftService,Redirects,EntrySummary,DraftChanges,Change}.php`
- Modify: `app/src/Store/Manifest.php` (add `changedAt`, see below)
- Test: `tests/Integration/Draft/DraftServiceTest.php`, `tests/Unit/Draft/RedirectsTest.php`, helper `tests/Support/save_entry.php`

**Interfaces — Consumes:** Tasks 1–4.
**Produces:**
```php
final readonly class Change { public function __construct(public string $key, public string $kind /* added|modified|removed */, public ?string $byName, public ?string $at) {} }
final readonly class DraftChanges { public function __construct(public int $revision, /** @var list<Change> */ public array $changes) {} }
final readonly class EntrySummary { public function __construct(public string $key, public string $type, public string $id, public int $version, public bool $changed, public string $lastByName, public ?string $slug) {} }
final class Redirects { /** @param array<string,string> $map @param list<string> $liveSlugs @return array<string,string> */
    public static function afterSlugChange(array $map, string $old, string $new, array $liveSlugs): array;
    public static function afterDelete(array $map, array $liveSlugs): array; }   // only prunes; a deleted page gets no redirect
final class DraftService { public function __construct(SchemaRegistry $schema, ContentValidator $validator, EntryStore $entries, ManifestStore $manifests, WriteLock $lock, AuditLog $audit, Clock $clock) {}
    public function get(string $type, string $id, ?int $version = null): EntryVersion;               // NotFound
    public function save(Actor $a, string $type, string $id, array $data, ?int $baseVersion, ?string $note = null): int;  // returns new version
    public function delete(Actor $a, string $type, string $id, int $baseVersion): void;
    public function restore(Actor $a, string $type, string $id, int $version): int;
    /** @return list<EntryVersion> newest first */ public function history(string $type, string $id): array;
    /** @return list<EntrySummary> */ public function list(?string $type = null): array;
    public function changes(?int $sinceRevision = null): DraftChanges;                              // vs live release; $sinceRevision filters to changes made after it
    public function mediaExists(string $mediaId): bool; }
```
Rules for `save` (all inside `WriteLock`, in this order): `Forbidden` unless `$a->role->allows($typeDef->writeRole)`; `Ids::entryId`; singleton types accept only id = type name (`NotFound` otherwise); media type → `Forbidden(Role::Publisher)` always (media entries are written by Plan 4's service through `EntryStore` directly); existing entry in draft requires `$baseVersion ===` draft version else `Conflict` (with the current version's author and time); new entry requires `$baseVersion === null` else `Conflict`; validate → `ValidationFailed`; page kinds: `Ids::slug`, `SlugTaken` if another page-kind entry in the draft has the slug; append version; update manifest entry; if the slug changed from the draft's previous version apply `Redirects::afterSlugChange`; `revision++`; `saveDraft`; audit `entry.save`. `delete`: role check, version check, remove key, `Redirects::afterDelete`, `revision++`, audit `entry.delete`; singletons cannot be deleted (`Forbidden`). `restore`: loads the old version's data and calls the same path as `save` with the current draft version as base (entry absent from draft → base null).
Redirect paths are stored without leading slash, `""` for home. `afterSlugChange` : add `old → new`; retarget existing redirects pointing at `old` to `new`; drop entries where source equals target; drop entries whose source is in `$liveSlugs`.
`changes()`: compare draft entries with the current release's entries (no current release → everything `added`); `byName`/`at` from the draft version's meta (for `removed`: null). The revision at which each key last changed is tracked in `draft.json` as `changedAt: {key: revision}` (add this field to `Manifest`, serialised only for the draft) so `sinceRevision` can filter.

- [ ] **Step 1: Write the failing tests**

```php
// RedirectsTest
public function test_adds_flattens_and_prunes(): void {
    $m = Redirects::afterSlugChange([], 'a', 'b', ['b']);            self::assertSame(['a' => 'b'], $m);
    $m = Redirects::afterSlugChange($m, 'b', 'c', ['c']);            self::assertSame(['a' => 'c', 'b' => 'c'], $m);
    $m = Redirects::afterSlugChange($m, 'c', 'a', ['a']);            self::assertSame(['b' => 'a', 'c' => 'a'], $m);   // 'a' is live again: its redirect is dropped, no loop
    self::assertSame([], Redirects::afterSlugChange([], 'x', 'x', ['x'])); }
// DraftServiceTest  (fixture schema: Task 3's; $this->svc built on TempSite; helper page(slug) returns valid data)
public function test_create_then_update_with_base_version(): void { $ed = Actors::editor();
    self::assertSame(1, $this->svc->save($ed, 'page', 'home', $this->page(''), null)); self::assertSame(2, $this->svc->save($ed, 'page', 'home', $this->page(''), 1));
    self::assertSame(2, $this->svc->get('page', 'home')->version); self::assertSame(2, $this->manifests->draft()->revision); }
public function test_stale_base_version_conflicts_and_writes_nothing(): void { $this->svc->save(Actors::editor('ann'), 'page', 'home', $this->page(''), null); $this->svc->save(Actors::editor('ann'), 'page', 'home', $this->page(''), 1);
    try { $this->svc->save(Actors::editor('bob'), 'page', 'home', $this->page(''), 1); self::fail(); }
    catch (Conflict $e) { self::assertSame(2, $e->currentVersion); self::assertSame('ann', $e->by); } self::assertSame([1, 2], $this->entries->versions('page', 'home')); }
public function test_create_with_base_version_or_update_without_conflicts(): void { /* save(new, base 1) → Conflict; save(existing, base null) → Conflict */ }
public function test_invalid_data_is_rejected_with_field_errors(): void { try { $this->svc->save(Actors::editor(), 'page', 'x', ['slug' => 'x'], null); self::fail(); }
    catch (ValidationFailed $e) { self::assertNotEmpty($e->errors); } self::assertSame([], $this->entries->versions('page', 'x')); self::assertSame(0, $this->manifests->draft()->revision); }
public function test_slug_must_be_unique_and_not_reserved(): void { $this->svc->save(Actors::editor(), 'page', 'a', $this->page('about'), null);
    try { $this->svc->save(Actors::editor(), 'page', 'b', $this->page('about'), null); self::fail(); } catch (SlugTaken $e) { self::assertSame('page/a', $e->byEntry); }
    $this->expectException(InvalidId::class); $this->svc->save(Actors::editor(), 'page', 'c', $this->page('media/x'), null); }
public function test_write_role_is_enforced(): void { $this->expectException(Forbidden::class); $this->svc->save(Actors::editor(), 'guidelines', 'guidelines', ['text' => 'x'], null); }
public function test_publisher_may_write_publisher_types(): void { self::assertSame(1, $this->svc->save(Actors::publisher(), 'guidelines', 'guidelines', ['text' => 'x'], null)); }
public function test_singleton_id_must_equal_type(): void { $this->expectException(NotFound::class); $this->svc->save(Actors::publisher(), 'guidelines', 'other', ['text' => 'x'], null); }
public function test_media_entries_cannot_be_saved_here(): void { $this->expectException(Forbidden::class); $this->svc->save(Actors::publisher(), 'media', 'm_0123456789ab', [], null); }
public function test_slug_change_records_redirect(): void { $ed = Actors::editor(); $this->svc->save($ed, 'page', 'a', $this->page('old'), null); $this->svc->save($ed, 'page', 'a', $this->page('new'), 1);
    self::assertSame(['old' => 'new'], $this->manifests->draft()->redirects); }
public function test_delete_and_restore(): void { $ed = Actors::editor(); $this->svc->save($ed, 'page', 'a', $this->page('a'), null); $this->svc->delete($ed, 'page', 'a', 1);
    self::assertNull($this->manifests->draft()->version('page', 'a')); self::assertSame(2, $this->svc->restore($ed, 'page', 'a', 1)); self::assertSame('a', $this->svc->get('page', 'a')->data['slug']); }
public function test_get_unknown_throws_not_found(): void { $this->expectException(NotFound::class); $this->svc->get('page', 'nope'); }
public function test_changes_since_revision(): void { $ed = Actors::editor('ann'); $this->svc->save($ed, 'page', 'a', $this->page('a'), null); $rev = $this->svc->changes()->revision; $this->svc->save($ed, 'page', 'b', $this->page('b'), null);
    self::assertCount(2, $this->svc->changes()->changes); $since = $this->svc->changes($rev)->changes; self::assertCount(1, $since); self::assertSame('page/b', $since[0]->key); self::assertSame('added', $since[0]->kind); self::assertSame('ann', $since[0]->byName); }
public function test_concurrent_saves_to_one_entry_conflict(): void {   // Review Focus 1
    $this->svc->save(Actors::editor(), 'page', 'a', $this->page('a'), null);
    /* start 6 processes of tests/Support/save_entry.php, each calling save(…, 'page','a', data, baseVersion: 1) and printing "ok" or "conflict" */
    self::assertSame(1, $okCount); self::assertSame(5, $conflictCount); self::assertSame([1, 2], $this->entries->versions('page', 'a')); }
public function test_every_write_is_audited(): void { $this->svc->save(Actors::editor('ann'), 'page', 'a', $this->page('a'), null); $row = $this->audit->read(1)[0];
    self::assertSame('entry.save', $row['action']); self::assertSame('page/a', $row['details']['key']); self::assertSame(1, $row['details']['version']); self::assertSame('ann', $row['userName']); }
```

- [ ] **Step 2: Run** — `./t --filter 'DraftServiceTest|RedirectsTest'` → FAIL.
- [ ] **Step 3: Implement** per the rules above.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** — `"Add draft service with optimistic concurrency, roles and redirects"`.

---

### Task 6: Entry patcher

**Files:**
- Create: `app/src/Draft/EntryPatcher.php`; modify `app/src/Draft/DraftService.php` (add `patch`)
- Test: `tests/Unit/Draft/EntryPatcherTest.php`, add to `tests/Integration/Draft/DraftServiceTest.php`

**Interfaces — Produces:**
```php
final class EntryPatcher { /** @param list<array> $ops @throws ValidationFailed (path "/ops/N", message) for a malformed or inapplicable op */
    public static function apply(array $data, array $ops): array; }
// DraftService
public function patch(Actor $a, string $type, string $id, array $ops, int $baseVersion, ?string $note = null): int;   // get → EntryPatcher::apply → save(base = $baseVersion)
```
Ops (applied in order to a copy; any failure aborts the whole patch):
| op | fields | effect |
|---|---|---|
| `set` | `path`, `value` | Set the value at a JSON pointer (`/title`, `/blocks/0/title`). Parent must exist; the last segment may be a new object key; array indexes must exist. |
| `unset` | `path` | Remove an object key. |
| `insert_block` | `index`, `block`, `field`=`blocks` | Insert at index (`index` = length appends). |
| `replace_block` | `index`, `block`, `field` | |
| `remove_block` | `index`, `field` | |
| `move_block` | `from`, `to`, `field` | `to` is the index in the list after removal. |

- [ ] **Step 1: Write the failing tests**

```php
private array $d = ['title' => 'T', 'blocks' => [['type' => 'a'], ['type' => 'b'], ['type' => 'c']]];
public function test_set_field_and_nested(): void { $r = EntryPatcher::apply($this->d, [['op' => 'set', 'path' => '/title', 'value' => 'X'], ['op' => 'set', 'path' => '/blocks/1/title', 'value' => 'Y']]);
    self::assertSame('X', $r['title']); self::assertSame('Y', $r['blocks'][1]['title']); self::assertSame('T', $this->d['title']); }
public function test_block_ops(): void { $t = fn(array $ops) => array_column(EntryPatcher::apply($this->d, $ops)['blocks'], 'type');
    self::assertSame(['a', 'x', 'b', 'c'], $t([['op' => 'insert_block', 'index' => 1, 'block' => ['type' => 'x']]]));
    self::assertSame(['a', 'b', 'c', 'x'], $t([['op' => 'insert_block', 'index' => 3, 'block' => ['type' => 'x']]]));
    self::assertSame(['a', 'x', 'c'],      $t([['op' => 'replace_block', 'index' => 1, 'block' => ['type' => 'x']]]));
    self::assertSame(['a', 'c'],           $t([['op' => 'remove_block', 'index' => 1]]));
    self::assertSame(['b', 'c', 'a'],      $t([['op' => 'move_block', 'from' => 0, 'to' => 2]]));
    self::assertSame(['c', 'a'],           $t([['op' => 'remove_block', 'index' => 1], ['op' => 'move_block', 'from' => 1, 'to' => 0]])); }
public function test_result_keeps_blocks_a_list(): void { self::assertTrue(array_is_list(EntryPatcher::apply($this->d, [['op' => 'remove_block', 'index' => 0]])['blocks'])); }
#[DataProvider('bad')] public function test_bad_ops_fail_with_op_index(array $ops, string $path): void {
    try { EntryPatcher::apply($this->d, $ops); self::fail(); } catch (ValidationFailed $e) { self::assertSame($path, $e->errors[0]->path); } }
public static function bad(): array { return [
    [[['op' => 'nope']], '/ops/0'], [[['op' => 'set', 'path' => 'title', 'value' => 1]], '/ops/0'], [[['op' => 'set', 'path' => '/blocks/9/title', 'value' => 1]], '/ops/0'],
    [[['op' => 'set', 'path' => '/a/b', 'value' => 1]], '/ops/0'], [[['op' => 'remove_block', 'index' => 3]], '/ops/0'], [[['op' => 'insert_block', 'index' => 4, 'block' => []]], '/ops/0'],
    [[['op' => 'set', 'path' => '/title', 'value' => 'ok'], ['op' => 'move_block', 'from' => 0, 'to' => 5]], '/ops/1'], [[['op' => 'remove_block', 'index' => 0, 'field' => 'title']], '/ops/0'], [[], '/ops'] ]; }
// DraftServiceTest
public function test_patch_saves_validated_new_version(): void { $ed = Actors::editor(); $this->svc->save($ed, 'page', 'a', $this->page('a'), null);
    self::assertSame(2, $this->svc->patch($ed, 'page', 'a', [['op' => 'set', 'path' => '/title', 'value' => 'New']], 1)); self::assertSame('New', $this->svc->get('page', 'a')->data['title']);
    $this->expectException(ValidationFailed::class); $this->svc->patch($ed, 'page', 'a', [['op' => 'set', 'path' => '/title', 'value' => 5]], 2); }
public function test_patch_with_stale_base_conflicts(): void { /* save v1, save v2, patch(base 1) → Conflict */ }
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** — `"Add entry patching"`.

---

### Task 7: Link and Markdown sanitising

**Files:**
- Create: `app/src/Render/{Links,Markdown}.php`; modify `app/src/Schema/ContentValidator.php` to call `Links::isAllowed`
- Test: `tests/Unit/Render/{LinksTest,MarkdownTest}.php`

**Interfaces — Produces:**
```php
final class Links { public static function isAllowed(string $href): bool;          // rule from Global Constraints; no control chars or whitespace anywhere; max 2000 chars
    public static function withPrefix(string $href, string $prefix): string; }     // site-relative '/x' → '{prefix}/x' ('' prefix = unchanged); others unchanged
final class Markdown { public function __construct(string $linkPrefix = '') {} public function toHtml(string $markdown): string; }
```
`Markdown` uses `League\CommonMark\Environment\Environment` with **only** `CommonMarkCoreExtension` and config `html_input: escape`, `allow_unsafe_links: false`, `max_nesting_level: 20`, `max_delimiters_per_line: 200`. An event listener on `DocumentParsedEvent` walks the tree and: replaces every `Image` node with a text node of its alt text; replaces every `Link` whose URL fails `Links::isAllowed` with its plain text children; applies `withPrefix` to allowed links; demotes `Heading` level 1 to 2 and levels 4–6 to 3; replaces `HtmlBlock`/`HtmlInline` nodes with escaped text; replaces fenced/indented code blocks and block quotes with paragraphs of their text. External (`http`/`https`) links get `rel="noopener noreferrer"`.

- [ ] **Step 1: Write the failing tests**

```php
// LinksTest: the Task 3 `hrefs` provider moved here against Links::isAllowed, plus:
public function test_rejects_control_characters(): void { foreach (["java\tscript:alert(1)", "https://a.example/\n", "/a b", "\x00/x"] as $h) self::assertFalse(Links::isAllowed($h), json_encode($h)); }
public function test_prefix_only_touches_site_relative(): void { self::assertSame('/_preview/about/', Links::withPrefix('/about/', '/_preview'));
    self::assertSame('https://x.example/', Links::withPrefix('https://x.example/', '/_preview')); self::assertSame('/about/', Links::withPrefix('/about/', '')); }
// MarkdownTest
private function h(string $md, string $p = ''): string { return trim((new Markdown($p))->toHtml($md)); }
public function test_basic_formatting(): void { self::assertSame('<p>Hello <strong>bold</strong> and <em>it</em></p>', $this->h('Hello **bold** and *it*'));
    self::assertStringContainsString('<h2>Title</h2>', $this->h('## Title')); self::assertStringContainsString('<li>one</li>', $this->h("- one\n- two")); self::assertStringContainsString('<ol>', $this->h("1. one\n2. two")); }
public function test_headings_are_clamped(): void { self::assertStringContainsString('<h2>A</h2>', $this->h('# A')); self::assertStringContainsString('<h3>B</h3>', $this->h('##### B')); }
public function test_raw_html_is_escaped(): void { $o = $this->h("<script>alert(1)</script>\n\nHi <img src=x onerror=alert(1)>");
    self::assertStringNotContainsString('<script', $o); self::assertStringNotContainsString('<img', $o); self::assertStringContainsString('&lt;script&gt;', $o); }
public function test_unsafe_links_become_text(): void { $o = $this->h('[click](javascript:alert(1)) [d](data:text/html,x) [ok](https://a.example)');
    self::assertStringNotContainsString('javascript:', $o); self::assertStringNotContainsString('data:', $o); self::assertStringContainsString('click', $o);
    self::assertStringContainsString('<a href="https://a.example" rel="noopener noreferrer">ok</a>', $o); }
public function test_images_become_alt_text(): void { $o = $this->h('![a cat](https://a.example/c.png)'); self::assertStringNotContainsString('<img', $o); self::assertStringContainsString('a cat', $o); }
public function test_internal_links_get_prefix(): void { self::assertStringContainsString('<a href="/_preview/about/">x</a>', $this->h('[x](/about/)', '/_preview')); }
public function test_twig_syntax_is_plain_text(): void { self::assertStringContainsString('{{ 7*7 }}', $this->h('{{ 7*7 }} {% include "x" %}')); }
public function test_deep_nesting_does_not_hang(): void { $t = microtime(true); $this->h(str_repeat('> ', 5000).'x'); self::assertLessThan(2.0, microtime(true) - $t); }
public function test_autolinks_and_reference_links_are_checked(): void { self::assertStringNotContainsString('href="javascript', $this->h("<javascript:alert(1)>\n\n[a][1]\n\n[1]: javascript:alert(1)")); }
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement**, and switch `ContentValidator` to `Links::isAllowed` (its tests must still pass). **Step 4: Run** `./t` — all PASS.
- [ ] **Step 5: Commit** — `"Add link and Markdown sanitising"`.

---

### Task 8: Rendering with Twig

**Files:**
- Create: `app/src/Render/{ContentSnapshot,Route,RouteProvider,PageRoutes,FixedRoutes,TwigFactory,Renderer,RenderMode,RenderReport,CodeHash}.php`
- Create: `tests/fixtures/site/templates/{layout,page,404}.html.twig`, `blocks/{hero,text,cta}.html.twig` (minimal, unstyled)
- Test: `tests/Integration/Render/RendererTest.php`, `tests/Unit/Render/CodeHashTest.php`

**Interfaces — Consumes:** Tasks 1–7.
**Produces:**
```php
enum RenderMode { case Live; case Preview; public function prefix(): string; }   // '' and '/_preview'
final readonly class RenderReport { public function __construct(public int $pages, /** @var list<string> */ public array $files) {} }
final class ContentSnapshot {    // everything a release points to, loaded and validated once
    public static function load(Manifest $m, EntryStore $e, SchemaRegistry $s, ContentValidator $v): self;   // throws ContentInvalid(byEntry) listing every invalid entry
    /** @return list<array{type:string,id:string,data:array}> sorted by slug */ public function pages(): array;
    public function singleton(string $type): ?array; public function media(string $id): ?array; /** @return array<string,string> */ public function redirects(): array;
    public function hasPath(string $slug): bool; public string $releaseId; }
final readonly class Route { public function __construct(public string $file /* 'about/index.html' */, public \Closure $render /* (): string */) {} }
interface RouteProvider { /** @return iterable<Route> */ public function routes(ContentSnapshot $c, \Twig\Environment $twig, RenderMode $mode, string $baseUrl): iterable; }
final class PageRoutes implements RouteProvider {}    // one Route per page: '{slug}/index.html' ('index.html' for home), template = TypeDef::$template
final class FixedRoutes implements RouteProvider {}   // '404.html', 'sitemap.xml', 'robots.txt', '.htaccess' (Live only for the last three)
final class TwigFactory { public function __construct(Paths $p) {} public function create(ContentSnapshot $c, RenderMode $mode): \Twig\Environment; }
final class Renderer { /** @param list<RouteProvider> $providers */ public function __construct(SchemaRegistry $s, ContentValidator $v, EntryStore $e, TwigFactory $t, array $providers, string $baseUrl) {}
    public function render(Manifest $m, string $outDir, RenderMode $mode): RenderReport; }   // throws ContentInvalid, RenderFailed
final class CodeHash { public static function current(Paths $p): string; }   // sha256 over sorted relative paths + contents of schema.php and templates/**
```
**Twig environment:** `autoescape: 'html'`, `strict_variables: true`, cache `{data}/cache/twig`, `auto_reload: true`. Loader root `app/templates`. No `include`/`source` of files outside it (default `FilesystemLoader` behaviour; do not add other paths). Registered:
- filter `markdown` (`is_safe: ['html']`) → `Markdown($mode->prefix())->toHtml`.
- function `url(path)` → `Links::withPrefix`; returns `#` when `Links::isAllowed` fails.
- function `media(id)` → `{url, alt, width, height, variants: {w: url}}` or `null`; URLs are `/media/{file}` (never prefixed).
- globals `settings` (the `settings` singleton or `{}`), `preview` (bool), `release` (id).
- test `current(path)` for menu highlighting is **not** included (YAGNI).
Page template context: `page` (entry data), `blocks` (list; each block rendered by `{% include 'blocks/' ~ block.type ~ '.html.twig' with {block: block} only %}`; the block type is schema-validated so the name is safe).
**Renderer.render:** load snapshot; empty `$outDir` contents (create if missing; refuse a path not under `Paths::$public.'/releases'` or `Paths::preview()` with `\LogicException`); render every route to a string first; then **check** each HTML file: every `href`/`src` that is site-relative must resolve to a page path, a redirect source, or `/media/<existing media file path from the snapshot>`; collect all problems as `"<file>: broken link <href>"` and throw `RenderFailed` (nothing written) if any; otherwise write files. Twig errors are caught and rethrown as `RenderFailed(["<file>: <message>"])`.
**FixedRoutes:** `sitemap.xml` lists `{baseUrl}/{slug}/` for every page; `robots.txt` = `User-agent: *\nAllow: /\nSitemap: {baseUrl}/sitemap.xml`; `.htaccess` = `ErrorDocument 404 /404.html` plus one `RedirectMatch 301 ^/{quoted old}/?$ /{new}/` per redirect (home target → `/`). Preview pages get `<meta name="robots" content="noindex">` and a visible bar from `layout.html.twig` when `preview` is true.

- [ ] **Step 1: Write the failing tests**

```php
// RendererTest: setUp saves settings (siteName, menu) and pages home ('') + about via DraftService on a TempSite, then $m = draft manifest with id 'r_0001'.
public function test_renders_pages_and_fixed_files(): void { $r = $this->renderer->render($m, $out = $this->site->paths->rendered('r_0001'), RenderMode::Live);
    self::assertSame(2, $r->pages); foreach (['index.html', 'about/index.html', '404.html', 'sitemap.xml', 'robots.txt', '.htaccess'] as $f) self::assertFileExists("$out/$f");
    self::assertStringContainsString('<loc>https://example.com/about/</loc>', file_get_contents("$out/sitemap.xml")); self::assertStringNotContainsString('noindex', file_get_contents("$out/index.html")); }
public function test_preview_prefixes_links_and_marks_noindex(): void { $this->renderer->render($m, $out = $this->site->paths->preview(), RenderMode::Preview); $h = file_get_contents("$out/index.html");
    self::assertStringContainsString('href="/_preview/about/"', $h); self::assertStringContainsString('noindex', $h); self::assertFileDoesNotExist("$out/sitemap.xml"); self::assertFileDoesNotExist("$out/.htaccess"); }
public function test_hostile_content_is_inert(): void {   // Review Focus 2
    /* home: title '<script>alert(1)</script>', hero title '{{ 7*7 }}{% include "layout.html.twig" %}', text body "<img src=x onerror=alert(1)> [x](javascript:alert(1))",
       settings.siteName '"><svg onload=alert(1)>', menu item label '<b>x</b>' href '/about/' */
    $h = file_get_contents($this->renderLive().'/index.html');
    foreach (['<script>alert', '<svg', 'onerror=alert(1)>', 'javascript:', '<b>x</b>'] as $bad) self::assertStringNotContainsString($bad, $h);
    self::assertStringContainsString('{{ 7*7 }}', $h); self::assertStringNotContainsString('49', $h); self::assertStringContainsString('&lt;script&gt;', $h); }
public function test_broken_internal_link_fails_and_writes_nothing(): void { /* cta href '/nope/' */
    try { $this->renderLive(); self::fail(); } catch (RenderFailed $e) { self::assertSame(['index.html: broken link /nope/'], $e->problems); } self::assertFileDoesNotExist($this->site->paths->rendered('r_0001').'/index.html'); }
public function test_link_to_redirect_source_and_media_are_accepted(): void { /* manifest redirect old→about, cta href '/old/'; a media entry + hero image */ self::assertSame(2, $this->renderLive(returnReport: true)->pages); }
public function test_invalid_content_lists_every_entry(): void { /* write version files directly via EntryStore with data missing 'title' for two pages, point manifest at them */
    try { $this->renderLive(); self::fail(); } catch (ContentInvalid $e) { self::assertSame(['page/about', 'page/home'], array_keys($e->byEntry)); } }
public function test_template_error_becomes_render_failed(): void { $this->site->writeTemplate('blocks/hero.html.twig', '{{ block.missing_field }}');
    try { $this->renderLive(); self::fail(); } catch (RenderFailed $e) { self::assertStringStartsWith('index.html: ', $e->problems[0]); } }
public function test_redirects_written_to_htaccess(): void { /* manifest redirects ['old' => 'about', 'x/y' => ''] */ $ht = file_get_contents($this->renderLive().'/.htaccess');
    self::assertStringContainsString('RedirectMatch 301 ^/old/?$ /about/', $ht); self::assertStringContainsString('RedirectMatch 301 ^/x/y/?$ /', $ht); self::assertStringContainsString('ErrorDocument 404 /404.html', $ht); }
public function test_refuses_output_outside_site_folders(): void { $this->expectException(\LogicException::class); $this->renderer->render($m, sys_get_temp_dir().'/elsewhere', RenderMode::Live); }
public function test_rerender_into_same_folder_removes_stale_files(): void { /* render, delete page about from manifest, render again */ self::assertFileDoesNotExist("$out/about/index.html"); }
// CodeHashTest
public function test_changes_when_template_or_schema_changes(): void { $a = CodeHash::current($p); self::assertSame($a, CodeHash::current($p));
    $this->site->writeTemplate('blocks/text.html.twig', 'changed'); $b = CodeHash::current($p); self::assertNotSame($a, $b); $this->site->writeSchema([...]); self::assertNotSame($b, CodeHash::current($p)); }
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** — `"Add Twig rendering with link checking"`.

---

### Task 9: Live switch and retention

**Files:**
- Create: `app/src/Release/{LiveSwitch,Retention}.php`
- Test: `tests/Integration/Release/{LiveSwitchTest,RetentionTest}.php`

**Interfaces — Produces:**
```php
final class LiveSwitch { public function __construct(Paths $p, ManifestStore $m, ?\Closure $symlink = null /* (string $target, string $link): bool, default \symlink(...) */) {}
    public function point(string $releaseId): void;   // setCurrentId, then update the pointer; throws NotFound if the rendered folder is missing
    public function mode(): string;                   // 'symlink' | 'htaccess'
    public function liveId(): ?string;                // what the pointer currently serves (readlink, or parsed from the .htaccess)
    public function repair(): bool; }                 // make the pointer match currentId(); true if it changed anything
final class Retention { public function __construct(Paths $p, ManifestStore $m) {}
    /** @return list<string> ids whose rendered folders were removed */ public function prune(int $keep): array; }
```
Symlink mode: `symlink($releaseId, "{public}/releases/current.tmp.{random}")` (relative target) then `rename` over `{public}/releases/current`. If the injected `$symlink` returns false or throws, switch to htaccess mode: write `{public}/releases/.htaccess` atomically (temp + rename) containing `RewriteEngine On` and `RewriteRule ^current/(.*)$ {releaseId}/$1 [L]`, remove any `current` symlink, and remember the mode in `{data}/live-mode`. `Retention::prune` keeps the `$keep` highest-numbered `ready` releases **and always the current one**, deletes other `r_*` directories under `{public}/releases` (never follows symlinks, never touches `current` or `.htaccess`).

- [ ] **Step 1: Write the failing tests**

```php
public function test_points_symlink_and_records_current(): void { $this->fakeRendered('r_0001'); $this->fakeRendered('r_0002'); $sw = new LiveSwitch($p, $ms); $sw->point('r_0001'); $sw->point('r_0002');
    self::assertSame('r_0002', readlink($p->public.'/releases/current')); self::assertSame('r_0002', $ms->currentId()); self::assertSame('symlink', $sw->mode()); self::assertSame('r_0002', $sw->liveId());
    self::assertSame([], glob($p->public.'/releases/current.tmp.*')); }
public function test_refuses_missing_folder(): void { $this->expectException(NotFound::class); (new LiveSwitch($p, $ms))->point('r_0009'); }
public function test_falls_back_to_htaccess_when_symlink_fails(): void {   // Review Focus 5
    $this->fakeRendered('r_0001'); $this->fakeRendered('r_0002'); $sw = new LiveSwitch($p, $ms, fn() => false); $sw->point('r_0001'); $sw->point('r_0002');
    self::assertSame('htaccess', $sw->mode()); self::assertStringContainsString('RewriteRule ^current/(.*)$ r_0002/$1 [L]', file_get_contents($p->public.'/releases/.htaccess'));
    self::assertSame('r_0002', $sw->liveId()); self::assertFalse(is_link($p->public.'/releases/current')); self::assertSame('htaccess', (new LiveSwitch($p, $ms))->mode()); }
public function test_repair_restores_pointer(): void { $this->fakeRendered('r_0001'); $this->fakeRendered('r_0002'); $sw = new LiveSwitch($p, $ms); $sw->point('r_0002');
    unlink($p->public.'/releases/current'); symlink('r_0001', $p->public.'/releases/current'); self::assertTrue($sw->repair()); self::assertSame('r_0002', $sw->liveId()); self::assertFalse($sw->repair()); }
// RetentionTest: 5 ready releases rendered, current = r_0002
public function test_keeps_newest_and_current(): void { self::assertSame(['r_0001', 'r_0003'], (new Retention($p, $ms))->prune(2));
    foreach (['r_0002', 'r_0004', 'r_0005'] as $id) self::assertDirectoryExists($p->rendered($id)); self::assertNotNull($ms->release('r_0001')); }
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** — `"Add live release switch with fallback and retention"`.

---

### Task 10: Release service (publish, rollback, rerender) and preview

**Files:**
- Create: `app/src/Release/{ReleaseService,PreviewService,PreviewResult}.php`
- Test: `tests/Integration/Release/{ReleaseServiceTest,PreviewServiceTest}.php`

**Interfaces — Consumes:** Tasks 4, 5, 8, 9.
**Produces:**
```php
final class ReleaseService { public function __construct(Paths $p, ManifestStore $m, DraftService $d, Renderer $r, LiveSwitch $sw, Retention $ret, WriteLock $wl, PublishLock $pl, AuditLog $audit, Clock $clock, int $retention) {}
    public function publish(Actor $a, string $note, int $draftRevision): Manifest;                 // Forbidden, StaleDraft, ContentInvalid, RenderFailed, Busy
    public function rollback(Actor $a, string $releaseId, bool $discardDraft = false): Manifest;   // Forbidden, NotFound, NotRollbackable, DraftHasChanges, ContentInvalid, RenderFailed, Busy
    public function rerender(Actor $a): Manifest;                                                  // Forbidden, NotFound (no live release), ContentInvalid, RenderFailed, Busy
    /** @return list<Manifest> newest first */ public function list(): array;
    /** @return list<Change> */ public function diff(string $fromId, string $toId): array;         // NotFound
    public function codeChanged(): bool;                                                           // current CodeHash != live release's
    public function sweepStale(): int; }                                                           // marks 'rendering' releases older than 10 min as failed, removes their folders
final readonly class PreviewResult { public function __construct(public int $revision, public int $pages) {} }
final class PreviewService { public function __construct(Paths $p, ManifestStore $m, Renderer $r, WriteLock $wl) {} public function render(): PreviewResult; }   // ContentInvalid, RenderFailed
```
**publish** (role `Publisher`; whole body inside `PublishLock`): `sweepStale()`; inside `WriteLock`: draft revision must equal `$draftRevision` else `StaleDraft(current, $draft->changes($draftRevision)->changes)`; copy draft to a release manifest (`id = nextReleaseId()`, `revision`, `entries`, `redirects`, `note`, `by`, `byName`, `at`, `status = 'rendering'`, `codeHash = CodeHash::current`), `saveRelease`. Outside the write lock: `Renderer::render(…, rendered(id), Live)`. On any exception: set `status = 'failed'`, delete the folder, audit `release.failed`, rethrow. On success: `status = 'ready'`, `LiveSwitch::point(id)`, `Retention::prune($retention)`, audit `release.publish`. Note is required: empty/whitespace → `ValidationFailed([FieldError('/note', 'is required')])`.
**rollback:** target must exist (`NotFound`) with `status === 'ready'` (`NotRollbackable`); if `DraftService::changes()` is non-empty and `!$discardDraft` → `DraftHasChanges`; if the rendered folder is missing, re-render it in place from its manifest with the current code (`ContentInvalid`/`RenderFailed` propagate and nothing changes); `LiveSwitch::point`; inside `WriteLock` replace the draft's `entries` and `redirects` with the release's and `revision++`; audit `release.rollback` with `discardedDraft: bool`.
**rerender:** takes the live release's `entries`/`redirects`, creates a **new** release with note `Re-render after code change` through the same render-then-switch path as publish (failure → `failed`, live unchanged). The draft is untouched.
**PreviewService::render:** inside `WriteLock` read the draft (copy), then render to `Paths::preview()` in `Preview` mode with a manifest id of `draft`; returns the revision that was rendered.

- [ ] **Step 1: Write the failing tests**

```php
// setUp: TempSite with fixture schema/templates; settings + home + about saved by an editor; $rev = fn() => $this->draft->changes()->revision
public function test_publish_renders_switches_and_records(): void { $m = $this->rel->publish(Actors::publisher('pat'), 'First', $rev());
    self::assertSame('r_0001', $m->id); self::assertSame('ready', $m->status); self::assertSame('pat', $m->byName); self::assertSame('r_0001', $this->switch->liveId());
    self::assertFileExists($this->site->paths->rendered('r_0001').'/about/index.html'); self::assertSame([], $this->draft->changes()->changes); self::assertSame('release.publish', $this->audit->read(1)[0]['action']); }
public function test_editor_cannot_publish_rollback_or_rerender(): void { foreach ([fn() => $this->rel->publish(Actors::editor(), 'x', $rev()), fn() => $this->rel->rollback(Actors::editor(), 'r_0001'), fn() => $this->rel->rerender(Actors::editor())] as $f) {
    try { $f(); self::fail(); } catch (Forbidden $e) { self::assertSame(Role::Publisher, $e->required); } } self::assertSame([], $this->manifests->releases()); }
public function test_stale_revision_refuses_and_lists_what_changed(): void { $seen = $rev(); $this->draft->save(Actors::editor('eve'), 'page', 'new', $this->page('new'), null);
    try { $this->rel->publish(Actors::publisher(), 'x', $seen); self::fail(); } catch (StaleDraft $e) { self::assertSame('page/new', $e->changesSince[0]->key); self::assertSame('eve', $e->changesSince[0]->byName); } self::assertSame([], $this->manifests->releases()); }
public function test_note_is_required(): void { $this->expectException(ValidationFailed::class); $this->rel->publish(Actors::publisher(), '  ', $rev()); }
public function test_failed_render_keeps_previous_live(): void {   // Review Focus 3
    $this->rel->publish(Actors::publisher(), 'one', $rev()); $this->draft->patch(Actors::editor(), 'page', 'home', [['op' => 'insert_block', 'index' => 0, 'block' => ['type' => 'cta', 'label' => 'x', 'href' => '/missing/']]], $this->draft->get('page', 'home')->version);
    try { $this->rel->publish(Actors::publisher(), 'two', $rev()); self::fail(); } catch (RenderFailed) {}
    self::assertSame('r_0001', $this->switch->liveId()); self::assertSame('failed', $this->manifests->release('r_0002')->status); self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0002'));
    /* fix the link, publish again */ self::assertSame('r_0003', $this->rel->publish(Actors::publisher(), 'three', $rev())->id); }
public function test_stale_rendering_release_is_marked_failed(): void {   // Review Focus 3
    $this->rel->publish(Actors::publisher(), 'one', $rev()); /* hand-write r_0002 manifest with status 'rendering', at = now, plus a half-rendered folder */
    self::assertSame(0, $this->rel->sweepStale()); $this->clock->advance('PT11M'); self::assertSame(1, $this->rel->sweepStale());
    self::assertSame('failed', $this->manifests->release('r_0002')->status); self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0002')); self::assertSame('r_0001', $this->switch->liveId()); }
public function test_overlapping_publish_is_refused(): void { (new PublishLock($this->site->paths))->run(function () use ($rev) { $this->expectException(Busy::class); $this->rel->publish(Actors::publisher(), 'x', $rev()); }); }
public function test_rollback_switches_and_resets_draft(): void { /* publish r_0001; change home title; publish r_0002 */ $m = $this->rel->rollback(Actors::publisher(), 'r_0001');
    self::assertSame('r_0001', $this->switch->liveId()); self::assertSame($m->entries, $this->manifests->draft()->entries); self::assertSame([], $this->draft->changes()->changes); self::assertCount(2, $this->manifests->releases()); }
public function test_rollback_refuses_with_unpublished_changes_until_confirmed(): void { /* publish r_0001, publish r_0002, then editor 'eve' saves page 'wip' */
    try { $this->rel->rollback(Actors::publisher(), 'r_0001'); self::fail(); } catch (DraftHasChanges $e) { self::assertSame('page/wip', $e->changes[0]->key); self::assertSame('eve', $e->changes[0]->byName); }
    self::assertSame('r_0002', $this->switch->liveId()); $this->rel->rollback(Actors::publisher(), 'r_0001', discardDraft: true); self::assertSame('r_0001', $this->switch->liveId());
    self::assertNull($this->manifests->draft()->version('page', 'wip')); self::assertSame([1], $this->entries->versions('page', 'wip')); }
public function test_rollback_to_failed_or_unknown_release(): void { /* r_0002 failed */ try { $this->rel->rollback(Actors::publisher(), 'r_0002'); self::fail(); } catch (NotRollbackable $e) { self::assertSame('failed', $e->status); }
    $this->expectException(NotFound::class); $this->rel->rollback(Actors::publisher(), 'r_0099'); }
public function test_rollback_to_pruned_release_rerenders_with_current_code(): void { /* retention 1; publish twice so r_0001's folder is pruned; change text block template to add 'NEWTPL' */
    $this->rel->rollback(Actors::publisher(), 'r_0001'); self::assertStringContainsString('NEWTPL', file_get_contents($this->site->paths->rendered('r_0001').'/index.html')); }
public function test_rollback_to_pruned_release_refuses_when_invalid(): void {   // Review Focus 4
    /* retention 1; publish twice; rewrite schema so 'title' has maxLength 1 */ try { $this->rel->rollback(Actors::publisher(), 'r_0001'); self::fail(); } catch (ContentInvalid $e) { self::assertArrayHasKey('page/home', $e->byEntry); } self::assertSame('r_0002', $this->switch->liveId()); }
public function test_rerender_creates_new_release_from_live_content_not_draft(): void { /* publish r_0001; editor saves page 'wip'; change template to add 'NEWTPL' */ self::assertTrue($this->rel->codeChanged());
    $m = $this->rel->rerender(Actors::publisher()); self::assertSame('r_0002', $m->id); self::assertSame('Re-render after code change', $m->note); self::assertStringContainsString('NEWTPL', file_get_contents($this->site->paths->rendered('r_0002').'/index.html'));
    self::assertFileDoesNotExist($this->site->paths->rendered('r_0002').'/wip/index.html'); self::assertNotNull($this->manifests->draft()->version('page', 'wip')); self::assertFalse($this->rel->codeChanged()); }
public function test_rerender_refuses_when_content_fails_schema(): void {   // Review Focus 4
    /* publish r_0001; remove block 'cta' from schema while home uses it */ try { $this->rel->rerender(Actors::publisher()); self::fail(); } catch (ContentInvalid) {} self::assertSame('r_0001', $this->switch->liveId()); self::assertSame('failed', $this->manifests->release('r_0002')->status); }
public function test_diff_between_releases(): void { /* r_0001; modify home, add 'new', delete about; r_0002 */ $kinds = []; foreach ($this->rel->diff('r_0001', 'r_0002') as $c) $kinds[$c->key] = $c->kind;
    self::assertSame(['page/about' => 'removed', 'page/home' => 'modified', 'page/new' => 'added'], $kinds); }
public function test_retention_prunes_after_publish(): void { /* retention 2; publish 3 times */ self::assertDirectoryDoesNotExist($this->site->paths->rendered('r_0001')); self::assertDirectoryExists($this->site->paths->rendered('r_0003')); }
// PreviewServiceTest
public function test_renders_draft_and_returns_revision_without_touching_live(): void { $this->rel->publish(Actors::publisher(), 'one', $rev()); $this->draft->save(Actors::editor(), 'page', 'wip', $this->page('wip'), null);
    $r = $this->preview->render(); self::assertSame($rev(), $r->revision); self::assertSame(3, $r->pages); self::assertFileExists($this->site->paths->preview().'/wip/index.html');
    self::assertFileDoesNotExist($this->site->paths->rendered('r_0001').'/wip/index.html'); self::assertCount(1, $this->manifests->releases()); }
public function test_preview_of_broken_draft_reports_problems(): void { /* cta → '/missing/' */ $this->expectException(RenderFailed::class); $this->preview->render(); }
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement** per the rules above. **Step 4: Run** `./t` — all PASS.
- [ ] **Step 5: Commit** — `"Add publish, rollback, rerender and preview"`.

---

### Task 11: Demo schema, demo theme, installer, application wiring, CLI

**Files:**
- Create: `app/schema.php`, `app/templates/{layout,page,404}.html.twig`, `app/templates/blocks/{hero,text,gallery,cta,columns}.html.twig`
- Create: `app/src/Install/{Installer,SeedContent}.php`, `app/src/App.php`, `app/bin/cms`
- Test: `tests/Integration/Install/InstallerTest.php`, `tests/Integration/ShippedThemeTest.php`, `tests/Integration/CliTest.php`

**Interfaces — Produces:**
```php
final class App { public static function boot(Paths $p, Config $c, ?Clock $clock = null): self;
    public readonly SchemaRegistry $schema; public readonly DraftService $draft; public readonly ReleaseService $releases; public readonly PreviewService $preview;
    public readonly ManifestStore $manifests; public readonly EntryStore $entries; public readonly AuditLog $audit; public readonly LiveSwitch $live; public readonly Installer $installer; }
final class Installer { public function isInstalled(): bool;                 // {data}/installed exists
    public function install(): Manifest; }                                    // throws \LogicException('Already installed') if marker or any release exists
final class SeedContent { /** @return list<array{type:string,id:string,data:array}> */ public static function entries(): array; }
```
**Shipped schema (`app/schema.php`):** types `page` (kind page; `title` ≤120, `description` ≤160, `blocks` of all five blocks; all required), `settings` (singleton; `siteName` ≤80, `menu` array ≤12 of `{label ≤40, href format path|url}`, `footer` markdown; all required), `guidelines` (singleton, `write_role: publisher`; `text` markdown). Blocks: `hero` (`title` ≤120 req, `subtitle` ≤240, `image` media), `text` (`body` markdown req), `gallery` (`images` array of media, 1–24, req), `cta` (`label` ≤60 req, `href` url req), `columns` (`columns` array of `{heading ≤80, body markdown req}`, 2–3, req).
**Theme:** semantic, responsive, no JavaScript, no external requests, one inline `<style>` in `layout.html.twig`; `{{ … }}` escaped everywhere; `|markdown|raw` is the only `raw`. `gallery`/`hero` use `media(id)` and skip a missing image silently (media arrives in Plan 4).
**Installer.install:** creates `data/` subfolders, saves `SeedContent::entries()` through `DraftService::save` as a system actor (`id: 'system'`, `name: 'Setup'`, `role: Publisher`, `client: 'installer'`): settings, guidelines (short default writing guidance), `page/home` (slug `""`: hero, text, cta → `/about/`), `page/about` (text, columns); then `ReleaseService::publish(system, 'Initial content', revision)`; writes `{data}/installed` with the timestamp.
**CLI `app/bin/cms`** (`#!/usr/bin/env php`; loads `app/vendor/autoload.php`; `Paths` from the script location with env overrides `CHATCMS_DATA`, `CHATCMS_PUBLIC`; config from `app/config.php`): `init` → install, prints `Installed. Live release: r_0001`; `render` → `rerender` as the system actor, prints the new release id; `status` → prints live release id, pointer mode, draft revision, number of unpublished changes, and whether code changed. Any `DomainError` prints `Error: <message>` plus its payload lines to stderr and exits 1; unknown command prints usage and exits 2.

- [ ] **Step 1: Write the failing tests**

```php
// InstallerTest (TempSite::create() with the SHIPPED app/schema.php and app/templates copied in: add TempSite::createFromShipped())
public function test_install_publishes_seed_site(): void { $m = $this->app->installer->install(); self::assertSame('r_0001', $m->id); self::assertTrue($this->app->installer->isInstalled());
    $out = $this->site->paths->rendered('r_0001'); self::assertFileExists("$out/index.html"); self::assertFileExists("$out/about/index.html"); self::assertSame('r_0001', $this->app->live->liveId());
    self::assertNotNull($this->app->manifests->draft()->version('guidelines', 'guidelines')); self::assertSame([], $this->app->draft->changes()->changes); }
public function test_install_twice_is_refused_and_changes_nothing(): void { $this->app->installer->install(); try { $this->app->installer->install(); self::fail(); } catch (\LogicException) {} self::assertCount(1, $this->app->manifests->releases()); }
public function test_install_refuses_when_releases_exist_without_marker(): void { $this->app->installer->install(); unlink($this->site->paths->data.'/installed'); $this->expectException(\LogicException::class); $this->app->installer->install(); }
// ShippedThemeTest
public function test_every_block_type_renders_and_escapes(): void { /* install; save a page using all five blocks with '<i>x</i>' in every string field and '**b**' in every markdown field; publish */
    $h = file_get_contents(...); self::assertStringNotContainsString('<i>x</i>', $h); self::assertStringContainsString('&lt;i&gt;x&lt;/i&gt;', $h); self::assertStringContainsString('<strong>b</strong>', $h); }
public function test_shipped_templates_use_raw_only_after_markdown(): void { foreach (glob templates recursively as $f) { preg_match_all('/\{\{[^}]*\|\s*raw[^}]*\}\}/', file_get_contents($f), $m);
    foreach ($m[0] as $expr) self::assertMatchesRegularExpression('/\|\s*markdown\s*\|\s*raw\s*\}\}$/', $expr, $f); } }
public function test_shipped_schema_loads(): void { self::assertSame(['hero', 'text', 'gallery', 'cta', 'columns'], SchemaRegistry::fromFile('app/schema.php')->blockTypes()); }
public function test_layout_has_no_external_requests_or_scripts(): void { $h = /* rendered home */; self::assertStringNotContainsString('<script', $h); self::assertDoesNotMatchRegularExpression('#(src|href)="https?://#', $h); }
// CliTest (runs `php app/bin/cms …` with CHATCMS_DATA/CHATCMS_PUBLIC pointing into a temp dir and a temp app/config.php)
public function test_init_then_status_then_render(): void { [$code, $out] = $this->cms('init'); self::assertSame(0, $code); self::assertStringContainsString('Live release: r_0001', $out);
    [, $out] = $this->cms('status'); self::assertStringContainsString('r_0001', $out); self::assertStringContainsString('symlink', $out); [$code, $out] = $this->cms('render'); self::assertSame(0, $code); self::assertStringContainsString('r_0002', $out); }
public function test_errors_exit_non_zero(): void { $this->cms('init'); [$code, , $err] = $this->cms('init'); self::assertSame(1, $code); self::assertStringContainsString('Already installed', $err); self::assertSame(2, $this->cms('nope')[0]); }
```

- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** `./t` — all PASS.
- [ ] **Step 5: See it work**

```bash
cp app/config.example.php app/config.php     # set base_url to http://localhost:8080
docker compose run --rm dev php app/bin/cms init
docker compose run --rm -p 8080:8080 dev php -S 0.0.0.0:8080 -t public_html/releases/current
```
Expected: http://localhost:8080/ shows the seeded home page, `/about/` the about page. Stop the server afterwards. (This static check is only for this plan; the real web setup with `.htaccess` comes in Plans 2 and 5.)

- [ ] **Step 6: Commit** — `"Add demo schema and theme, installer and CLI"`.

---

## Self-review notes

- **Spec coverage in this plan:** §5 layout (data/public parts), §6 content model, §7 storage and concurrency, §8 except the HTTP preview gate (Plan 3), §12 rendering and extension points (generic `type/id` keys, `Kind`, `RouteProvider` per type), §13 libraries used here, parts of §15 (CLI `init`/`render`, retention, stale-release sweep, audit log). `changedAt` in the draft and the system actor are plan-level additions needed by §8's `draft_revision` check and by setup.
- **Deferred to later plans, on purpose:** all HTTP endpoints and `.htaccess` at the web root (2, 5), MCP tools (2), OAuth and sessions (3), media upload/processing and the real `media` entries (4), `allow_setup` gating, health check, export, clean-up scheduling, audit-log read tool (5).
