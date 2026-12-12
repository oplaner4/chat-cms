# S3 media, part 2: S3 storage in `server` mode Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a site keep all media in an S3-compatible bucket that only the web server reaches: uploads go through
PHP into the bucket, PHP streams `/media/…` and `/_files/…` from it, an optional CDN address (`public_url`) fronts the
site, and an existing site can be moved with `cms media push`.

**Architecture:** A `Bucket` interface (our own, six calls) hides AsyncAws S3; `S3Store` implements part 1's
`MediaStore` on it and knows the key layout and object headers. `BothStores` joins the local and the S3 store while a
site is being moved. `BucketResponder` relays a visitor's range and conditional headers to one GetObject. `MediaUrl`
becomes an object carrying the public base, which the renderer, the library, the CSP and the release manifest share.

**Tech Stack:** PHP 8.3+, `async-aws/s3` ^3.5 on `symfony/http-client` ^7.4, PHPUnit 12, RustFS in a container for
`scripts/test-s3`. Tests: `scripts/test`, `scripts/test-http`, `scripts/test-s3` (new).

**Spec:** `docs/superpowers/specs/2026-12-12-s3-media-storage-design.md` (Build order, step 2). Read its sections
"Config", "Bucket layout", "Storage seam", "Serving", "URLs and rendering", "Moving an existing site", "Purge and
sweep", "Backups and restore", "Health" and "S3 client" (with the spike findings).

## Global Constraints

- A site without `media.storage` behaves exactly as today and makes no S3 request. A site with `storage` and
  `driver: local` makes S3 requests only in purge, sweep removal, `cms media push` and `site_health`.
- `access` accepts only `server` in this part; `direct` and `private_bucket` are refused with a message that they
  come later. Nothing of `direct` mode is built: no signed links, no `incoming/`, no S3 reader for content checks.
