# Unchecked Downloads Listed in Config Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a developer list extra file name extensions in `media.download_extensions`; files with those names are stored unchecked in `data/files/` and only ever downloaded through a PHP route at `/_files/<id>/<name>`.

**Architecture:** A new `DownloadExtensions` value object owns the list, the block list and the name rules. `MediaProcessor` decides "listed download" from the name before any content check; `MediaLibrary` stores those under `Paths::files()` and records `store: private` on the entry; one `MediaUrl` helper turns an entry into `/media/…` or `/_files/…`. `FileDownloadController` streams the files with every security header set by PHP. Backups, health and agent tools learn the second location.

**Tech Stack:** PHP 8.3, PSR-7 (`Http\Discovery\Psr17Factory`, Laminas `SapiStreamEmitter`), PHPUnit, Apache `.htaccess`.

**Spec:** `docs/superpowers/specs/2026-12-11-config-listed-downloads-design.md`

## Global Constraints

- Config key: `media.download_extensions`, default `[]`; existing sites see no change.
- Extension rule: `^[a-z0-9]{1,10}$`; not a catalogue extension (`jpg`, `jpeg`, `png`, `webp`, `gif`, `pdf`, `zip`, `docx`, `xlsx`, `pptx`, `odt`, `ods`, `csv`, `txt`, `mp4`, `m4v`); not blocked. Violations are `SchemaError` at config load.
- Block list (server-run, at least): `php`, `php<digits>`, `phtml`, `phar`, `pht`, `phps`, `cgi`, `fcgi`, `pl`, `py`, `rb`, `sh`, `asp`, `aspx`, `jsp`, `shtml`, `shtm`, `htaccess`, `htpasswd`, `ini`.
- Visitor-run (health `warn` only, at least): `exe`, `msi`, `msix`, `dll`, `com`, `scr`, `bat`, `cmd`, `ps1`, `vbs`, `vbe`, `jse`, `wsf`, `wsh`, `lnk`, `reg`, `jar`, `apk`, `app`, `dmg`, `pkg`, `deb`, `rpm`, `appimage`.
- No content check of any kind for unchecked downloads; checked types unchanged (content decides, name need not match).
- Listed files: stored `data/files/<id>/<slug>.<ext>` (`FileNames::slug`, lowercase ext), entry `'store' => 'private'`, `'mime' => 'application/octet-stream'`, `'file' => '<id>/<slug>.<ext>'`, no variants/width/height.
- Route `GET`/`HEAD /_files/<id>/<name>`; headers: `Content-Type: application/octet-stream`, `Content-Disposition: attachment; filename="<name>"`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `Cache-Control: public, max-age=31536000, immutable`, `ETag`, `Last-Modified`, `Content-Length`, `Accept-Ranges: bytes`. No session, cookie or auth work.
- Removing an extension from config stops new uploads only; stored files stay served, exported and restored.
- Commit messages follow `.claude/skills/commit-messages` (Conventional Commits, validated by the hook); end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Run tests with `scripts/test` (PHPUnit args pass through); HTTP tests with `scripts/test-http`.

## Review Focus

1. **A name with dots or mixed case** (`Model.v2.IFC`, `archive.tar.gz` with `gz` listed): the extension is the part after the last dot, lowercased; `Model.v2.IFC` with `ifc` listed is accepted and stored as `model-v2.ifc`. Test in Task 2.
2. **Path tricks on the route** (`/_files/m_…/../config.php`, `%2e%2e`, `/_files/m_…/x.ifc/extra`, uppercase id): always 404, never a file outside `data/files/<id>/`. Test in Task 4.
3. **Restore of a backup made before this change, or with media left out** (`media_included: false`): existing `data/files/` survives the restore untouched. Test in Task 5.
4. **The same bytes uploaded once as a checked PDF and once as `model.ifc`**: dedupe returns the first entry, wherever it lives, and no second folder appears. Test in Task 3.
5. **Large file download** (bigger than `memory_limit`): streamed, not read into memory; a `Range: bytes=0-0` answers 206 with one byte. Test in Task 4.

---

### Task 1: The list, its rules and its descriptions

