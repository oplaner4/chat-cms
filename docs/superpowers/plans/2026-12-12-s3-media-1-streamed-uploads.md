# S3 media, part 1: streamed uploads and the storage seam (local only) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make every upload stream to disk and every content check read through a random-access source, record `md5`
next to `sha256`, survive lost connections while an upload is processed, and route the library's file handling through
a `MediaStore` seam with a local implementation, so parts 2 and 3 can add S3 without touching these paths again.

**Architecture:** A `ByteSource` (size + ranged read) replaces whole-file strings in `ZipEntries` and `TypeSniffer`.
Uploads become an `IncomingFile` written into the staging folder while hashing (SHA-256 and MD5 in one pass).
`MediaProcessor` takes that file; only images are read into memory, after the new image memory rule.
`MediaLibrary` moves staged folders into place, checks ids and removes media through `MediaStore` (`LocalStore`
here). Upload tickets gain a `processing` state, and a status endpoint lets the upload page recover a lost answer.

**Tech Stack:** PHP 8.3+, PHPUnit 12, Nyholm PSR-7, GD via Intervention Image, curl. Tests: `scripts/test`.

**Spec:** `docs/superpowers/specs/2026-12-12-s3-media-storage-design.md` (Build order, step 1). Read its sections
"Content checks on parts of a file", "Uploads: one flow for every file" (the local/`server` parts), "Duplicates: one
rule on every path", "Completing survives a lost connection", "Storage seam" and "Staging".

## Global Constraints