- The access key and the secret key never appear in a message, a log line, an exception or a test's output.
- AsyncAws and Symfony HttpClient classes are named only in `app/src/Media/S3/AsyncAwsBucket.php` (and its tests).
- Objects are written with the headers of the spec's "Bucket layout": `Cache-Control: public, max-age=31536000,
  immutable`; public media with the catalogue `Content-Type` and `Content-Disposition: attachment` except inline
  images; listed downloads as `application/octet-stream` with `attachment; filename="<name>"`.
- Keys: `<prefix>media/<id>/<file>` and `<prefix>files/<id>/<name>`.
- Every existing test keeps passing; where a signature changes, the test is adapted, not dropped.
- Commit messages follow `.claude/skills/commit-messages`; end each with the attribution line the session gives.
- `scripts/lint` before each commit (it fails at cyclomatic complexity 20).
- Tests that need a real S3 server live in `tests/S3/` and skip unless `CHATCMS_S3_ENDPOINT` is set
  (`scripts/test-s3` sets it). Everything else uses `tests/Support/FakeBucket.php`.

## Review Focus

1. **The bucket stops answering in the middle of an upload** (after the ticket is claimed): no entry, no object left
   for that id, staging removed, the attempt given back with reason `storage_error`, and the answer names the S3
   code, never the keys (Tasks 3, 4).
2. **A visitor asks for a media path that is not in the bucket, or is not a media path at all** (`/media/x`,
   `/media/m_…/../…`, an encoded slash, a dot file, an id that exists only locally): 404, and for a malformed path no
   S3 request is made; S3 being down gives 502, never a PHP error page (Task 5).
3. **A resumed download with an outdated validator** (`Range` with an `If-Range` that no longer matches): the whole
   file with 200, not 412 and not a wrong slice (Task 5).
4. **Things in the bucket that are not media** (a `.probe-…` object, keys of another site under another prefix, a key
   under `media/` whose folder is not a media id): never listed as media, never swept, never purged (Task 3).
5. **A site in the middle of a move** (`driver: s3`, some ids still only on local disk): their pages keep working, a
   re-upload of the same file is still a duplicate, purge removes both copies, and `--remove-local` never deletes a
   file whose object is missing or has another size (Tasks 4, 8).

---

## File Structure

| File | Responsibility |
|---|---|
| `app/src/Media/S3/StorageConfig.php` (new) | the validated `media.storage` section |
| `app/src/Config.php` | parses `media.storage`; `mediaBase()`, `siteCspOrigins()` |
| `app/src/Media/S3/Bucket.php`, `ObjectInfo.php`, `Fetched.php`, `StorageError.php` (new) | our S3 seam and its values |
| `app/src/Media/S3/AsyncAwsBucket.php` (new) | `Bucket` on AsyncAws; the only file naming the library |
| `tests/Support/FakeBucket.php` (new) | in-memory `Bucket` for tests |
| `app/src/Media/S3/S3Store.php` (new) | `MediaStore` on a `Bucket`: keys, headers, listing |
| `app/src/Media/BothStores.php` (new) | local and S3 together while a site is moved |
| `app/src/Media/MediaStore.php`, `LocalStore.php` | `put` gains a progress callback; `sweepEvery()` |
| `app/src/Media/MediaLibrary.php` | store work outside the write lock; storage errors; `MediaUrl` |
| `app/src/Media/S3/BucketResponder.php`, `ChunkStream.php` (new) | one visitor request relayed to one GetObject |
| `app/src/Media/MediaController.php` (new) | `GET /media/<id>/<file>` |
| `app/src/Media/FileDownloadController.php` | falls back to the bucket |
| `app/src/Media/MediaUrl.php` | object with the public base; rewrites hand-written `/media/…` |
| `app/src/Render/*`, `app/src/Store/Manifest.php`, `app/src/Release/ReleaseService.php` | base in URLs, CSP, release manifest, rollback |
| `app/src/Ops/MediaPush.php` (new), `app/bin/cms` | `cms media push [--remove-local]` |
| `app/src/Ops/Export/SiteExporter.php`, `SiteRestorer.php` | backups without media; restore into the bucket |
| `app/src/Ops/Health/StorageChecks.php` (new), `HttpProbes.php`, `HealthCheck.php` | the new checks |
| `app/src/Ops/Cleanup.php` | the media sweep's own interval |
| `public_html/.htaccess`, `public_html/index.php` | the `/media/` fallback rule and route |
| `scripts/test-s3`, `docker/compose.s3.yaml`, `tests/S3/*` (new) | tests against RustFS |
| `docs/media.md`, `configuration.md`, `operating.md`, `reference.md`, `app/config.example.php` | docs |

---

### Task 1: The `media.storage` config section

**Files:**
- Create: `app/src/Media/S3/StorageConfig.php`
- Modify: `app/src/Config.php`
- Test: `tests/Unit/ConfigTest.php`

**Interfaces:**
- Produces:
  - `final readonly class StorageConfig { public function __construct(public string $driver, public string $endpoint, public string $region, public string $bucket, public string $accessKey, public string $secretKey, public ?string $publicUrl = null, public string $prefix = '', public bool $pathStyle = false) }`
    with `isS3(): bool` (`driver === 's3'`) and `static fromArray(array $raw, string $baseUrl): self` (throws
    `SchemaError`). `$accessKey` and `$secretKey` carry `#[\SensitiveParameter]` in the constructor.
  - `Config` gains a last constructor parameter `public ?StorageConfig $storage = null`; `Config::media` is unchanged
    (the `storage` key is taken out of the `media` array before `self::media()` sees it).
  - `Config::mediaBase(): string` — `publicUrl` when `storage` is S3 and has one, else `''`.
  - `Config::siteCspOrigins(): array` — `cspOrigins` plus the origin (`scheme://host[:port]`) of `mediaBase()`, no
    duplicates, config order first.
- Rules, each with its own `SchemaError` message starting `Config: media.storage.<key>`:
  - `storage` must be an array; an unknown key is refused by name (`private_bucket`: "comes with direct access, which
    is not available yet").
  - `driver`: `local` or `s3` (default `s3` when the section exists). `access`: only `server` (default); `direct` →
    "is not available yet; use 'server'".
  - `endpoint`: `https://host[:port]`, no path, query or user; `http://` only for `localhost` and `127.0.0.1`.
  - `region`: `[a-z0-9-]+`. `bucket`: 3–63 chars of `[a-z0-9.-]`, starting and ending with a letter or digit.
  - `access_key`, `secret_key`: non-empty strings. A wrong value's message names the key, never the value.
  - `public_url`: `https://host[:port][/path]`, lower-case host, no trailing slash, no query or fragment; its host must
    differ from `base_url`'s host.
  - `prefix`: `''` or one or more `[a-z0-9-]+/` segments. `path_style`: bool.

- [ ] **Step 1: Write the failing tests** in `ConfigTest` (config files written to a temp dir, as its other tests):
  - `test_no_storage_section` → `storage === null`, `mediaBase() === ''`, `siteCspOrigins() === cspOrigins`.
  - `test_full_storage_section` → every property; `driver` defaults to `s3`; `prefix` `''`; `pathStyle` false.
  - `test_driver_local_with_settings_is_allowed` → `isS3()` false and `mediaBase() === ''` even with `public_url`.
  - `test_media_base_and_csp_origin` → `public_url` `https://cdn.example.net/site-a` gives that base and adds
    `https://cdn.example.net` once to `siteCspOrigins()` (also when `csp_origins` already lists it).
  - One data provider `invalidStorage` → each rule above with a value that breaks it and the message it must contain;
    includes `access => 'direct'`, `private_bucket`, an unknown key `bukcet`, `endpoint` with a path, `http://` on a
    public host, `public_url` on `base_url`'s host, `public_url` with a trailing slash, `prefix => 'a'`.
  - `test_keys_never_in_messages` → `secret_key => ''` and `access_key => 123`: the message holds neither value, and
    a `SchemaError` from another storage key holds neither the given access key nor the secret.
- [ ] **Step 2: Run** `scripts/test --filter ConfigTest` → FAIL.
- [ ] **Step 3: Implement.** Update the `@param`/`@return` shapes of `$media` where they list its keys.
- [ ] **Step 4: Run** `scripts/test --filter ConfigTest`, then `scripts/test` → PASS.
- [ ] **Step 5: Commit** `feat(config): read the media storage section`.

---

### Task 2: The `Bucket` seam on AsyncAws, with a fake and a RustFS test run

**Files:**
- Create: `app/src/Media/S3/Bucket.php`, `ObjectInfo.php`, `Fetched.php`, `StorageError.php`, `AsyncAwsBucket.php`,
  `tests/Support/FakeBucket.php`, `tests/Support/BucketContract.php`, `tests/Unit/Media/S3/FakeBucketTest.php`,
  `tests/Unit/Media/S3/AsyncAwsBucketTest.php`, `tests/S3/AsyncAwsBucketTest.php`, `scripts/test-s3`,
  `docker/compose.s3.yaml`
- Modify: `composer.json`, `composer.lock`, `phpunit.xml`, `.github/workflows/ci.yml`

**Interfaces:**
- Consumes: `StorageConfig` (Task 1).
- Produces (namespace `ChatCms\Media\S3`):
  - `final readonly class ObjectInfo { __construct(public string $key, public int $size, public int $modified, public string $etag) }` (`$modified` unix time; `$etag` with its quotes).
  - `final readonly class Fetched { __construct(public int $status, public ?int $length = null, public ?string $contentRange = null, public ?string $etag = null, public ?int $modified = null, public iterable $chunks = []) }`
    — `$status` is one of 200, 206, 304, 404, 412, 416; `$chunks` yields the body's strings for 200 and 206.
  - `final class StorageError extends \RuntimeException { __construct(public readonly string $s3Code, string $message = '') }`
    — `$s3Code` is the S3 error code (`AccessDenied`, `NoSuchBucket`, …), `http_<status>` when the answer carries
    none, or `network`. The message is `"S3: $s3Code"`.
  - `interface Bucket {`
    `public function put(string $key, mixed $body, string $contentType, ?string $disposition = null, ?\Closure $onProgress = null): void;`
    (`$body`: a string or a readable, seekable stream resource; always sent with the cache header of Global
    Constraints; `$onProgress` is called with no arguments at most once every 30 seconds while bytes go out)
    `public function head(string $key): ?ObjectInfo;` (null when missing)
    `public function get(string $key, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched;`
    `public function list(string $prefix): iterable;` (`iterable<ObjectInfo>`, every key under the prefix, all pages)
    `public function delete(array $keys): void;` (missing keys are fine; in calls of at most 1000)
    `}` — every method throws `StorageError` for anything else (auth, missing bucket, network, 5xx).
  - `final class AsyncAwsBucket implements Bucket { __construct(StorageConfig $c, ?\Symfony\Contracts\HttpClient\HttpClientInterface $http = null, ?\Closure $clock = null) }`
    — client options `endpoint`, `region`, `accessKeyId`, `accessKeySecret`, `pathStyleEndpoint`; its own HTTP
    client is `HttpClient::create(['timeout' => 60, 'on_progress' => …])` (60 s without any bytes fails the
    request; no total time limit), and the progress hook calls the current put's `$onProgress`, paced by `$clock`
    (default `time(...)`).
  - `final class FakeBucket implements Bucket` (tests): objects in an array with content type and disposition readable
    through `public array $objects`; `public int $requests`; `public ?\Closure $failOn = null` (called with the
    method name and key; a returned `StorageError` is thrown) for failure tests; ranges, conditions and statuses
    behave as the contract below says.
- Library behaviour to map, as the spike found it: `NoSuchKeyException` on head → `null`, on get → status 404;
  `RedirectionException` 304 → status 304 with `etag` and `modified` from the exception's response headers;
  `ClientException` 412 → status 412; 416 → status 416; `NoSuchBucketException` and any other `HttpException` →
  `StorageError` with `getAwsCode()` or `http_<status>`; Symfony transport exceptions → `StorageError('network')`.

- [ ] **Step 1: Add the packages.** `composer require async-aws/s3:^3.5 symfony/http-client:^7.4` (the platform is
  pinned to PHP 8.3.0, so 7.4 is what resolves). Commit `composer.json` and `composer.lock` with the code below.
- [ ] **Step 2: Write `tests/Support/BucketContract.php`**, a trait with an abstract `bucket(): Bucket` and these
  tests, so the fake and the real client are held to the same behaviour (an object `k` of `0123456789`):
  - `test_put_head_get` → head gives size 10, a quoted etag equal to `'"' . md5(...) . '"'`, a recent `modified`;
    get gives 200, length 10, the body, the same etag.
  - `test_put_from_a_file_resource` → a 3 MB temp file as a resource arrives byte for byte.
  - `test_ranges` → `bytes=2-5` → 206, `2345`, `bytes 2-5/10`; `bytes=5-` → `56789`; `bytes=-3` → `789`;
    `bytes=2-99` → 206 `bytes 2-9/10`; `bytes=50-60` → 416.
  - `test_conditions` → `ifNoneMatch` with the etag → 304 with the etag and no chunks; `ifModifiedSince` tomorrow →
    304; yesterday → 200; `ifMatch` with the etag and a range → 206; `ifMatch` `"nope"` → 412.
  - `test_missing` → head `null`; get 404; `delete(['nope'])` does not throw.
  - `test_list_and_delete` → five keys under `p/` and one under `q/`: `list('p/')` yields exactly the five with
    sizes; after `delete` of three, two remain.
  - `test_awkward_keys` → `media/m_000000000001/a b+č (1).txt` round-trips through put, head, get, list and delete.
- [ ] **Step 3: Write** `FakeBucketTest` (uses the trait) and `tests/Unit/Media/S3/AsyncAwsBucketTest.php` with
  Symfony's `MockHttpClient`:
  - `test_client_options` → a request to a path-style config goes to `http://127.0.0.1:9000/<bucket>/k`; without
    path style to `https://<bucket>.<host>/k`.
  - `test_errors_are_mapped` (data provider) → a 403 XML body with `<Code>AccessDenied</Code>` → `StorageError`
    with `s3Code === 'AccessDenied'`; `SignatureDoesNotMatch`; a 404 `NoSuchBucket` on list; a 403 with an empty body
    on head → `http_403`; a 500 → `http_500` or the body's code; a `TransportException` → `network`.
  - `test_no_key_in_any_error` → for each of those, neither the access key nor the secret is in `getMessage()` or
    `(string) $e`.
  - `test_progress_is_paced` → a clock advancing 31 s per progress call → `$onProgress` on each; 1 s per call → never.
- [ ] **Step 4: Write `tests/S3/AsyncAwsBucketTest.php`** (uses the trait; skips unless `CHATCMS_S3_ENDPOINT`;
  reads `CHATCMS_S3_REGION`, `CHATCMS_S3_BUCKET`, `CHATCMS_S3_ACCESS_KEY`, `CHATCMS_S3_SECRET_KEY`,
  `CHATCMS_S3_PATH_STYLE`; every key under a random `t-<hex>/` prefix, deleted in `tearDown`), plus
  `test_large_put_reports_progress_and_bounded_memory` → a 200 MB sparse file: stored with that size, peak memory
  growing by less than 16 MB, the progress hook reached (clock advancing 31 s per call).
- [ ] **Step 5: Write `scripts/test-s3` and `docker/compose.s3.yaml`,** in the style of `scripts/test-http`: when
  `CHATCMS_S3_ENDPOINT` is already set, use it as it is (this is how the suite is run against another service, such
  as Cloudflare R2); otherwise start `rustfs/rustfs` (compose project `chatcms-s3`, port
  `127.0.0.1:${CHATCMS_S3_PORT:-19000}`, random access and secret keys made by the script), wait until it answers,
  create the bucket, export the variables, run `phpunit --testsuite S3` through `scripts/lib/dev-php.sh` with host
  networking, and always remove the container. Add the `S3` suite (`tests/S3`) to `phpunit.xml` and a `test-s3`
  job to `ci.yml` next to `test-http`.
- [ ] **Step 6: Run** `scripts/test --filter 'FakeBucket|AsyncAwsBucket'` → FAIL (classes missing).
- [ ] **Step 7: Implement** the five source files and `FakeBucket`.
- [ ] **Step 8: Run** `scripts/test`, `scripts/test-s3`, `scripts/lint` → PASS.
- [ ] **Step 9: Commit** `feat(media): talk to S3 through a bucket seam on AsyncAws`.

---

### Task 3: `S3Store`

**Files:**
- Create: `app/src/Media/S3/S3Store.php`, `tests/Integration/Media/S3StoreTest.php`, `tests/S3/S3StoreTest.php`
- Modify: `app/src/Media/MediaStore.php`, `app/src/Media/LocalStore.php`, `app/src/Media/MediaTypes.php`,
  `tests/Integration/Media/LocalStoreTest.php`
- Test: also `tests/Unit/Media/MediaTypesTest.php`

**Interfaces:**
- Consumes: `Bucket`, `FakeBucket` (Task 2); `MediaStore`, `MediaTier`, `LocalStoreTest`'s contract (part 1).
- Produces:
  - `MediaStore::put(string $id, MediaTier $tier, string $stagingDir, ?\Closure $onProgress = null): void` (the new
    last parameter; `LocalStore` ignores it) and `MediaStore::sweepEvery(): int` — the fewest seconds between two
    `stored()` listings for the sweep: `LocalStore` `0`, `S3Store` `86400`.
  - `MediaTypes::contentTypeOfFile(string $name): string` — by the file's extension from the catalogue, with
    `; charset=utf-8` for `csv` and `txt` (as `public_html/media/.htaccess`), `application/octet-stream` when
    unknown; and `MediaTypes::isInlineFile(string $name): bool` (the four inline image types, `jpeg` included).
  - `final class S3Store implements MediaStore { __construct(Bucket $bucket, string $prefix = '') }` plus, for
    serving, push, restore and health:
    `putFile(MediaTier $tier, string $id, string $name, string $path, ?\Closure $onProgress = null): void`,
    `sizeOf(MediaTier $tier, string $id, string $name): ?int`,
    `fetch(MediaTier $tier, string $id, string $name, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched`,
    `sizes(): array` (`array<string, int>`: `"<media|files>/<id>/<name>"` => size, from one listing of both tiers),
    `probe(): void` (put, head and delete of `<prefix>media/.probe-<16 hex>`; throws `StorageError`).
  - Behaviour: `put` writes one object per regular file of the staging folder (not recursive, dot files skipped) and,
    if one fails, deletes the ones written and rethrows; it leaves the staging folder to the caller. `exists` and
    `tierOf` list `<prefix>media/<id>/` and `<prefix>files/<id>/`. `remove` lists both, deletes, lists again and
    throws `\RuntimeException("Cannot remove the media objects of $id")` if anything remains. `stored()` lists both
    tiers once, keeps keys of the shape `<tier>/<media id>/<name>` (`Ids::isMediaId`), and gives each id the newest
    `modified` of its objects.

- [ ] **Step 1: Make `LocalStoreTest`'s contract reusable and extend it.** Its `store()` and `staged()` hooks stay;
  add `test_put_reports_nothing_for_local_and_sweeps_every_run` (`sweepEvery() === 0`) there. `S3StoreTest` extends
  it with a `FakeBucket`, overrides the tests that are about folders (a stray file at an id, links) with their S3
  form, and adds:
  - `test_objects_carry_their_headers` → a staged `original.jpg`, `800.webp` and (another id) `report.pdf`: content
    types `image/jpeg`, `image/webp`, `application/pdf`; disposition `null`, `null`, `attachment`; private tier
    `model.ifc` → `application/octet-stream`, `attachment; filename="model.ifc"`.
  - `test_keys_use_the_prefix` → prefix `site-a/` → `site-a/media/<id>/original.jpg`.
  - Review Focus 1: `test_a_failing_put_leaves_no_object` → `failOn` the third file: `StorageError` thrown, no
    object of that id left, staging folder intact.
  - Review Focus 4: `test_foreign_keys_are_not_media` → the bucket also holds `media/.probe-abc`,
    `media/notes/readme.txt`, `other-site/media/m_000000000009/x.jpg` and (with prefix `site-a/`) a key under
    `media/` outside the prefix: `stored()` lists none of them, `exists('m_000000000009')` is false, and
    `remove()` of a real id deletes only its own keys.
  - `test_stored_takes_the_newest_object_time`, `test_sweeps_once_a_day` (`sweepEvery() === 86400`),
    `test_sizes_lists_both_tiers`, `test_probe_leaves_nothing` (and throws the bucket's `StorageError`).
  - `MediaTypesTest`: `contentTypeOfFile` for one file of every catalogue type, `x.JPG`, `x.jpeg`, `x.m4v`,
    `x.unknown`; `isInlineFile`.
- [ ] **Step 2: Run** `scripts/test --filter 'S3StoreTest|LocalStoreTest|MediaTypesTest'` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: `tests/S3/S3StoreTest.php`** runs the same class against `AsyncAwsBucket` (skips without the
  endpoint; random prefix; no `failOn` tests).
- [ ] **Step 5: Run** `scripts/test`, `scripts/test-s3`, `scripts/lint` → PASS.
- [ ] **Step 6: Commit** `feat(media): store media in an S3 bucket`.

---

### Task 4: Choosing the store, and uploads into it

**Files:**
- Create: `app/src/Media/BothStores.php`, `tests/Integration/Media/BothStoresTest.php`,
  `tests/Integration/Media/S3UploadTest.php`
- Modify: `app/src/App.php`, `app/src/Media/MediaLibrary.php`, `app/src/Media/UploadController.php`,
  `app/src/Mcp/Tools/MediaTools.php`, `app/src/Ops/Cleanup.php`, `app/templates-system/upload.js`,
  `tests/Support/TempSite.php`
- Test: also `tests/Integration/Media/MediaLibraryTest.php`, `MediaLifecycleTest.php`,
  `tests/Integration/Ops/CleanupTest.php`, `tests/Integration/Media/UploadControllerTest.php`

**Interfaces:**
- Consumes: `S3Store`, `LocalStore`, `StorageConfig`, `StorageError`.
- Produces:
  - `final class BothStores implements MediaStore { __construct(MediaStore $main, MediaStore $other, bool $readOther) }`
    — `put`, `stored`, `sweepEvery` go to `$main`; `remove` goes to both (both are tried; the first failure is
    rethrown afterwards); `exists` and `tierOf` ask `$main`, then `$other` only when `$readOther`.
  - `App::boot` builds the store: no `storage` → `LocalStore`; `storage` with `driver: local` →
    `new BothStores($local, $s3, false)`; `driver: s3` → `new BothStores($s3, $local, true)`. `App` exposes
    `public readonly ?S3Store $s3` (null without `storage`) and takes an optional last `boot` parameter
    `?Bucket $bucket = null` for tests (default: `new AsyncAwsBucket($c->storage)`, built only when `storage` is set).
    `TempSite::boot(?Config $config = null, ?Bucket $bucket = null): App`.
  - `MediaLibrary::addStream`: the store's `put` runs **outside** the write lock. Under the lock: duplicate lookup
    and a new id. Then `put` with no lock held. Then under the lock: the draft entry; if that fails, `remove`.
    One tick closure is given to both `Intake::write` and `put`: it touches the staging folder (so the hourly
    clean-up does not take a folder still in use) and calls the caller's `$onProgress`.
  - `MediaLibrary::sweepEvery(): int` (the store's) and `MediaLibrary::clearStaleStaging(): void` made public
    (takes the write lock itself). `Cleanup` keeps `data/media-sweep-last`: its `abandoned_media` step calls
    `sweepAbandoned()` when `sweepEvery()` seconds have passed since that stamp (always when `0`), and otherwise
    only `clearStaleStaging()`.
  - A `StorageError` during an upload: `UploadController::receive` catches it before `\Throwable`, gives the attempt
    back with reason `storage_error`, logs `"S3: <code>"` with `error_log`, and answers 502 with
    `{status: 'rejected', reason: 'storage_error', message: 'The media storage refused the file (<code>). Ask the site\'s developer to run the health check.', attempts_left}`
    (HTML: the same text). `MediaTools::REASONS` and `upload.js`'s `reasons` gain `storage_error`
    ("The media storage refused the file."); `upload.js` treats that 502 body as a rejection, not as a lost answer.
    `import_media_from_url` answers the same message as a tool error.

- [ ] **Step 1: Write the failing tests.**
  - `BothStoresTest` (two `S3Store`s on two `FakeBucket`s, or a local and an S3 one): `test_put_goes_to_main_only`;
    `test_remove_clears_both`; `test_remove_tries_both_when_one_fails` (the first throws → the second is still
    emptied, then the exception arrives); `test_reads_the_other_only_when_told` (id only in `$other`: `exists` and
    `tierOf` true/non-null with `readOther`, false/null without, and `$other`'s request count stays 0 without).
  - `S3UploadTest` (a `TempSite` booted with `driver: s3` and a `FakeBucket`):
    - `test_upload_lands_in_the_bucket` → `add()` of a JPEG: objects `media/<id>/original.jpg` and its variants, no
      folder under `public_html/media/` but `.staging` empty, the entry written.
    - `test_listed_download_lands_under_files` → `files/<id>/model.ifc` with the download headers.
    - Review Focus 1: `test_bucket_failure_leaves_nothing` → `failOn` put: `StorageError`, no entry for any new id,
      no object, staging empty; through `UploadController`: 502, `reason: storage_error`, the attempt back
      (`attempts_left` unchanged minus none), no key or secret in the body.
    - `test_bucket_work_runs_without_the_write_lock` → a `FakeBucket` whose put calls
      `$this->s->writeLock->run(fn () => true)`: the upload completes (it would block forever under the lock; give the
      test a lock timeout or a non-blocking probe as the lock class allows).
    - `test_progress_reaches_the_ticket_during_the_put` → a `FakeBucket` that calls the put's `$onProgress`: the
      caller's `$onProgress` is called and the staging folder's mtime is refreshed.
    - Review Focus 5: `test_duplicate_of_a_local_only_file` → with `driver: s3`, an id stored only on local disk and
      its entry: `add()` of the same bytes → `deduplicated`, no object written;
      `test_purge_removes_both_copies` → an id on disk and in the bucket: both gone after purge;
      `test_purge_with_driver_local_also_clears_the_bucket`.
    - `test_no_s3_request_without_need` → `driver: local` with settings: an upload and `list()` leave the fake's
      `requests` at 0.
  - `CleanupTest`: `test_media_sweep_runs_once_a_day_on_s3` → two runs an hour apart list the bucket once; a run 25
    hours later lists again; stale staging is cleared on every run. `test_local_sweep_runs_every_time` (as today).
  - `MediaLifecycleTest` (S3 form): `test_sweep_removes_objects_without_an_entry` → objects of an id with no entry
    and a `modified` 8 days old are deleted, the same 6 days old stay; `test_sweep_keeps_referenced_media`.
- [ ] **Step 2: Run** `scripts/test --filter 'BothStores|S3Upload|Cleanup|MediaLibrary|UploadController'` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `scripts/test`, `scripts/lint` → PASS. Run `scripts/css` if `upload.js`'s change moves a
  fingerprint a test checks.
- [ ] **Step 5: Commit** `feat(media): send uploads to the configured store`.

---

### Task 5: Serving `/media/…` and `/_files/…` from the bucket

**Files:**
- Create: `app/src/Media/S3/BucketResponder.php`, `app/src/Media/S3/ChunkStream.php`,
  `app/src/Media/MediaController.php`, `tests/Integration/Media/MediaControllerTest.php`,
  `tests/Unit/Media/S3/ChunkStreamTest.php`
- Modify: `app/src/Media/FileDownloadController.php`, `public_html/index.php`, `public_html/.htaccess`,
  `tests/Integration/Media/FileDownloadControllerTest.php`, `tests/Http/HtaccessTest.php`

**Interfaces:**
- Consumes: `S3Store::fetch`, `S3Store::sizeOf`, `Fetched`, `StorageError`, `MediaTypes::contentTypeOfFile`,
  `isInlineFile`.
- Produces:
  - `final class ChunkStream implements StreamInterface { __construct(iterable $chunks, ?int $size) }` — readable,
    not seekable, not writable; `read($n)` returns at most `$n` bytes, `eof()` after the last chunk.
  - `final class BucketResponder { __construct(Psr17Factory $http) ; respond(ServerRequestInterface $r, S3Store $s, MediaTier $tier, string $id, string $name, ResponseInterface $headers): ResponseInterface }`
    — `$headers` is a 200 response already carrying the route's own headers; the responder adds `ETag`,
    `Last-Modified`, `Accept-Ranges: bytes`, `Content-Length`, `Content-Range` and the body. One `fetch` per request:
    - `Range` is passed on only when it is one `bytes=a-b`, `bytes=a-` or `bytes=-n`; anything else is ignored.
    - `If-None-Match` is passed on as sent; `If-Modified-Since` only without `If-None-Match` and only when it parses
      in the strict HTTP date form the controller accepts today.
    - `If-Range` with a `Range`: an entity tag is sent as `ifMatch`, and a 412 answer is followed by one more
      `fetch` with no range and no `ifMatch`; a date (or anything else) drops the range.
    - 200/206 → that status with the body; 304 → 304, no body, no `Content-Length`; 404 → the route's not-found
      answer; 416 → 416 with `Content-Range: bytes */<sizeOf>`, `Cache-Control: no-store`, `Content-Length: 0`.
    - `StorageError` → 502 `text/plain` "The media storage does not answer.", `Cache-Control: no-store`, logged as
      `"S3: <code>"`.
  - `final class MediaController { const string ROUTE = 'media'; __construct(?S3Store $s3, bool $fromBucket, Psr17Factory $http); routes(Router $router): void }`
    — `GET /media/*` (405 with `Allow: GET, HEAD` for other methods). The path must be exactly
    `/media/<media id>/<file>` with `<file>` matching `[A-Za-z0-9][A-Za-z0-9._-]*` (checked on the raw path: an
    encoded slash, a `..`, a dot file or another depth is 404 with no S3 request). `$fromBucket` false (local
    storage) → 404. Otherwise `BucketResponder` in the public tier, with: `Content-Type` from `contentTypeOfFile`,
    `X-Content-Type-Options: nosniff`,
    `Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox`,
    `Cache-Control: public, max-age=31536000, immutable`, `Content-Disposition: attachment` unless `isInlineFile`.
    Every answer carries `X-Chat-Cms-Route: media`; a 404 is `text/plain` with `no-store`.
  - `FileDownloadController::__construct(Paths $p, Psr17Factory $http, ?S3Store $s3 = null)`: the path check stays
    as it is; when the file is not on local disk and `$s3` is given, the answer comes from `BucketResponder` in the
    private tier with the headers this route sets today. A local file still wins (a site being moved).
  - `public_html/.htaccess`, before the "Everything else is the live release" block:
    ```
    # Media that is not a file on this disk (S3 storage) is answered by PHP; with local storage that is a 404.
    RewriteCond %{REQUEST_URI} ^/media/[^/]+/[^/]+$
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteRule ^ index.php [L]
    ```
  - `index.php` registers `MediaController` with `$app->s3` and `$config->storage?->isS3() ?? false`, and passes
    `$app->s3` to `FileDownloadController` only when the driver is S3.

- [ ] **Step 1: Write the failing tests.**
  - `ChunkStreamTest`: `test_reads_across_chunks` (chunks `ab`, `cde`, `f` read 4 at a time → `abcd`, `ef`, eof);
    `test_empty`; `test_not_seekable_or_writable`.
  - `MediaControllerTest` (a `FakeBucket` holding `media/m_000000000001/original.jpg` and `…/report.pdf`):
    - `test_image_with_every_header` → 200, the body, `image/jpeg`, nosniff, the sandbox CSP, the long cache, no
      `Content-Disposition`, `ETag`, `Last-Modified`, `Accept-Ranges`, `Content-Length`, route header `media`.
    - `test_pdf_is_an_attachment`; `test_head_has_length_and_no_body` (through the `Router`).
    - `test_not_modified_costs_one_request_and_no_body` → `If-None-Match` with the etag → 304 and the fake counted
      one request; the same with `If-Modified-Since`.
    - `test_range` → 206 with `Content-Range`; `test_unsatisfiable_range` → 416 with `bytes */<size>`;
      `test_malformed_and_multi_ranges_are_ignored` (`bytes=1-2,4-5`, `items=1-2` → 200 whole).
    - Review Focus 3: `test_if_range_with_an_old_etag_sends_the_whole_file` → 200, full body;
      `test_if_range_with_the_current_etag_sends_the_slice` → 206; `test_if_range_with_a_date_sends_the_whole_file`.
    - Review Focus 2: `test_bad_paths_are_404_without_asking_s3` (data provider: `/media/x`,
      `/media/m_000000000001`, `/media/m_000000000001/a/b`, `/media/m_000000000001/.htaccess`,
      `/media/m_000000000001/..%2f..%2fapp%2fconfig.php`, `/media/M_000000000001/a.jpg`,
      `/media/m_000000000001/a%2Fb.jpg`) → 404 and `requests === 0`; `test_missing_object_is_404`;
      `test_s3_down_is_502` (`failOn` get → 502, `no-store`, no secret in the body);
      `test_local_storage_is_404_with_the_route_header`; `test_post_is_405`.
  - `FileDownloadControllerTest`: `test_bucket_serves_a_download_missing_on_disk` (headers as for a local file:
    octet-stream, `attachment; filename="…"`, route header `files`); `test_local_file_wins_over_the_bucket` (no S3
    request); `test_range_and_304_from_the_bucket`; `test_without_a_bucket_missing_is_404` (as today).
  - `HtaccessTest`: `test_missing_media_reaches_php` → `GET /media/m_000000000000/probe.txt` is 404 with
    `X-Chat-Cms-Route: media`; `test_stored_media_is_still_served_by_the_web_server` → an existing media file
    answers 200 without that header and with the headers `media/.htaccess` sets; `/media/.staging/x` stays 404
    without the route header.
- [ ] **Step 2: Run** `scripts/test --filter 'ChunkStream|MediaController|FileDownloadController'` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `scripts/test`, `scripts/test-http`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(media): serve media and downloads from the bucket`.