**Files:**
- Create: `app/src/Media/DownloadExtensions.php`
- Modify: `app/src/Config.php` (`MEDIA_DEFAULTS`, `media()`), `app/src/Media/MediaLimits.php` (`types()`, new `downloads()`), `app/src/Media/MediaTypes.php` (constructor, `accept()`, `fileExtensions()`, `describe()`), `app/config.example.php`, `docs/configuration.md`
- Test: `tests/Unit/Media/DownloadExtensionsTest.php`, `tests/Unit/ConfigTest.php`, `tests/Unit/Media/MediaTypesTest.php`

**Interfaces:**
- Produces:
  - `final class DownloadExtensions` with `__construct(list<string> $extensions)`; `list(): list<string>`; `isEmpty(): bool`; `listedExtensionOf(?string $fileName): ?string` (lowercased part after the last dot if listed, else null); `visitorRun(): list<string>` (listed extensions on the visitor-run list); `static configError(mixed $raw): ?string` (null when valid, else the message without the `Config: ` prefix); `static storedNameAllowed(string $name): bool` (`FileNames::slug` shape `^[a-z0-9]+(-[a-z0-9]+)*$` or `file`, then `.` and one extension matching the extension rule, not blocked, not catalogue).
  - `Config::MEDIA_DEFAULTS['download_extensions'] = []`.
  - `MediaLimits::downloads(): DownloadExtensions`.
  - `new MediaTypes(list<string> $names, list<string> $downloads = [])`; `accept()` appends `.ext` for each download; `fileExtensions()` maps each to `application/octet-stream`; `describe()` ends with `, or a file ending in .ifc, .dwg or .step` when downloads exist. `MediaLimits::types()` passes both lists.

- [ ] **Step 1: Write the failing tests**

`DownloadExtensionsTest`:
- `test_listed_extension_of_name`: list `['ifc','gz']`; `'Model.v2.IFC'` → `'ifc'`; `'archive.tar.gz'` → `'gz'`; `'model'`, `'model.'`, `'x.dwg'` and `null` → `null`.
- `test_config_errors`: `configError(['ifc','dwg'])` null; `configError('ifc')`, `configError(['a' => 'ifc'])`, `configError(['ifc','ifc'])` each non-null and start with `media.download_extensions must be`; `configError(['IFC'])` and `configError(['.ifc'])` mention `lowercase`; `configError(['pdf'])` contains `media.types`; `configError(['php'])`, `configError(['php7'])`, `configError(['htaccess'])` contain `'php7'`/… and `run by the web server`; `configError(['abcdefghijk'])` non-null; `configError(['exe','svg','html'])` null.
- `test_visitor_run`: list `['ifc','exe','dmg']` → `['exe','dmg']`.
- `test_stored_name_allowed`: true for `model.ifc`, `file.step`, `price-list-2026.dwg`; false for `x.php`, `x.pdf`, `Model.ifc`, `../x.ifc`, `x`, `.ifc`, `x.ifc.php`, `a b.ifc`.

`ConfigTest::test_media_defaults_and_validation`: default array gains `'download_extensions' => []`; `['download_extensions' => ['ifc']]` loads as given; `['download_extensions' => ['php']]` throws `SchemaError` whose message starts `Config: media.download_extensions`.

`MediaTypesTest::test_downloads_in_descriptions`: `new MediaTypes(['jpeg','pdf'], ['ifc','dwg'])`: `accept()` === `'image/jpeg,.pdf,.ifc,.dwg'`; `fileExtensions()['ifc']` === `'application/octet-stream'`; `describe()` === `'a JPEG image, a PDF, or a file ending in .ifc or .dwg'`.

- [ ] **Step 2: Run to verify they fail**

Run: `scripts/test --filter 'DownloadExtensionsTest|ConfigTest|MediaTypesTest'`
Expected: FAIL (class `DownloadExtensions` not found; default array mismatch).