- No behaviour change for a local site except that large files become possible (spec anti-goal: "Local sites change
  behaviour beyond uploads being streamed to disk").
- `media.max_bytes` stays the one size limit for every file, default 10 MB, capped by `post_max_size` and
  `upload_max_filesize` as `MediaLimits::maxBytes()` does today.
- No file other than an image is ever read into memory whole. An image is read whole only after the image memory rule
  passes.
- The content decides the type, never the name (except CSV vs TXT and listed downloads, as today).
- Every existing test keeps passing; where a signature changes, the test is adapted, not dropped.
- Commit messages follow `.claude/skills/commit-messages` (Conventional Commits, validated by the hook); end each with
  the attribution line the session gives.
- Code style: run `scripts/lint` before each commit; it fails on a method with cyclomatic complexity 20+, so split
  `MediaProcessor::process` and `UploadTickets::claim` into small private methods as they grow.
- Tests that measure memory create big files on disk without holding them (a `%PDF-1.4\n` header, then `ftruncate`
  to the size) and call `memory_reset_peak_usage()` right before the measured call.

## Review Focus

1. **A body that does not match its `Content-Length`:** longer, or chunked with no length: the bytes counted while
   writing decide, and above `max_bytes` the temp file is deleted and the answer is `too_large`. Shorter (the
   connection dropped mid-upload): refused as not arrived completely, never stored as a complete file (Tasks 5, 8).
2. **Disk full or unwritable staging during intake:** a `RuntimeException`, the staging folder removed, the attempt
   given back as `server_error`, as any server error today (Task 5).
3. **Two POSTs on one ticket at once** (a double click, a retried agent): exactly one is processed; the other gets
   `409` with `status: processing`, and no second entry is written (Task 9).
4. **An image under another name** (`photo.pdf` holding a JPEG) or a PDF named `.jpg`: the content decides, and the
   image memory rule applies to the JPEG whatever its name (Task 4).
5. **A ZIP whose end record sits inside its comment or is cut short:** `null` (refused as damaged), never a PHP
   warning, through a `FileSource` as through a string (Task 2).

---

## File Structure

| File | Responsibility |
|---|---|
| `app/src/Media/ByteSource.php` (new) | interface: `size(): int`, `read(int $offset, int $length): string` |
| `app/src/Media/FileSource.php` (new) | `ByteSource` over a local file (`fopen`/`fseek`/`fread`) |
| `app/src/Media/StringSource.php` (new) | `ByteSource` over a string (tests, images already in memory) |
| `app/src/Media/ZipDirectoryTooLarge.php` (new) | exception: central directory above the cap |
| `app/src/Media/ZipEntries.php` | reads through a `ByteSource`; directory cap 32 MB |
| `app/src/Media/TypeSniffer.php` | detects through a `ByteSource` |
| `app/src/Media/IncomingFile.php` (new) | a received file on disk: path, name, size, sha256, md5 |
| `app/src/Media/Intake.php` (new) | writes a stream to a file while counting and hashing |
| `app/src/Media/MediaLimits.php` | image memory rule |
| `app/src/Media/MediaProcessor.php` | `process(IncomingFile, stagingDir)` |
| `app/src/Media/ProcessedMedia.php` | gains `md5` |
| `app/src/Media/MediaStore.php` (new), `LocalStore.php` (new) | the storage seam, local implementation |
| `app/src/Media/MediaLibrary.php` | `addStream()`, `add()` as a wrapper, md5 dedupe, store calls |
| `app/src/Schema/SchemaRegistry.php` | `md5` property; `sha256` or `md5` required |
| `app/src/Auth/SafeFetcher.php` | optional sink for the body |
| `app/src/Media/MediaImporter.php` | streams the import |
| `app/src/Media/UploadTickets.php` | `processing` state with a progress mark, ticket kept until done, stale recovery |
| `app/src/Media/UploadController.php` | streams uploads, `ignore_user_abort`, busy answer, status route |
| `public_html/index.php`, `public_html/.htaccess` | `GET /upload/status` |
| `app/templates-system/upload.js` | polls the status when the answer is lost |
| `app/src/Mcp/Tools/MediaTools.php` | `curl -T` hint; `processing` in `check_upload` |
| `docs/media.md`, `docs/configuration.md`, `docs/reference.md` | large files, `max_bytes` for all files |

---

### Task 1: ByteSource with file and string implementations

**Files:**
- Create: `app/src/Media/ByteSource.php`, `app/src/Media/FileSource.php`, `app/src/Media/StringSource.php`
- Test: `tests/Unit/Media/ByteSourceTest.php`

**Interfaces:**
- Produces: `interface ByteSource { public function size(): int; public function read(int $offset, int $length): string; }`.
  `read` returns at most `$length` bytes starting at `$offset`, fewer at the end, `''` past the end; a negative offset
  or length is an `\InvalidArgumentException`. `final class FileSource implements ByteSource { __construct(string $path) }`
  (opens read-only once, `\RuntimeException` if it cannot), `final class StringSource implements ByteSource { __construct(string $bytes) }`.

- [ ] **Step 1: Write the failing tests** — one data provider runs every case against both implementations (the file
  one over a temp file with the same bytes):
  - `test_size` → `size()` of `'abcdef'` is `6`; of `''` is `0`.
  - `test_reads_a_range` → `read(2, 3) === 'cde'`.
  - `test_short_read_at_the_end` → `read(4, 10) === 'ef'`; `read(6, 1) === ''`; `read(100, 1) === ''`.
  - `test_negative_is_refused` → `read(-1, 1)` and `read(0, -1)` throw `\InvalidArgumentException`.
  - `FileSource` only: `test_large_sparse_file_reads_with_bounded_memory` → a 1 GB sparse file (`ftruncate`), read the
    last 16 bytes; `memory_get_peak_usage()` grows by less than 8 MB.
- [ ] **Step 2: Run** `scripts/test --filter ByteSourceTest` → FAIL (classes missing).
- [ ] **Step 3: Implement** the three files. `FileSource` loops `fread` until `$length` bytes or EOF (one `fread` may
  return less).
- [ ] **Step 4: Run** `scripts/test --filter ByteSourceTest` → PASS.
- [ ] **Step 5: Commit** `feat(media): read files through a ranged byte source`.

---

### Task 2: ZipEntries over a ByteSource, with a 32 MB directory cap

**Files:**
- Create: `app/src/Media/ZipDirectoryTooLarge.php`
- Modify: `app/src/Media/ZipEntries.php`
- Test: `tests/Unit/Media/ZipEntriesTest.php`

**Interfaces:**
- Consumes: `ByteSource`, `StringSource`, `FileSource` (Task 1).
- Produces: `ZipEntries::names(ByteSource $s): ?array` and `ZipEntries::read(ByteSource $s, string $name, int $max): ?string`,
  same results as today for the same bytes, plus two that never build the list of names:
  `ZipEntries::readable(ByteSource $s): bool` (the directory can be walked) and
  `ZipEntries::contains(ByteSource $s, string $name): ?bool` (`null` when it cannot be walked).
  `const MAX_DIRECTORY_BYTES = 33_554_432`. A directory above it throws
  `final class ZipDirectoryTooLarge extends \RuntimeException`. `names()` is for tests and small archives only: a
  32 MB directory can hold about 700 000 entries, whose PHP array would take hundreds of MB.

- [ ] **Step 1: Adapt the existing tests and add new ones.** Every existing assertion wraps its bytes in
  `new StringSource(...)` and runs a second time through a temp-file `FileSource` (one helper `sources(string): array`
  in the test). New tests:
  - `test_reads_only_the_tail_and_the_directory` → a counting `ByteSource` test double over a 20 MB stored ZIP
    (`FileFixtures::zipOf(['big.bin' => str_repeat("\0", 20_000_000), 'a.txt' => 'x'], true)`): `names()` returns
    both names and the double records fewer than 1 MB read in total.
  - `test_directory_above_the_cap_throws` → a temp file of 40 000 000 zero bytes (`ftruncate`) followed by a
    hand-built 22-byte end record with `count = 1`, `size = 40_000_000`, `offset = 0`: `names()`, `readable()` and
    `contains()` each throw `ZipDirectoryTooLarge`.
  - `test_many_entries_are_scanned_without_listing_them` → a hand-built archive of 500 000 central headers with
    one-byte names (about 24 MB of directory, written to a temp file): `contains($s, 'x') === false` and
    `readable($s) === true`, with peak memory growing by less than 64 MB.
  - Review Focus 5: `test_end_record_in_comment_and_truncated_through_a_file` → the existing comment and truncated
    cases through `FileSource` give the same names / `null`, with no PHP warning (`set_error_handler` that fails the
    test).
- [ ] **Step 2: Run** `scripts/test --filter ZipEntriesTest` → FAIL.
- [ ] **Step 3: Implement.** `endRecords` reads the last `EOCD_SIZE + MAX_COMMENT + MAX_TRAILING` bytes once and
  searches that window; offsets are translated back to file offsets. `zip64End` reads the locator and the 56-byte
  record with `read`. `directory` throws `ZipDirectoryTooLarge` when `size > MAX_DIRECTORY_BYTES`, else reads the
  directory once into a string. `walk` becomes a generator over that string yielding one entry at a time;
  `names()` collects it, `readable()`, `contains()` and `read()` iterate it without collecting. `read()` reads the
  30-byte local header and then exactly `csize` bytes. Every bound check stays, now against `$s->size()`.
- [ ] **Step 4: Run** `scripts/test --filter ZipEntriesTest` → PASS.
- [ ] **Step 5: Commit** `refactor(media): read ZIP directories through a byte source`.

---

### Task 3: TypeSniffer over a ByteSource

**Files:**
- Modify: `app/src/Media/TypeSniffer.php`
- Test: `tests/Unit/Media/TypeSnifferTest.php`

**Interfaces:**
- Consumes: Task 1, Task 2.
- Produces: `TypeSniffer::detect(ByteSource $s, ?string $fileName): ?string`, `TypeSniffer::finfo(ByteSource $s): ?string`,
  `TypeSniffer::zipBased(?string $mime): bool` (unchanged), `const FINFO_BYTES`. `ZipDirectoryTooLarge` passes through.

- [ ] **Step 1: Adapt and add tests.** Every existing case runs through `StringSource` and a temp-file `FileSource`.
  New:
  - `test_file_and_string_agree` → for each `FileFixtures` type and `ImageFixtures::jpeg(10, 10)`,
    `detect(new FileSource($tmp), $name) === detect(new StringSource($bytes), $name)`.
  - `test_same_as_finfo_on_the_whole_file` → an 8 MiB text file with a NUL byte at 2 MiB, and one with the NUL at
    7.5 MiB: `TypeSniffer::finfo(new FileSource($tmp))` equals `(new \finfo(FILEINFO_MIME_TYPE))->buffer($whole)` in
    both cases (whatever this PHP's libmagic limit is).
- [ ] **Step 2: Run** `scripts/test --filter TypeSnifferTest` → FAIL.
- [ ] **Step 3: Implement.** `finfo` runs `buffer()` on `read(0, FINFO_BYTES)` with `FINFO_BYTES = 7 * 1_048_576`:
  libmagic itself looks at no more than its `bytes_max` (1 MiB in older releases, 7 MiB in newer ones), so a head of
  7 MiB gives the same answer as the whole file on every PHP version; say so in the constant's doc comment. The ZIP
  branch's `str_starts_with($bytes, "PK\x03\x04")` reads 4 bytes and uses `ZipEntries::contains()`/`readable()`
  instead of `names()`. `looksLikeCsv` takes its 50 lines from `read(0, 1_048_576)`.
- [ ] **Step 4: Run** `scripts/test --filter TypeSnifferTest` → PASS.
- [ ] **Step 5: Commit** `refactor(media): detect types through a byte source`.

---

### Task 4: The image memory rule

**Files:**
- Modify: `app/src/Media/MediaLimits.php`
- Test: `tests/Unit/Media/MediaLimitsTest.php`

**Interfaces:**
- Produces: `MediaLimits::imageByteCap(): int` = `config media.max_pixels × 4`;
  `MediaLimits::imageFits(int $fileBytes, int $pixels): bool` and
  `MediaLimits::largestImageFile(int $pixels): int` (the file size that would still fit, for the message).
  Needed memory is `MEMORY_HEADROOM + $pixels × BYTES_PER_PIXEL + max(0, 2 × $fileBytes − FILE_ALLOWANCE)` with
  `const FILE_ALLOWANCE = 20_000_000`: the headroom was measured with files of up to 10 MB (the default
  `max_bytes`), held as a string plus the decoder's copy, so only bytes beyond that are added. It raises
  `memory_limit` like `maxPixels()` does when that is allowed, and answers whether the (possibly raised) limit covers
  it. `memory_limit = -1` always fits.

- [ ] **Step 1: Write the failing tests** with the injected `ini`/`setIni` closures, as the existing tests do:
  - `test_image_byte_cap` → `max_pixels = 25_000_000` gives `100_000_000`.
  - `test_fits_within_memory_limit` → `memory_limit = 512M`, 1 000 000 pixels, 5 MB → `true`.
  - `test_raises_the_limit_when_allowed` → `memory_limit = 64M`, `setIni` succeeds → `true`, and `setIni` was called
    with the needed bytes.
  - `test_does_not_fit_when_the_limit_cannot_be_raised` → `memory_limit = 64M`, `setIni` fails, 4 000 000 pixels,
    50 MB → `false`.
  - `test_unlimited` → `memory_limit = -1` → `true`.
  - `test_nothing_accepted_today_is_refused` → for `memory_limit` of 128M, 256M and 512M with a failing `setIni`:
    `imageFits(10_000_000, maxPixels())` is `true` (a 10 MB file at today's largest pixel count still fits).
  - `test_largest_image_file` → `imageFits(largestImageFile($p), $p)` is `true` and
    `imageFits(largestImageFile($p) + 1_000_000, $p)` is `false`, for a limit that cannot be raised.
- [ ] **Step 2: Run** `scripts/test --filter MediaLimitsTest` → FAIL.
- [ ] **Step 3: Implement** both methods next to `maxPixels()`, sharing its raise-and-reread logic (extract a private
  `ensureMemory(int $needed): int`).
- [ ] **Step 4: Run** `scripts/test --filter MediaLimitsTest` → PASS.
- [ ] **Step 5: Commit** `feat(media): bound the memory an image may take`.

---

### Task 5: Streamed intake and a file-based MediaProcessor

**Files:**
- Create: `app/src/Media/IncomingFile.php`, `app/src/Media/Intake.php`
- Modify: `app/src/Media/MediaProcessor.php`, `app/src/Media/ProcessedMedia.php`
- Test: `tests/Unit/Media/IntakeTest.php`, `tests/Integration/Media/MediaProcessorTest.php`

**Interfaces:**
- Consumes: Tasks 1–4.
- Produces:
  - `final readonly class IncomingFile { __construct(public string $path, public ?string $name, public int $size, public string $sha256, public string $md5) }`.
  - `Intake::write(StreamInterface $body, string $path, int $maxBytes, ?int $declaredBytes = null, ?\Closure $onProgress = null): array{size:int, sha256:string, md5:string}`
    — copies in 1 MiB chunks with `hash_init('sha256')` and `hash_init('md5')` updated per chunk; above `$maxBytes`
    deletes the file and throws `MediaRejected('too_large', <today's tooLarge message>)`; when `$declaredBytes` is
    given and the bytes written differ from it, deletes the file and throws
    `MediaRejected('empty', 'The file did not arrive completely. Please try again.')` (today's text for a partial
    multipart upload); a failed write deletes the file and throws
    `\RuntimeException('Could not write the upload to disk')`. `$onProgress` is called with no arguments at most once
    every 30 seconds while bytes arrive (Task 9 uses it to keep the ticket's processing mark fresh).
  - `process()` **consumes** the incoming file: it is renamed to its final name (listed downloads, attachments,
    animated GIFs) or deleted (re-encoded images), also when processing fails. After `process()` the staging folder
    holds only files that belong in the media folder.
  - `MediaProcessor::process(IncomingFile $in, string $stagingDir): ProcessedMedia` (replaces the string version).
    `ProcessedMedia` gains `public string $md5` after `$sha256` (both of the received file).
  - `MediaRejected('too_many_entries', 'This archive lists too many files to check (its directory is over 32 MB).')`
    when `ZipDirectoryTooLarge` is thrown.

- [ ] **Step 1: Write the failing tests.**
  - `IntakeTest`: `test_writes_and_hashes` (size, `hash('sha256')`, `hash('md5')` of the bytes, file content equal);
    `test_body_above_the_limit` (Review Focus 1: a stream of `max + 1` bytes → `too_large`, file gone);
    `test_body_shorter_than_declared` (Review Focus 1: 100 bytes with `declaredBytes = 200` → `empty` with the
    "did not arrive completely" text, file gone); `test_body_longer_than_declared` (same refusal);
    `test_empty_body` (size 0, file exists, hashes of `''`); `test_unwritable_target` (Review Focus 2: a target whose
    parent is a regular file, so it fails for root too → `\RuntimeException`, nothing left);
    `test_progress_is_reported_sparingly` (an injected clock closure advancing 31 s per chunk → `onProgress` called
    once per chunk; advancing 1 s per chunk over 10 chunks → never).
  - `MediaProcessorTest`: change the helper that calls `process($bytes, ...)` to write the bytes to a temp file and
    pass an `IncomingFile`; every existing test then passes unchanged in meaning. New:
    - `test_non_image_is_moved_not_read` → a 50 MB PDF (header + `ftruncate`): stored in staging under its slug,
      the incoming file gone, peak memory growing by less than 16 MB.
    - `test_image_leaves_only_its_outputs` → after a JPEG, the staging folder holds exactly `original.jpg` and its
      variants; after a rejected image, nothing of the incoming file.
    - `test_image_above_the_byte_cap_is_refused_before_reading` → `max_pixels = 1_000_000`, a valid 10×10 PNG padded
      with a 5 MB ancillary chunk: `too_large`, message names `4 MB`.
    - `test_image_not_fitting_memory_is_refused` → `MediaLimits` with injected `memory_limit = 128M` and failing
      `setIni`, a 100×100 PNG padded to 40 MB (pixels far under `maxPixels()`, bytes under `imageByteCap()`):
      `too_large`, and the message names the size that would fit.
    - Review Focus 4: `test_jpeg_named_pdf_is_an_image` → JPEG bytes named `photo.pdf` → stored as
      `original.jpg` with variants; `test_pdf_named_jpg_is_a_pdf` → `%PDF-` bytes named `x.jpg` → `x.pdf`.
    - `test_zip_directory_too_large` → `too_many_entries`.
    - `test_md5_recorded` → `ProcessedMedia::$md5 === hash('md5', $bytes)`.
- [ ] **Step 2: Run** `scripts/test --filter 'IntakeTest|MediaProcessorTest'` → FAIL.
- [ ] **Step 3: Implement.** `process`: empty → `empty`; size above `maxBytes()` → `too_large` (today's text);
  listed download → `rename` the file into the staging dir as `<slug>.<ext>`; otherwise `detect` on a `FileSource`.
  Attachments: `rename` as `<slug>.<ext>`. Images: size above `imageByteCap()` → `too_large`
  (`'This image file is %s; images can be at most %s.'`); `getimagesize($in->path)` for the header (replaces
  `getimagesizefromstring`), `checkPixels`; `imageFits()` false → `too_large`
  (`'This image needs more memory than the server allows; the largest image file that fits is about %s.'`, from
  `largestImageFile()`); then `file_get_contents` and today's GIF/re-encode code, the animated GIF by `rename`
  instead of a write. A `finally` removes the incoming file if it still exists. `Intake` takes an optional clock
  closure (default `time(...)`) for the 30-second pacing. `webpHasChunk` and
  `isAnimatedGif` keep working on the bytes (images only).
- [ ] **Step 4: Run** `scripts/test --filter 'IntakeTest|MediaProcessorTest'` → PASS.
- [ ] **Step 5: Commit** `feat(media): process uploads from a streamed file`.

---

### Task 6: MediaLibrary streams, records md5 and dedupes on one rule

**Files:**
- Modify: `app/src/Media/MediaLibrary.php`, `app/src/Schema/SchemaRegistry.php`
- Test: `tests/Integration/Media/MediaLibraryTest.php`, `tests/Integration/Media/MediaLifecycleTest.php`,
  `tests/Unit/Schema/SchemaRegistryTest.php`

**Interfaces:**
- Consumes: Task 5.
- Produces:
  - `MediaLibrary::addStream(Actor $a, StreamInterface $body, ?string $fileName, string $alt, ?string $caption = null, string $source = 'upload', ?string $sourceHost = null): AddResult`
    with two more optional parameters at the end, `?int $declaredBytes = null, ?\Closure $onProgress = null`, passed
    to `Intake::write`. It creates the staging folder (tier from the name, as today), writes the body to
    `<staging>/.incoming` (never served: `media/.htaccess` answers 404 for dot paths), builds the `IncomingFile`,
    processes, then the locked part as today.
  - `MediaLibrary::add(...)` keeps its signature and calls `addStream(Stream::create($bytes), ...)`.
  - Entries gain `'md5'`. Schema: `md5` string property; required `['file','mime','bytes','alt']` plus
    `anyOf: [{required: ['sha256']}, {required: ['md5']}]`.
  - Duplicate rule (private `matches(array $data, string $sha256, string $md5): bool`): equal `sha256` when the entry
    has one, else equal `md5`. (The spec's "size and" is dropped on purpose: an entry's `bytes` is the stored
    original's size, which differs from the upload for images; the check runs before dedupe, so a crafted MD5
    collision can only make an upload resolve to an already-checked file.)

- [ ] **Step 1: Write the failing tests.**
  - `test_entry_records_md5` → `add()` of a PNG → entry has `md5 === hash('md5', bytes)` and `sha256`.
  - `test_dedupe_by_md5_when_entry_has_no_sha256` → write an entry version by hand without `sha256` (as part 3's
    direct uploads will), then `add()` the same bytes → `deduplicated: true`, same id.
  - `test_schema_requires_one_hash` → validating media data with only `md5`, only `sha256`, both → valid; neither →
    invalid.
  - `test_add_stream_large_attachment` → `max_bytes = 60_000_000`, a 50 MB PDF (header + `ftruncate`) via
    `addStream` from a file stream → stored; peak memory grows by less than 16 MB.
  - `test_image_folder_holds_only_its_files` → after `add()` of a JPEG, `public_html/media/<id>/` lists exactly
    `original.jpg` and the variants (no `.incoming`).
- [ ] **Step 2: Run** `scripts/test --filter 'MediaLibraryTest|MediaLifecycleTest|SchemaRegistry'` → FAIL.
- [ ] **Step 3: Implement** as in Interfaces.
- [ ] **Step 4: Run** the same filter, then the whole suite `scripts/test` → PASS.
- [ ] **Step 5: Commit** `feat(media): stream uploads into the library and record md5`.

---

### Task 7: The MediaStore seam with a local implementation

**Files:**
- Create: `app/src/Media/MediaStore.php`, `app/src/Media/LocalStore.php`, `app/src/Media/MediaTier.php`
- Modify: `app/src/Media/MediaLibrary.php`, `app/src/App.php`
- Test: `tests/Integration/Media/LocalStoreTest.php`; existing library tests

**Interfaces:**
- Consumes: Task 6.
- Produces:
  - `enum MediaTier: string { case Public = 'public'; case Private = 'private'; }`
  - `interface MediaStore {`
    `public function put(string $id, MediaTier $tier, string $stagingDir): void;` (moves the folder into place)
    `public function exists(string $id): bool;` (anything at all stored under the id, in either tier: today's
    `file_exists` in `idTaken`, so a purged id is never reused)
    `public function tierOf(string $id): ?MediaTier;` (where the id's folder is, null when nowhere: today's `folderOf`)
    `public function remove(string $id): void;` (both tiers; throws `\RuntimeException` if anything remains)
    `public function stored(): array;` (`array<string, int>`: every stored media id => unix time of its folder, as
    the sweep's folder scan reads today; part 2 decides how often an S3 store may be asked)
    `}`
  - `final class LocalStore implements MediaStore { __construct(Paths $p) }` — today's `rename`, `folderOf`,
    `Fs::removeTree` and folder scan, moved out of `MediaLibrary`.
  - `MediaLibrary`'s constructor takes `MediaStore $store` after `Paths $p`; `App::boot` passes `new LocalStore($p)`.
    Staging creation and `clearStaleStaging` stay in `MediaLibrary` (staging is local in every mode).

- [ ] **Step 1: Write `LocalStoreTest`** (contract tests, written so part 2 can reuse them with an S3 store):
  `test_put_then_tier`, `test_put_private`, `test_exists_for_a_stray_file_at_an_id`, `test_remove_both_tiers`,
  `test_remove_unknown_is_a_no_op`, `test_stored_lists_ids_of_both_tiers_with_times_and_skips_staging_and_links`,
  `test_put_failure_leaves_nothing` (target exists as a file → exception,
  staging intact for the caller to remove).
- [ ] **Step 2: Run** `scripts/test --filter LocalStoreTest` → FAIL.
- [ ] **Step 3: Implement** `LocalStore`, then switch `MediaLibrary` (`add`'s move, `folderOf`/`idTaken`/
  `findDuplicate`'s "still stored", `purge`, `sweepAbandoned`) to the store. `sweepAbandoned` iterates `stored()` and
  keeps its rules (`referenced`, `abandoned()` with the entry's time or, without an entry, the stored time).
  Behaviour is unchanged.
- [ ] **Step 4: Run** `scripts/test` (whole suite) → PASS.
- [ ] **Step 5: Commit** `refactor(media): move media file handling behind a store`.

---

### Task 8: Streamed uploads and imports

**Files:**
- Modify: `app/src/Media/UploadController.php`, `app/src/Auth/SafeFetcher.php`, `app/src/Media/MediaImporter.php`
- Test: `tests/Integration/Media/UploadControllerTest.php`, `tests/Integration/Media/MediaImporterTest.php`,
  `tests/Integration/Auth/SafeFetcherTest.php`

**Interfaces:**
- Consumes: Task 6 (`addStream` with `$declaredBytes`).
- Produces:
  - `receive()` streams the raw body, or the multipart file's stream, into `addStream`; `rawBytes()` and
    `readLimited()` go. The declared `Content-Length` is passed as `$declaredBytes` for a raw body (a multipart
    file's completeness is PHP's `UPLOAD_ERR_PARTIAL`, handled as today). The early `too_large` on a declared length
    above the limit stays.
  - `SafeFetcher::get(string $url, int $maxBytes, int $timeoutSeconds, bool $allowHttp = false, int $maxRedirects = self::MAX_REDIRECTS, $sink = null): FetchResult`
    — with a writable stream resource as `$sink`, the transport writes the final response's chunks to it and
    `body` is `''`; the size limit counts bytes written; a redirect response's body is never written to the sink. The
    transport's options array gains `'sink'`; a test transport that returns a `body` has it written to the sink by
    `get()`. The curl transport uses `CURLOPT_MAXFILESIZE_LARGE` (the plain option overflows above 2 GB).
  - `MediaImporter::import` fetches into `fopen('php://temp/maxmemory:1048576', 'w+')`, rewinds and calls
    `addStream`. Its timeout becomes `MediaImporter::timeoutFor(int $maxBytes): int` =
    `min(600, 15 + intdiv($maxBytes, 2_000_000))` seconds (15 s plus 1 s per 2 MB, at most 10 minutes; 20 s at the
    default `max_bytes`).

- [ ] **Step 1: Write the failing tests.**
  - Controller: `test_raw_upload_streams` (a 50 MB PDF, header + `ftruncate`, as the request body from a file stream
    with `max_bytes = 60_000_000` → 201, peak memory growing by less than 16 MB);
    `test_short_body_is_refused` (Review Focus 1: `Content-Length: 2000`, 1000 bytes of a valid PDF → 422 `empty`
    with the "did not arrive completely" text, no entry, attempt counted); `test_multipart_upload_streams` (the same
    file as an `UploadedFile` → 201).
  - Fetcher: `test_sink_receives_the_body_and_counts_the_limit` (body in the sink, `body === ''`; a body above
    `maxBytes` → `FetchRefused::TOO_LARGE`); `test_redirect_body_is_not_written_to_the_sink`.
  - Importer: `test_import_streams_to_disk` (fake transport returning a 30 MB PDF with `max_bytes = 40_000_000` →
    stored); `test_timeout_scales_with_the_limit` (`timeoutFor(10_000_000) === 20`, `timeoutFor(2_000_000_000) === 600`).
- [ ] **Step 2: Run** `scripts/test --filter 'UploadController|MediaImporter|SafeFetcher'` → FAIL.
- [ ] **Step 3: Implement** as in Interfaces.
- [ ] **Step 4: Run** the filter, then `scripts/test` → PASS.
- [ ] **Step 5: Commit** `feat(media): stream uploads and imports to disk`.

---

### Task 9: The processing state and the status route

**Files:**
- Modify: `app/src/Media/UploadTickets.php`, `app/src/Media/UploadController.php`, `app/src/Mcp/Tools/MediaTools.php`,
  `public_html/index.php`, `public_html/.htaccess`, `app/templates-system/upload.js`
- Test: `tests/Integration/Media/UploadTicketsTest.php`, `tests/Integration/Media/UploadControllerTest.php`,
  `tests/Integration/Mcp/MediaToolsTest.php`, `tests/Http/HtaccessTest.php`

**Interfaces:**
- Consumes: Task 8; `addStream`'s `$onProgress`.
- Produces:
  - `const UploadTickets::PROCESSING_TIMEOUT = 900` (seconds without progress).
  - `UploadTickets::claim(string $ticket): array|string|null` — in one `AuthStore::update` of the ticket (no longer
    `take`): unknown, expired or used up → `null`; `processing_at` younger than `PROCESSING_TIMEOUT` → the string
    `'processing'`; `processing_at` older → that attempt counts as failed (`attempts_left − 1`, reason
    `server_error` on the upload record), then as below if an attempt remains, else `null`; otherwise sets
    `processing_at = now` on the ticket, `status: processing` and `processing_at` on the upload record, and returns
    the data as today. While claimed, the ticket record is written with a lifetime of at least
    `PROCESSING_TIMEOUT` (its `expires_at` field, which `giveBack` uses, is unchanged).
  - `UploadTickets::progress(string $ticket): void` — refreshes `processing_at` on the ticket and the upload record
    (and the ticket's lifetime); the controller passes it as `$onProgress`.
  - `giveBack()` removes `processing_at`; `complete(string $ticket, string $uploadId, string $mediaId, array $warnings)`
    also rewrites the ticket as used (`attempts_left: 0`, no `processing_at`) with its remaining lifetime, so
    `uploadIdOf` still answers.
  - `UploadTickets::status()` adds `'processing'` (with `attempts_left`): the upload record says processing and its
    `processing_at` is younger than `PROCESSING_TIMEOUT`. Older reads as `rejected` with reason `server_error` and
    `attempts_left − 1` (or `expired`, by the existing rules, when the link's time is over).
  - `UploadTickets::uploadIdOf(string $ticket): ?string` — from the raw ticket record, also when used up.
  - `GET /upload/status?t=<ticket>` → 200 JSON of `status()` with `Cache-Control: no-store`; 410 JSON
    `{status: 'expired'}` for an unknown ticket. Rewrite rule `^upload/status$` → `index.php` next to `^upload$`.
  - `POST /upload` when `claim` returns `'processing'` → `409` JSON
    `{status: 'processing', message: 'This file is still being checked.'}` (HTML: the same text on
    `upload-done.html.twig`, no attempt used).
  - `receive()` calls `ignore_user_abort(true)` right after a successful claim.
  - `check_upload` maps `processing` to `can_retry: false`,
    `message: 'The file has arrived and is being checked. Call check_upload again shortly.'`.
  - `upload.js`: when the POST ends in a network error, a timeout or a 502/503/504, it polls
    `GET /upload/status?t=…` every 3 s instead of calling `failed()`: `done` → as a 201; `rejected` → as a 422 (the
    message for a reason comes from the status's `reason`, with a generic text when the page has none);
    `processing` → keep polling, up to 20 minutes; `waiting` twice in a row, `expired`, or a failed status request
    three times in a row → today's `failed()`. A `409 processing` answer to the POST starts the same polling.

- [ ] **Step 1: Write the failing tests.**
  - Tickets: `test_claim_marks_processing`; `test_second_claim_while_processing` (Review Focus 3: `'processing'`,
    no attempt used); `test_progress_keeps_a_slow_upload_alive` (clock + 800 s, `progress()`, clock + 800 s →
    still `'processing'`); `test_stale_processing_is_a_failed_attempt` (clock + 901 s without progress → claim
    succeeds with one attempt fewer; the status before it reads `rejected` / `server_error`);
    `test_stale_processing_on_the_last_attempt` (→ `null`, status `rejected` with 0 attempts);
    `test_ticket_outlives_its_link_time_while_processing` (issued, clock + 890 s, claim, clock + 600 s → still
    `'processing'`, not gone); `test_ticket_readable_after_done` (`uploadIdOf` answers; `claim` gives `null`).
  - Controller: `test_second_post_while_processing_is_409` (ticket claimed directly, then POST → 409, no entry);
    `test_status_route` (`waiting`; after an upload `done` with `media_id`; after a rejection `rejected` with the
    reason and attempts left); `test_status_unknown_ticket_is_410`.
  - MCP: `test_check_upload_processing`.
  - HTTP: `HtaccessTest::test_upload_status_reaches_php`.
- [ ] **Step 2: Run** `scripts/test --filter 'UploadTickets|UploadController|MediaTools'` → FAIL.
- [ ] **Step 3: Implement** as in Interfaces; every existing caller of `complete()` gets the ticket argument.
- [ ] **Step 4: Run** the filter, then `scripts/test` and `scripts/test-http` → PASS. Then check the page by hand
  once: start the site locally (see `docs/getting-started.md`), upload a file with the browser's network set to offline right
  after the progress bar fills → the page ends on "Uploaded" through polling.
- [ ] **Step 5: Commit** `feat(media): keep an upload's outcome when the connection drops`.

---

### Task 10: Agent hint and docs

**Files:**
- Modify: `app/src/Mcp/Tools/MediaTools.php`, `docs/media.md`, `docs/configuration.md`, `docs/reference.md`
- Test: `tests/Integration/Mcp/MediaToolsTest.php`

**Interfaces:**
- Produces: the `upload_hint` text
  `If you can read the file yourself: curl -T <file> -X POST -H "Content-Type: application/octet-stream" -H "X-File-Name: <the file's name, percent-encoded>" "<url>". The answer is JSON; if the connection drops, call check_upload. Otherwise give the user the url.`
  (plus today's listed-extension sentence). `-T` streams the file; `--data-binary @file` reads it into memory whole.

- [ ] **Step 1: Update the hint test** to expect `curl -T` and `-X POST`, and assert `--data-binary` is absent.
- [ ] **Step 2: Run** `scripts/test --filter MediaToolsTest` → FAIL.
- [ ] **Step 3: Implement** the hint. Docs: `media.md` — uploads are streamed to disk, `max_bytes` is the one limit
  for every file (raise PHP's `upload_max_filesize`/`post_max_size` with it), images are also bounded by `max_pixels`
  and the image memory rule, archives with a directory over 32 MB are refused, an upload cut off on the way is
  refused, large imports get up to 10 minutes; `configuration.md` — the `max_bytes` row says "every file";
  `reference.md` — `GET /upload/status`, the `processing` status.
- [ ] **Step 4: Run** `scripts/test` → PASS.
- [ ] **Step 5: Commit** `docs(media): describe streamed uploads and the curl -T hint`.