---

### Task 6: The public base in every media URL

**Files:**
- Modify: `app/src/Media/MediaUrl.php`, `app/src/Media/MediaLibrary.php`, `app/src/Render/ContentSnapshot.php`,
  `app/src/Render/Renderer.php`, `app/src/Render/TwigFactory.php`, `app/src/Render/MarkdownSanitizer.php`,
  `app/src/Mcp/Tools/MediaTools.php`, `app/src/App.php`, `tests/Support/SiteServices.php`
- Test: `tests/Unit/Media/MediaUrlTest.php` (new), `tests/Integration/Render/*` (the renderer's tests),
  `tests/Integration/Media/MediaLibraryTest.php`, `tests/Integration/Mcp/MediaToolsTest.php`

**Interfaces:**
- Consumes: `Config::mediaBase()` (Task 1).
- Produces:
  - `final readonly class MediaUrl { __construct(public string $base = '') }` (no longer static) with
    `of(array $entryData): string` (private store → `/_files/<file>`, always relative; else
    `$base . '/media/' . <file>`), `variant(string $file): string` (`$base . '/media/' . $file`), and
    `rewrite(string $href): string` — with a base, an href whose path is exactly `/media/<media id>/<file>` (query
    and fragment kept) gets the base in front; everything else, and everything when the base is `''`, is returned
    unchanged.
  - One `MediaUrl` built in `App::boot` from `Config::mediaBase()` and given to: `MediaLibrary` (constructor
    parameter after `$store`; `get()`'s variants and `summary()` use it), `Renderer` (constructor parameter after
    `$baseUrl`), from there `ContentSnapshot::load(..., MediaUrl $urls)` (`media()`'s `url` and `variants`), the
    Twig `url()` function and `MarkdownSanitizer` (both apply `rewrite()` to a link they allowed; a rewritten link
    gets no preview prefix).
  - The broken-link check: a link under `<base>/media/` must be a URL of `ContentSnapshot::mediaUrls()`, like a
    relative `/media/…` link is today; other absolute links are treated as before.
  - `MediaTools::absolute()` returns a URL that already starts with `https://` or `http://` unchanged.

- [ ] **Step 1: Write the failing tests.**
  - `MediaUrlTest`: `test_without_a_base` (`/media/m_…/original.jpg`, `/_files/m_…/a.ifc`);
    `test_with_a_base` (`https://cdn.example.net/site-a/media/m_…/original.jpg`; the private one still `/_files/…`);
    `test_variant`; `test_rewrite` (data provider: a valid media path, one with `?v=1#x`, `/media/x`,
    `/media/m_…/a/b`, `/_files/…`, `/about`, `https://other.example/media/m_…/a.jpg`, `//evil.example/media/…` →
    only the first two change).
  - Renderer (with a base, through `SiteServices::rendererWith` or a new helper taking a `MediaUrl`):
    `test_media_function_gives_based_urls_and_variants`; `test_hand_written_media_link_is_rewritten_in_markdown`;
    `test_url_function_rewrites_a_media_path`; `test_listed_download_stays_relative`;
    `test_based_link_to_unknown_media_is_a_broken_link` (Markdown `/media/m_999999999999/x.jpg` → `RenderFailed`
    naming it); `test_preview_does_not_prefix_a_based_media_link`; without a base every existing test is unchanged.
  - `MediaLibraryTest`: `test_urls_carry_the_base` (`list()` and `get()` with variants).
  - `MediaToolsTest`: `test_media_urls_are_not_prefixed_twice` (base set → `https://cdn…/media/…`; a listed
    download → `https://example.com/_files/…`).
- [ ] **Step 2: Run** `scripts/test --filter 'MediaUrl|Render|MediaLibrary|MediaTools'` → FAIL.
- [ ] **Step 3: Implement.** Every construction site of `MediaLibrary`, `Renderer` and `ContentSnapshot::load` in
  `app/` and `tests/` gets the new argument (`new MediaUrl()` where a test does not care).
- [ ] **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(render): put the media base into every media URL`.

---

### Task 7: The base in the CSP and in a release

**Files:**
- Modify: `app/src/App.php`, `app/src/Auth/Http/SecurityHeaders.php`, `app/src/Auth/Controllers/PreviewController.php`,
  `app/src/Ops/Health/HttpProbes.php`, `app/src/Store/Manifest.php`, `app/src/Release/ReleaseService.php`,
  `tests/Support/SiteServices.php`
- Test: `tests/Integration/Release/ReleaseServiceTest.php`, `tests/Integration/Ops/HttpProbesTest.php`, the tests
  of `SecurityHeaders`/`PreviewController` and of `Manifest`

**Interfaces:**
- Consumes: `Config::siteCspOrigins()`, `Config::mediaBase()` (Task 1).
- Produces:
  - `App::boot` gives `FixedRoutes` `$c->siteCspOrigins()`; `HttpProbes`'s `live_headers` check compares against
    `FixedRoutes::csp($c->siteCspOrigins())`.
  - `SecurityHeaders::preview(ResponseInterface $r, string $mediaOrigin = ''): ResponseInterface` — with an origin,
    `img-src 'self' <origin>` and an added `media-src <origin>`; `PreviewController` passes the origin of
    `Config::mediaBase()` (constructor parameter; `''` without one).
  - `Manifest::$mediaBase` (`string`, default `''`), written by `toArray()` for releases and read by `fromArray()`
    (absent → `''`).
  - `ReleaseService`'s constructor takes a last parameter `string $mediaBase = ''`. `createRelease` records it.
    `rollback`: a target whose `mediaBase` differs from the current one is rendered again before the switch (into a
    temporary sibling folder that then replaces the old one, as a pruned release is rendered today), and its
    manifest is saved with the current base.

- [ ] **Step 1: Write the failing tests.**
  - `test_csp_holds_the_media_origin` → a render with `siteCspOrigins()` including `https://cdn.example.net`: the
    live `.htaccess`'s CSP has it in `default-src` and `img-src`; `HttpProbesTest`: `live_headers` is ok against
    that header and fails against the one without it.
  - `test_preview_csp` → no origin: the header is byte for byte today's; with one: `img-src 'self' https://cdn…`
    and `media-src https://cdn…`.
  - `test_manifest_round_trip` → `mediaBase` survives `toArray`/`fromArray`; an array without the key reads `''`.
  - `ReleaseServiceTest`: `test_release_records_the_media_base`;
    `test_rollback_re_renders_a_release_with_another_base` → publish r1 with base `''` (its page links
    `/media/<id>/original.jpg`), publish r2, create the service again with base `https://cdn.example.net`, roll back
    to r1: its rendered page now links `https://cdn.example.net/media/…`, its manifest says the new base, the live
    pointer is r1; `test_rollback_with_the_same_base_does_not_render` (the rendered file's mtime and content are
    untouched; as today).
- [ ] **Step 2: Run** `scripts/test --filter 'ReleaseService|HttpProbes|SecurityHeaders|Preview|Manifest'` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `scripts/test`, `scripts/test-http`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(release): carry the media base in the CSP and in each release`.

---

### Task 8: `cms media push`

**Files:**
- Create: `app/src/Ops/MediaPush.php`, `tests/Integration/Ops/MediaPushTest.php`
- Modify: `app/bin/cms`, `app/src/App.php`, `tests/Integration/CliTest.php`

**Interfaces:**
- Consumes: `S3Store::putFile`, `sizes`, `probe` (Task 3); `LocalStore`/`Paths`; `EntryStore`.
- Produces:
  - `final class MediaPush { __construct(Paths $p, S3Store $s3, EntryStore $entries) }` with
    `push(?\Closure $report = null): array` → `array{uploaded:int, skipped:int, failed:list<string>}` — every regular
    file of `public_html/media/<media id>/` (public tier) and `data/files/<media id>/` (private tier), dot folders
    and links skipped; a file whose object exists with the same size (from one `sizes()` listing) is skipped; a
    file that fails is recorded as `<tier>/<id>/<name>: <S3 code>` and the run goes on; `$report` gets one line per
    file; and `removeLocal(?\Closure $report = null): array` →
    `array{removed:int, kept:int, folders:int}` — deletes a local file only when its object exists with the same
    size, deletes a local media folder whose id has no media entry at all, and removes folders left empty.
  - `App::mediaPush(): MediaPush` (throws `SchemaError('Config: media.storage is not set')` without `storage`).
  - CLI: `media push` and `media push --remove-local`, added to `USAGE` and the argument check. Both first run
    `S3Store::probe()` and stop with `Error: the bucket cannot be used (<S3 code>)` and exit 1 when it fails.
    `push` prints each line, then `Uploaded <n>, already there <n>, failed <n>`, and exits 1 when anything failed.
    `--remove-local` refuses with `driver: local` ("set media.storage.driver to 's3' first") and prints
    `Removed <n> files and <n> folders, kept <n>`.

- [ ] **Step 1: Write the failing tests** (`MediaPushTest`: a `TempSite` with three local media ids, one listed
  download, and a `FakeBucket`):
  - `test_push_uploads_everything_with_headers` → every file is an object under its key with the headers of
    Task 3; counts match.
  - `test_push_skips_what_is_there_and_resumes` → a second run uploads 0; after deleting one object and changing
    another's size in the fake, a third run uploads exactly those two.
  - `test_push_goes_on_after_a_failure` → `failOn` one key: it is in `failed`, the rest uploaded.
  - `test_push_ignores_staging_and_links`.
  - Review Focus 5: `test_remove_local_keeps_a_file_whose_object_is_missing_or_differs` (both cases stay on disk
    and count as `kept`); `test_remove_local_removes_matched_files_and_empty_folders`;
    `test_remove_local_removes_a_folder_without_an_entry`;
    `test_a_file_uploaded_between_the_pushes_arrives_with_the_second`.
  - `CliTest`: `test_media_push_needs_storage` (exit 1, the config message); `test_remove_local_refuses_local_driver`;
    `test_unknown_media_subcommand_is_usage` (exit 2).
- [ ] **Step 2: Run** `scripts/test --filter 'MediaPush|CliTest'` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(cli): move a site's media to the bucket with cms media push`.

---

### Task 9: Backups and restore with S3

**Files:**
- Modify: `app/src/Ops/Export/SiteExporter.php`, `app/src/Ops/Export/SiteRestorer.php`,
  `app/src/Mcp/Tools/OpsTools.php`, `app/bin/cms`, `app/src/App.php`
- Create: `app/src/Ops/Export/RestoreResult.php`
- Test: `tests/Integration/Ops/SiteExporterTest.php`, `SiteRestorerTest.php`, `tests/Integration/CliTest.php`, the
  tests of `OpsTools`

**Interfaces:**
- Consumes: `S3Store::putFile`, `sizeOf`; `Config::$storage`.
- Produces:
  - `SiteExporter::build()` with `driver: s3`: the zip holds `data/` and the manifest only; the manifest and the
    returned array say `media_included: false` and `media_store: 's3'` (`'local'` otherwise);
    `export_max_media_bytes` is not consulted.
  - `export_site`'s and `cms backup`'s message then: "The uploaded media and listed downloads are in the S3 bucket
    and are not part of this backup. Turn on versioning for the bucket to protect them."
  - `final readonly class RestoreResult { __construct(public bool $usersKept, public bool $mediaInBucket) }`;
    `SiteRestorer::restore()` returns it (`mediaInBucket`: the backup's manifest says `media_store: 's3'`).
    `SiteRestorer::__construct(Paths $p, ?\Closure $rename = null, ?S3Store $s3 = null)`; `App::restorer()` passes
    `$this->s3` when the driver is S3.
  - Restoring into an S3 site: each `media/<id>/<file>` and `files/<id>/<name>` of the zip is written to a
    temporary file under `data/files/.staging/`, skipped when `sizeOf` equals its size, else sent with `putFile`,
    and the temporary file is removed in every case; nothing is written to `public_html/media/` or `data/files/`.
    A `StorageError` stops the restore with its code.
  - `cms restore` into a local site of a backup with `media_store: 's3'` adds the line "This backup was made with
    the media in an S3 bucket: copy them from the bucket into public_html/media/ and data/files/."

- [ ] **Step 1: Write the failing tests.**
  - Exporter: `test_s3_backup_has_no_media` (zip entries, manifest, returned array; a 300 MB media folder limit is
    irrelevant); `test_local_backup_says_local`.
  - Restorer: `test_restore_into_s3_uploads_media_and_files` (objects with headers; local media folders stay
    absent); `test_restore_into_s3_skips_objects_of_the_same_size` (the fake's put count);
    `test_restore_into_s3_stops_on_a_storage_error` (and leaves no temporary file);
    `test_restore_of_an_s3_backup_into_a_local_site` (`mediaInBucket` true, nothing else changes);
    `test_restore_result_keeps_the_users_flag` (today's cases).
  - `OpsTools`/CLI: the message texts above.
- [ ] **Step 2: Run** `scripts/test --filter 'SiteExporter|SiteRestorer|OpsTools|CliTest'` → FAIL.
- [ ] **Step 3: Implement**; every caller of `restore()` reads `usersKept` from the result.
- [ ] **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(ops): back up and restore a site whose media are in S3`.

---

### Task 10: Health checks

**Files:**
- Create: `app/src/Ops/Health/StorageChecks.php`, `tests/Integration/Ops/StorageChecksTest.php`
- Modify: `app/src/Ops/Health/HealthCheck.php`, `app/src/Ops/Health/HttpProbes.php`, `app/src/App.php`,
  `app/bin/cms`
- Test: also `tests/Integration/Ops/HttpProbesTest.php`

**Interfaces:**
- Consumes: `S3Store::probe`, `sizes` (Task 3); `MediaController::ROUTE` (Task 5); `Manifest::$mediaBase` (Task 7);
  `MediaLibrary::list`.
- Produces:
  - `final class StorageChecks { __construct(Config $c, S3Store $s3, Paths $p, ManifestStore $m) ; run(): array }`
    (`list<CheckResult>`), built by `App` only when `storage` is set; `HealthCheck::__construct(LocalChecks $local, ?HttpProbes $http = null, ?StorageChecks $storage = null)`
    runs local, then storage, then http. `cms check` includes the storage checks.
    - `s3_bucket`: `probe()`. ok "The bucket can be written, read and deleted from". fail by code:
      `AccessDenied` "the keys may not write to this bucket"; `NoSuchBucket` "the bucket does not exist: check
      bucket, endpoint and region"; `SignatureDoesNotMatch`, `InvalidAccessKeyId` "the access key or the secret key
      is wrong"; `network` "the endpoint does not answer"; anything else names the code.
    - `media_leftover` (driver S3): no local media folder → ok "No media are left on local disk", with no S3
      request. Otherwise one `sizes()` listing: any local file without an object of the same size → warn "<n> local
      media files are not in the bucket; run cms media push"; all there → ok "<n> local media files are also in the
      bucket; run cms media push --remove-local when ready".
    - `media_base`: the live release's `mediaBase` differs from `Config::mediaBase()` → warn "The live pages were
      rendered for another media address; run cms render"; else ok.
  - `HttpProbes::run()`: with the S3 driver, `media_folder` is replaced by `media_route` —
    `GET /media/m_000000000000/probe.txt` must be 404 with `X-Chat-Cms-Route: media`; fail "The /media/ route does
    not reach PHP; add the media rule from the shipped public_html/.htaccess". With `mediaBase()` set, `s3_public`
    — the newest public media entry's URL (a new optional closure parameter of `HttpProbes`, given by `App`;
    none → ok "No public media to check yet") fetched at its absolute address must answer 200 with the entry's
    content type and `X-Content-Type-Options: nosniff`; fail names the URL and what was wrong.

- [ ] **Step 1: Write the failing tests** — for each check its ok, warn and fail cases:
  `test_s3_bucket_ok`, `test_s3_bucket_fail_names_the_code_and_no_key` (data provider over the codes above),
  `test_media_leftover_ok_without_a_request`, `test_media_leftover_warns`, `test_media_leftover_notes_copies`,
  `test_media_leftover_only_with_the_s3_driver`, `test_media_base_warns_after_a_change`, `test_media_base_ok`;
  `HttpProbesTest`: `test_media_route_ok`, `test_media_route_fail_without_the_header`,
  `test_media_folder_still_checked_with_local_storage`, `test_s3_public_ok`, `test_s3_public_fail_wrong_type`,
  `test_s3_public_fail_without_nosniff`, `test_s3_public_ok_when_nothing_is_stored`,
  `test_no_storage_checks_without_storage` (the list of ids is today's).
- [ ] **Step 2: Run** `scripts/test --filter 'StorageChecks|HttpProbes|LocalChecks|CliTest'` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(health): check the bucket, the media route and leftovers`.

---

### Task 11: A whole site on RustFS

**Files:**
- Create: `tests/S3/ServerModeTest.php`
- Modify: `scripts/test-s3` (only if the test needs something more from it)

**Interfaces:**
- Consumes: everything above; `TempSite::boot($config, null)` with the real `AsyncAwsBucket` from the
  `CHATCMS_S3_*` variables and a random `prefix`.

- [ ] **Step 1: Write the test** (skips without the endpoint; removes its prefix in `tearDown`):
  - `test_upload_render_fetch_purge` → upload a JPEG and a 30 MB PDF (header + `ftruncate`) through
    `UploadController`; publish a page using the image; the rendered page links `/media/<id>/original.jpg`;
    `MediaController` answers it with the stored bytes' length and type, a ranged request with 206, a repeated
    request with the etag with 304; `site_health`'s `s3_bucket` is ok; purge the image: its objects are gone and
    the route answers 404.
  - `test_listed_download` → upload `model.ifc` (with `download_extensions`), fetch through
    `FileDownloadController`: the bytes, `attachment; filename="model.ifc"`.
  - `test_push_then_switch` → a site with local media and `driver: local`: `push`; boot again with `driver: s3`;
    every file is served from the bucket after `removeLocal`.
  - `test_wrong_secret_is_reported_without_the_secret` → `s3_bucket` fails naming the code only.
- [ ] **Step 2: Run** `scripts/test-s3` → PASS (fix what it finds in the code, with a unit test for each fix).
- [ ] **Step 3: Commit** `test(media): run a whole site against a real S3 server`.

---

### Task 12: Docs

**Files:**
- Modify: `docs/media.md`, `docs/configuration.md`, `docs/operating.md`, `docs/reference.md`,
  `app/config.example.php`, `README.md` (only if it lists features or the config keys)

- [ ] **Step 1: Write.**
  - `docs/media.md`, new section "Storing media in an S3 bucket": what it is for (many or large files, a CDN);
    that only the web server reaches the bucket and the bucket stays private; the key layout and `prefix`; that
    `/media/…` and `/_files/…` keep their addresses and are answered by PHP; `public_url` as a CDN in front of the
    site (its origin is the site, it must pass the response headers on, it must not be the site's own host) and that
    a site with real traffic should have one; `max_bytes` and PHP's upload limits; that a second access mode, where
    browsers reach the bucket directly, comes later; tested with RustFS, and how to test another service
    (`CHATCMS_S3_ENDPOINT=… scripts/test-s3`).
  - `docs/configuration.md`: the `media.storage` keys with their rules, keys from `getenv`, and
    `driver: local` as "configured, not switched".
  - `docs/operating.md`: "Moving the media to a bucket" with the spec's order (add `storage` with `driver: local` →
    `cms media push` → `driver: s3` → `cms media push` → `cms render` → check the site and the health check →
    `cms media push --remove-local`); backups without media and bucket versioning; restore into an S3 site and of
    an S3 backup into a local site; the new health checks and what each failure means; the media sweep running
    once a day on S3.
  - `docs/reference.md`: `cms media push [--remove-local]`; Known limitations: a purged file can stay in a CDN's
    cache; without a CDN every first view of an image goes through PHP and S3; file size is still bounded by PHP's
    upload settings in this mode.
  - `app/config.example.php`: a commented `storage` block inside `media`, keys read with `getenv`.
- [ ] **Step 2: Check** every key, command, check id and message quoted in the docs against the code
  (`grep` each one).
- [ ] **Step 3: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 4: Commit** `docs(media): describe S3 storage and moving a site to it`.