- [ ] **Step 3: Implement** `DownloadExtensions`, the `Config::media()` branch (`if (array_key_exists('download_extensions', $raw))` → `configError` → `SchemaError('Config: ' . $msg)`), `MediaLimits::downloads()`, the `MediaTypes` changes. Catalogue extensions come from `MediaTypes::fileExtensions()` of the full catalogue (add `public static function catalogueExtensions(): list<string>` to `MediaTypes`). Add the commented key to `app/config.example.php` (`// 'download_extensions' => ['ifc', 'dwg'],  // unchecked downloads; see docs/media.md`) and a row to `docs/configuration.md`.

- [ ] **Step 4: Run to verify they pass**

Run: `scripts/test --filter 'DownloadExtensionsTest|ConfigTest|MediaTypesTest'`
Expected: PASS.

- [ ] **Step 5: Commit** — `feat(media): list unchecked download extensions in config`

---

### Task 2: Processing a listed download

**Files:**
- Modify: `app/src/Media/MediaProcessor.php` (`process()`, `detect()`), `app/src/Media/ProcessedMedia.php`
- Test: `tests/Integration/Media/MediaProcessorTest.php`

**Interfaces:**
- Consumes: `MediaLimits::downloads()`, `DownloadExtensions::listedExtensionOf()`.
- Produces: `MediaProcessor::isListedDownload(?string $fileName): bool`; `ProcessedMedia` gains trailing `public bool $private = false`. For a listed download `process()` returns `mime 'application/octet-stream'`, `ext` = listed extension, `file` = `FileNames::slug($fileName) . ".$ext"`, `private true`, null width/height, no variants, no warnings, and writes the bytes unchanged into `$stagingDir`.

- [ ] **Step 1: Write the failing tests**

- `test_listed_download_is_stored_whatever_its_content` (data provider: plain text, `ImageFixtures` JPEG bytes, a ZIP from `FileFixtures`, `"<?php system(\$_GET[1]);"`, `"MZ\x90\x00" . str_repeat("\0", 200)`), config `['download_extensions' => ['ifc','svg']]`, names `model.ifc` and `script.svg`: `$p->private` true, `$p->mime === 'application/octet-stream'`, file `model.ifc`/`script.svg`, bytes on disk identical.
- `test_listed_name_with_dots_and_case`: `Model.v2.IFC` → file `model-v2.ifc`, `ext 'ifc'`.
- `test_no_name_is_not_a_listed_download`: IFC text bytes, name `null`, `ifc` listed → `MediaRejected` reason `unsupported_type`, message contains `send the file's name`.
- `test_unlisted_extension_falls_to_content_check`: `content.xml` with `<?xml…` and `xml` not listed → `unsupported_type`; a PE header named `document.pdf` with `pdf` accepted → `unsupported_type`; a real PDF named `model.ifc` with `ifc` **not** listed → stored as PDF (`private` false).
- `test_size_limit_applies_to_listed_downloads`: `max_bytes` 10, 11 bytes named `a.ifc` → `too_large`.

- [ ] **Step 2: Run to verify they fail**

Run: `scripts/test --filter MediaProcessorTest`
Expected: the new tests FAIL.

- [ ] **Step 3: Implement.** In `process()`, after the empty and size checks and before `detect()`: if `isListedDownload($fileName)`, write and return the private `ProcessedMedia`. In `detect()`, when refusing with `unsupported_type` while `$fileName === null` and `downloads()` is not empty, append ` If it is a .ifc or .dwg file, send the file's name with it.` (the listed extensions, worded like `describe()`).

- [ ] **Step 4: Run to verify they pass**

Run: `scripts/test --filter MediaProcessorTest`
Expected: PASS, including the existing tests.

- [ ] **Step 5: Commit** — `feat(media): accept files with a listed extension without a content check`

---

### Task 3: Storing in data/files, URLs and the library

**Files:**
- Create: `app/src/Media/MediaUrl.php`
- Modify: `app/src/Paths.php`, `app/src/Media/MediaLibrary.php` (`add`, `get`, `summary`, `purge`, `sweepAbandoned`, `findDuplicate`, `newId`, `entryData`), `app/src/Render/ContentSnapshot.php` (`media()`), `app/src/Render/Links.php` (`isMedia`), `app/src/Schema/SchemaRegistry.php` (`mediaType()`), `app/src/Ids.php` (`RESERVED`), `app/src/Ops/Cleanup.php` (`countStaleStaging`)
- Test: `tests/Integration/Media/MediaLibraryTest.php`, `tests/Unit/Render/LinksTest.php`, `tests/Integration/Ops/CleanupTest.php`

**Interfaces:**
- Consumes: `MediaProcessor::isListedDownload()`, `ProcessedMedia::$private`.
- Produces:
  - `Paths::files(): string` = `$this->data . '/files'`; `Paths::filesStaging(): string` = `$this->data . '/files/.staging'`.
  - `MediaUrl::of(array $entryData): string` → `'/_files/' . $file` when `($entryData['store'] ?? null) === 'private'`, else `'/media/' . $file`. Variants keep `/media/`.
  - Entry data for private files adds `'store' => 'private'`; `SchemaRegistry::mediaType()` declares `'store' => ['type' => 'string', 'enum' => ['private']]` (optional).
  - `Links::isMedia()` true for `/_files` and `/_files/…`.
  - `Ids::RESERVED` gains `'_files'`.

- [ ] **Step 1: Write the failing tests**

`MediaLibraryTest` (library built with `download_extensions => ['ifc']`):
- `test_listed_download_goes_to_data_files`: `add(..., fileName: 'Model.ifc')` → file exists at `$p->files() . "/$id/model.ifc"`, nothing under `$p->media() . "/$id"`; `get($id)['url'] === "/_files/$id/model.ifc"`; draft entry data `store === 'private'`; `$p->filesStaging()` holds no folders afterwards.
- `test_dedupe_across_locations`: same bytes first as a real PDF named `a.pdf` (public), then as `b.ifc` → `AddResult::$deduplicated` true, same id, no folder under `$p->files()`.
- `test_ids_never_collide_across_locations`: create `$p->files() . '/m_000000000001'` by hand, force `newId` candidates via the existing test seam or by asserting `newId` checks both roots (call `add` 50 times with distinct bytes; no id equals the hand-made folder).
- `test_purge_and_sweep_cover_data_files`: purge with `confirm: true` removes `$p->files()/$id`; an unreferenced private upload older than 7 days (clock advanced) is swept; a stale folder in `filesStaging()` older than 1 hour is removed.
- `test_template_media_gives_files_url`: `ContentSnapshot::media($id)['url']` is `/_files/…` and `mediaUrls()` contains it.

`LinksTest`: `isMedia('/_files/m_000000000001/a.ifc')` true; `isMedia('/_filesx')` false.

`CleanupTest`: a stale folder in `filesStaging()` is counted and removed in `staging`.

- [ ] **Step 2: Run to verify they fail**

Run: `scripts/test --filter 'MediaLibraryTest|LinksTest|CleanupTest'`
Expected: new tests FAIL.

- [ ] **Step 3: Implement.** `add()` chooses the staging root with `$this->proc->isListedDownload($fileName)` (private: `filesStaging()`, created with `0770`) so the final `rename` stays on one file system, and the target root from `$pm->private`. Add a private `folderOf(string $id): ?string` (existing folder in `media()` or `files()`) used by `findDuplicate`, `purge`, `sweepAbandoned`; `newId` checks both roots. `sweepAbandoned` walks both roots and both staging folders. Replace the three URL constructions with `MediaUrl::of`. `countStaleStaging` counts both staging folders.

- [ ] **Step 4: Run to verify they pass**

Run: `scripts/test --filter 'MediaLibraryTest|LinksTest|CleanupTest|ContentSnapshot|Renderer'`
Expected: PASS.

- [ ] **Step 5: Commit** — `feat(media): store listed downloads in data/files and link them under /_files/`

---

### Task 4: The download route

**Files:**
- Create: `app/src/Media/FileDownloadController.php`, `app/src/Media/RangeStream.php`
- Modify: `app/src/Auth/Http/Router.php` (`add`), `public_html/index.php`, `public_html/.htaccess`
- Test: `tests/Integration/Media/FileDownloadControllerTest.php`, `tests/Unit/Auth/Http/RouterTest.php`, `tests/Http/HtaccessTest.php`

**Interfaces:**
- Consumes: `Paths::files()`, `Ids::mediaId` pattern, `DownloadExtensions::storedNameAllowed()`.
- Produces:
  - `Router::add()` treats any path ending in `/*` as a prefix route (today only `/_preview/*`).
  - `FileDownloadController::__construct(Paths $p, Psr17Factory $http)`; `serve(ServerRequestInterface $r): ResponseInterface`; `const string ROUTE_HEADER = 'X-Chat-Cms-Route'` with value `files` on **every** response of this controller (used by Task 6's probe).
  - `index.php`: inside the `$installed` block, `$router->add($method, '/_files/*', …)` for `GET`, `HEAD` (to `serve`) and `POST`, `PUT`, `PATCH`, `DELETE`, `OPTIONS` (to a 405 with `Allow: GET, HEAD`).
  - `.htaccess`: `RewriteRule ^_files/[^/]+/[^/]+$ index.php [L]` after `^upload$`, with the comment line listing it among the dynamic paths.

- [ ] **Step 1: Write the failing tests**

`FileDownloadControllerTest` (a `TempSite`, file written at `$p->files() . '/m_0000000000aa/model.ifc'` with 1000 known bytes):
- `test_serves_with_every_header`: 200; body equals bytes; headers exactly as in Global Constraints (`Content-Disposition` `attachment; filename="model.ifc"`); `ETag` quoted; no `Set-Cookie`; `X-Chat-Cms-Route: files`.
- `test_head_has_no_body`: Router dispatch of `HEAD` → 200, `Content-Length: 1000`, empty body.
- `test_conditional_requests`: `If-None-Match` with the ETag → 304; `If-Modified-Since` = `Last-Modified` → 304.
- `test_ranges`: `bytes=0-0` → 206, `Content-Range: bytes 0-0/1000`, one byte; `bytes=990-` → 206, ten bytes; `bytes=2000-` → 416 with `Content-Range: bytes */1000`; `bytes=0-1,5-6` → 200 whole file.
- `test_not_found_cases` (data provider): `/_files/m_0000000000aa/missing.ifc`, `/_files/m_0000000000AA/model.ifc`, `/_files/bad/model.ifc`, `/_files/m_0000000000aa/../model.ifc`, `/_files/m_0000000000aa/%2e%2e`, `/_files/m_0000000000aa/model.ifc/extra`, `/_files/m_0000000000aa/x.php` (file present on disk) → 404, `text/plain`, `nosniff` and CSP headers, `X-Chat-Cms-Route: files`.
- `test_public_media_is_not_served_here`: a file at `$p->media() . '/m_0000000000bb/a.pdf'` → `/_files/m_0000000000bb/a.pdf` 404.
- `test_streams_without_reading_whole_file`: response body is a stream from `createStreamFromResource` (assert `$response->getBody()->getMetadata('uri')` is the file path).
- `test_other_methods_405`: POST → 405, `Allow: GET, HEAD`.
- `test_served_whatever_the_config_says`: the controller takes no config; a stored `model.ifc` is served by an `index.php`-style router built with `download_extensions => []` (an extension removed from config keeps its stored files served).

Router test: `add('GET', '/_files/*', h)` matches `/_files/a/b`, not `/_filesx`.

`HtaccessTest::test_files_route_reaches_php`: on Apache, `GET /_files/m_000000000000/probe.bin` answers 404 with `X-Chat-Cms-Route: files`; a page slug path `/files/x` still goes to the live release.

- [ ] **Step 2: Run to verify they fail**

Run: `scripts/test --filter 'FileDownloadControllerTest|Router'`
Expected: FAIL (class not found).

- [ ] **Step 3: Implement.** Parse the path as exactly three segments after `/_files/` (raw, not decoded: any `%` fails `storedNameAllowed`). Open with `fopen(..., 'rb')`; for a range, return a small `RangeStream` (a PSR-7 `StreamInterface` in `app/src/Media/RangeStream.php`) over the open handle that starts at the range start and reads at most the range length; never read the whole file into a string. ETag: `'"' . dechex(filesize) . '-' . dechex(filemtime) . '"'`.

- [ ] **Step 4: Run to verify they pass**

Run: `scripts/test --filter 'FileDownloadControllerTest|Router'` then `scripts/test-http --filter HtaccessTest`
Expected: PASS.

- [ ] **Step 5: Commit** — `feat(media): serve listed downloads through a PHP route at /_files/`

---

### Task 5: Backups and restore

**Files:**
- Modify: `app/src/Ops/Export/SiteExporter.php`, `app/src/Ops/Export/SiteRestorer.php`, `app/src/Mcp/Tools/OpsTools.php` (`NO_ZIP` and the media-left-out message), `app/src/Ops/Health/LocalChecks.php` (export message)
- Test: `tests/Integration/Ops/SiteExporterTest.php`, `tests/Integration/Ops/SiteRestorerTest.php`

**Interfaces:**
- Consumes: `Paths::files()`, `DownloadExtensions::storedNameAllowed()`, `Ids::mediaId`.
- Produces: ZIP layout: private files at `files/<id>/<name>` (top level, beside `data/` and `media/`). `files` added to the exporter's data-walk `EXCLUDED`; the bytes of `files/` count toward `export_max_media_bytes` together with `media/`, and both are left out together; `manifest.json` keeps `media_included` for both.

- [ ] **Step 1: Write the failing tests**

- `SiteExporterTest::test_private_files_are_exported_with_media`: one private file → ZIP has `files/<id>/model.ifc`, no `data/files/…`; with `export_max_media_bytes` below the total → neither `media/` nor `files/` entries, `media_included` false.
- `SiteRestorerTest::test_restore_round_trip` extended: a private file comes back at `$p->files()/<id>/model.ifc`.
- `SiteRestorerTest::test_restore_keeps_private_files_when_left_out`: existing `data/files/<id>/a.ifc`, restore a backup with `media_included` false (or made before this change: no `files/` entries) → file still there.
- `SiteRestorerTest::test_restore_rejects_crafted_zip` extended (data provider rows): `files/m_000000000001/x.php`, `files/m_000000000001/X.ifc`, `files/notanid/a.ifc`, `files/m_000000000001/a/b.ifc`, `files/a.ifc` → refused with "a backup never holds".

- [ ] **Step 2: Run to verify they fail**

Run: `scripts/test --filter 'SiteExporterTest|SiteRestorerTest'`
Expected: new rows FAIL.

- [ ] **Step 3: Implement.** Exporter: walk `$p->files()` (skip dotfiles, so `.staging` is never exported). Restorer: `checkPlace` accepts `files` as a top-level segment; `neverHeld` for `files` allows a folder `files`, a folder `files/<mediaId>` and a file `files/<mediaId>/<name>` with `storedNameAllowed($name)`, nothing else. After the data swap succeeds, carry the old `files/` over (`rename("$old/files", $p->files())` when it exists and the new data has none), then write the backup's `files/` entries into `$p->files()` additively. Update the "copy by FTP" messages to name `data/files/` too.

- [ ] **Step 4: Run to verify they pass**

Run: `scripts/test --filter 'SiteExporterTest|SiteRestorerTest|OpsTools'`
Expected: PASS.

- [ ] **Step 5: Commit** — `feat(ops): back up and restore listed downloads`

---

### Task 6: Health checks

**Files:**
- Modify: `app/src/Ops/Health/HttpProbes.php` (`run`, new `filesRoute`, `privateDirs`), `app/src/Ops/Health/LocalChecks.php` (new `downloadExtensions` check), `app/src/App.php` (`HttpProbes` construction)
- Test: `tests/Integration/Ops/HttpProbesTest.php`, `tests/Integration/Ops/LocalChecksTest.php`

**Interfaces:**
- Consumes: `FileDownloadController::ROUTE_HEADER`, `MediaLimits::downloads()`, `DownloadExtensions::visitorRun()`.
- Produces:
  - `HttpProbes::__construct(..., ?\Closure $privateFile = null)`: returns a site-relative URL path of one stored private file when `data/` is inside the web root (e.g. `/data/files/m_…/model.ifc`), else null. `App` builds it from `Paths` (first file found under `files()`, only when `str_starts_with($paths->data, $paths->public . '/')`).
  - Check `files_route` (only when `download_extensions` is not empty): `GET /_files/m_000000000000/probe.bin` → `ok` when 404 with `X-Chat-Cms-Route: files`; otherwise `fail`, message `The /_files/ route does not reach PHP; add the _files rule from the shipped public_html/.htaccess`.
  - `privateDirs` additionally fetches `$privateFile()` when non-null; a 2xx adds `data/` to the open list.
  - Check `download_extensions` in `LocalChecks`: absent when the list is empty; `ok` (`Unchecked downloads: .ifc, .dwg`) or `warn` naming the visitor-run ones: `Downloads of programs (.exe, .msi) are allowed: offering them from the site's domain can get it flagged as unsafe`.

- [ ] **Step 1: Write the failing tests** — `HttpProbesTest::test_files_route_probe` (fake http: route answer with header → ok; live-release 404 without header → fail; empty list → no `files_route` result); `HttpProbesTest::test_private_file_probe` (closure returns a path that the fake http answers 200 → `private_dirs` fail); `LocalChecksTest::test_download_extensions_check` (empty → absent; `['ifc']` → ok; `['ifc','exe']` → warn containing `.exe`).

- [ ] **Step 2: Run to verify they fail** — `scripts/test --filter 'HttpProbesTest|LocalChecksTest'`; new tests FAIL.

- [ ] **Step 3: Implement** as in Interfaces. When the site is unreachable, `files_route` joins the skipped ids only when it would run.

- [ ] **Step 4: Run to verify they pass** — same command; PASS.

- [ ] **Step 5: Commit** — `feat(ops): check the /_files/ route and warn about program downloads`

---

### Task 7: Agents, upload page and docs

**Files:**
- Modify: `app/src/Mcp/Tools/MediaTools.php` (`request_upload` answer, `upload_hint`), `app/src/Mcp/Tools/SiteTools.php` (`media()`), `app/templates-system/upload.js` (comment only, behaviour comes from `fileExtensions()`), `docs/media.md`, `docs/reference.md`, `.agents/skills/chat-cms-site-builder/pitfalls.md` (one line)
- Test: `tests/Integration/Mcp/MediaToolsTest.php`, `tests/Integration/Mcp/SiteToolsTest.php`, `tests/Integration/Media/UploadControllerTest.php`

**Interfaces:**
- Consumes: `MediaLimits::downloads()`, `MediaTypes::describe()` (already includes downloads after Task 1).
- Produces: `request_upload` and `describe_site` media sections gain `'download_extensions' => list<string>`; `upload_hint` gains ` Always send X-File-Name: files ending in .ifc or .dwg are accepted by their name only.` when the list is not empty.

- [ ] **Step 1: Write the failing tests** — MediaToolsTest: with `['ifc']`, `request_upload` returns `download_extensions === ['ifc']` and the hint contains `X-File-Name` and `.ifc`; SiteToolsTest: `describe_site` media has `download_extensions`; UploadControllerTest: `GET /upload` page's `accept` contains `.ifc` and `data-extensions` JSON has `"ifc":"application/octet-stream"`; a raw POST of IFC text with `X-File-Name: model.ifc` → 201 and the media URL starts `/_files/`; the same without `X-File-Name` → 422 `unsupported_type`.

- [ ] **Step 2: Run to verify they fail** — `scripts/test --filter 'MediaToolsTest|SiteToolsTest|UploadControllerTest'`.

- [ ] **Step 3: Implement**, then the docs: in `docs/media.md` an opening paragraph on the two tiers (checked files and unchecked downloads), a section `## Formats you list yourself` (what `download_extensions` does, that the content is not checked so the files are only downloads, served from `/_files/…` by PHP, the block list and why, the `exe` warning, `X-File-Name` required, removing an extension keeps stored files), and adjust "none of them can be turned on" in `## Not supported` to say they can be offered as unchecked downloads. `docs/reference.md` Known limitations: one bullet that unchecked downloads are not content-checked and use the same size limit.

- [ ] **Step 4: Run the whole suite** — `scripts/test` then `scripts/test-http`; all PASS.

- [ ] **Step 5: Commit** — `feat(mcp): tell agents about unchecked downloads` and `docs(media): describe unchecked downloads` (two commits).
