# S3 media, part 3: `direct` mode Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a site take every upload straight into its bucket through a short-lived signed link (files up to
5 GB, nothing through PHP), check and process the file where it lies, serve public media from the bucket's own public
address and listed downloads through signed links.

**Architecture:** The `Bucket` seam gains `copy`, a signed GET (the library's) and a signed PUT (our own Signature V4,
which pins size and type). `ObjectSource` lets the existing content checks read parts of an object. `MediaProcessor`
is split into `check` and `finish`, reading an `Upload` and writing to a `MediaSink`, so the same code serves a staged
file and an object under `incoming/`. `MediaLibrary::addObject` is the direct twin of `addStream`; a
`DirectUploadController` adds the two new endpoints; the serving controllers answer with redirects.

**Tech Stack:** PHP 8.3+, `async-aws/s3` ^3.5, PHPUnit 12, RustFS 1.0.7 for `scripts/test-s3`. Tests: `scripts/test`,
`scripts/test-http`, `scripts/test-s3`, `scripts/lint`.

**Spec:** `docs/superpowers/specs/2026-12-12-s3-media-storage-design.md` (Build order, step 3). Read its sections
"Config", "Bucket layout", "Storage seam", "Content checks on parts of a file", "Uploads: one flow for every file"
(all of it), "Serving", "Purge and sweep", "Health", "S3 client" (spike finding 5) and "Known limitations".

## Global Constraints

- A site without `media.storage`, and a site in `server` mode, behave exactly as before this part. The only new S3
  request a `server` site makes is one listing of `<prefix>incoming/` in the daily sweep.
- **One path per mode.** With `driver: s3` and `access: direct`, `POST /upload?t=…` never accepts a file. In every
  other mode `/upload/direct` and `/upload/complete` answer 404 and no link is ever signed.
- `access: direct` with `driver: local` is "configured, not switched": uploads still go through PHP to local disk.
  `StorageConfig::isDirect()` is true only with `driver: s3`.
- **Check before anything else.** A direct upload becomes media only after the same content check a PHP upload gets,
  and the check runs before the duplicate lookup.
- **Nothing of a direct upload touches the server's disk** (the empty folder that reserves the id aside), and no file
  other than an image is read whole: non-images are copied inside S3. The one exception is an object whose ETag is
  not an MD5, which is streamed once through the hash functions, never held.
- `incoming/` objects are written as `application/octet-stream`, are never linked, never served, and the object of an
  upload is deleted in every outcome of `complete`: stored, duplicate, refused, or failed.
- The secret key never appears in a message, a log line, an exception, a health result, an agent answer or a test's
  output. The access key id appears only inside a signed link (`X-Amz-Credential`), where S3 requires it.
- AsyncAws and Symfony HttpClient classes are named only in `app/src/Media/S3/AsyncAwsBucket.php` (and its tests).
- Exact values: the signed PUT link lives `clamp(ceil(size / 1_000_000), 900, 43200)` seconds and signs
  `content-length`, `content-type: application/octet-stream` and `host`; the signed GET link lives 300 seconds;
  `/media/…` redirects carry `Cache-Control: public, max-age=3600`; `media.max_bytes` is at most `5_000_000_000` in
  `direct` mode; an object of at most 8 MiB is read in one request; `incoming/` objects older than 1 day are swept.
- Objects keep part 2's headers (`Bucket::CACHE_CONTROL`, the catalogue `Content-Type`, `attachment` except inline
  images; listed downloads `application/octet-stream` with `attachment; filename="<name>"`), also when copied.
- Every existing test keeps passing; where a signature changes, the test is adapted, not dropped.
- Commit messages follow `.claude/skills/commit-messages`; end each with the attribution line the session gives.
- `scripts/lint` before each commit: it fails at cyclomatic complexity 20 and must report no warning (threshold 14).
- Tests that need a real S3 server live in `tests/S3/` and skip unless `CHATCMS_S3_ENDPOINT` is set. Everything else
  uses `tests/Support/FakeBucket.php`. Never touch the developer's `data/`, `app/config.php` or the `web` service.

## Review Focus

1. **A client that does the three steps wrong**: `complete` before the PUT finished or without step 1, `complete`
   twice at once, a second step 1 while the first file is still going up, a PUT that arrives after `complete`.
   Expected: a clear reason (`not_uploaded`, "still processing"), one attempt spent per real `complete`, never two
   objects under one ticket, and a late object swept within a day (Tasks 6, 8, 11).
2. **A name that lies about the content, in `direct` mode**: an image named `x.pdf` (falls under the image rule), a
   PDF named `report.docx` (stored as `report.pdf`), a file with no name (accepted by content), a name ending in a
   listed download extension (private tier whatever it holds, never the public bucket) (Tasks 4, 7).
3. **The bucket fails in the middle of `complete`** (the copy, or the second of three image files): no entry, no
   object left under the new id, the incoming object deleted, the reserved id released, the attempt given back as
   `storage_error` naming the S3 code (Tasks 5, 7, 8).
4. **A hostile image sent directly**: a small header with padding above `max_pixels × 4` bytes is refused before
   anything but its opening bytes is fetched; a pixel bomb is refused from the header; a JPEG whose size is not in
   the opening 7 MiB is refused as `corrupt`, not downloaded whole (Tasks 4, 5).
5. **A misconfigured bucket shows itself**: no CORS rule (the browser's PUT fails without a status) gives the upload
   page a message that points to the health check and costs no attempt, and `s3_cors` fails; a bucket whose
   `incoming/` is public makes `s3_private` fail (Tasks 9, 11).

---

## File Structure

| File | Responsibility |
|---|---|
| `app/src/Media/S3/StorageConfig.php`, `app/src/Config.php`, `app/src/Media/MediaLimits.php` | `access: direct`, `private_bucket`, the 5 GB cap, bucket addresses |
| `app/src/Media/S3/SignedUrl.php` (new) | Signature V4 for one presigned link, no library |
| `app/src/Media/S3/Bucket.php`, `AsyncAwsBucket.php`, `tests/Support/FakeBucket.php` | `name`, `copy`, `signedGet`, `signedPut` |
| `app/src/Media/S3/ObjectSource.php` (new) | `ByteSource` on an object: whole when small, ranges with a small cache |
| `app/src/Media/Upload.php`, `MediaSink.php`, `StagingSink.php`, `CheckedUpload.php` (new) | what the processor reads and where it writes |
| `app/src/Media/MediaProcessor.php`, `IncomingFile.php`, `ProcessedMedia.php` | `check` + `finish`; `process` stays for staged files |
| `app/src/Media/S3/IncomingObject.php` (new) | an `Upload` lying under `incoming/` |
| `app/src/Media/S3/S3Store.php` | second bucket, `incoming/`, adopt, the bucket sink, signed GET, incoming sweep |
| `app/src/Media/UploadTickets.php` | the ticket's one pending upload; the link extended to the PUT's expiry |
| `app/src/Media/MediaLibrary.php` | `addObject`; the duplicate rule with a missing `sha256` |
| `app/src/Media/DirectUploadController.php`, `UploadAnswers.php` (new), `UploadController.php` | `/upload/direct`, `/upload/complete`, the refusal of `/upload` |
| `app/templates-system/upload.js`, `upload.html.twig`, `app/src/Auth/Http/{Html,SecurityHeaders}.php` | the page's three steps, `connect-src` |
| `app/src/Mcp/Tools/MediaTools.php` | the three-step hint |
| `app/src/Media/MediaController.php`, `FileDownloadController.php` | redirects in `direct` mode |
| `app/src/Ops/Cleanup.php`, `app/src/Ops/Health/{StorageChecks,HttpProbes}.php` | incoming sweep; `s3_private`, `s3_cors`, `s3_public` for `direct` |
| `scripts/test-s3`, `tests/S3/DirectModeTest.php` (new) | a second bucket, a public prefix, CORS; a whole site |
| `docs/*.md`, `app/config.example.php` | docs |

---

### Task 1: Config: `access: direct` and `private_bucket`

**Files:**
- Modify: `app/src/Media/S3/StorageConfig.php`, `app/src/Config.php`, `app/src/Media/MediaLimits.php`
- Test: `tests/Unit/Media/S3/StorageConfigTest.php` (or where part 2 put its tests), `tests/Unit/ConfigTest.php`,
  `tests/Unit/Media/MediaLimitsTest.php`

**Interfaces:**
- Produces, on `StorageConfig` (two new constructor parameters at the end, so existing `new StorageConfig(...)`
  calls keep working): `public string $access = 'server'`, `public ?string $privateBucket = null`, and
  - `isDirect(): bool` — `driver === 's3' && access === 'direct'`;
  - `incomingBucket(): string` — `privateBucket ?? bucket`;
  - `bucketOrigin(string $bucket): string` — `path_style`: the endpoint; else `scheme://<bucket>.<endpoint host>[:port]`;
  - `objectUrl(string $bucket, string $key): string` — `path_style`: `<endpoint>/<bucket>/<key>`; else
    `<bucketOrigin>/<key>`. Keys are used as they are (ours hold only `[a-z0-9_./-]`).
- Produces, on `Config`: `uploadOrigins(): list<string>` — `[storage->bucketOrigin(storage->incomingBucket())]` when
  `storage?->isDirect()`, else `[]`.
- `MediaLimits::maxBytes()`: with `isDirect()`, `media.max_bytes` as configured (PHP's `post_max_size` and
  `upload_max_filesize` do not apply: no file comes through PHP).

Validation (`SchemaError`, messages in the style of the existing ones, never echoing a key's value):
- `access` is `server` or `direct` (the "not available yet" messages go).
- `direct` needs `public_url`: `Config: media.storage.public_url is required with access 'direct': the public
  address of the bucket (with the prefix)`.
- `private_bucket`: bucket naming as `bucket`; refused with `access: server` (`…private_bucket is only for access
  'direct': with 'server' nothing in the bucket is public`); refused when equal to `bucket`.
- In `Config::fromFile`, after both sections are read: `access: direct` and `media.max_bytes > 5_000_000_000` →
  `Config: media.max_bytes can be at most 5000000000 (5 GB) with media.storage.access 'direct'`. This holds with
  `driver: local` too, so the switch to `s3` cannot fail on it.

- [ ] **Step 1: Tests.** `test_direct_needs_a_public_url`, `test_private_bucket_only_with_direct`,
  `test_private_bucket_differs_from_bucket`, `test_direct_caps_max_bytes_at_5_gb` (5_000_000_000 accepted,
  5_000_000_001 refused, and refused with `driver: local` too), `test_is_direct_needs_driver_s3`,
  `test_object_url` (path style `https://s3.example.com/b/incoming/x`; virtual host
  `https://b.s3.example.com/incoming/x`; `http://127.0.0.1:19000/b/k` with a port),
  `test_incoming_bucket_is_the_private_one_when_set`, `test_upload_origins` (`[]` for `server`, for no storage and
  for `direct` with `driver: local`), `test_no_message_shows_a_key` extended to the new messages;
  `MediaLimitsTest::test_direct_ignores_php_upload_limits` (ini 2M, `max_bytes` 3 GB → 3 GB; `server` → 2 MB).
- [ ] **Step 2: Run** `scripts/test --filter 'StorageConfig|ConfigTest|MediaLimitsTest'` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(config): accept direct access and a private bucket for media storage`.

---

### Task 2: The `Bucket` seam: copy and signed links

**Files:**
- Create: `app/src/Media/S3/SignedUrl.php`, `tests/Unit/Media/S3/SignedUrlTest.php`
- Modify: `app/src/Media/S3/Bucket.php`, `app/src/Media/S3/AsyncAwsBucket.php`, `tests/Support/FakeBucket.php`,
  `tests/Support/BucketContract.php`, `tests/Unit/Media/S3/FakeBucketTest.php`, `tests/S3/AsyncAwsBucketTest.php`,
  `scripts/test-s3`

**Interfaces:**
- Consumes: `StorageConfig::objectUrl`, `bucketOrigin` (Task 1).
- Produces:
  - `SignedUrl::presign(string $method, string $url, array $headers, string $region, #[\SensitiveParameter] string
    $accessKey, #[\SensitiveParameter] string $secretKey, int $ttl, int $now): string` — `$url` without a query;
    `$headers` are the extra headers to sign (lower-case name => value), `host` is added from the URL (with the port
    when it is not the scheme's default); payload `UNSIGNED-PAYLOAD`; service `s3`. Returns the URL with the
    `X-Amz-*` query, `X-Amz-Signature` last.
  - `Bucket::name(): string`.
  - `Bucket::copy(string $fromBucket, string $fromKey, string $key, int $size, string $contentType, ?string
    $disposition = null): void` — CopyObject into this bucket with `MetadataDirective: REPLACE`, the given type and
    disposition and `CACHE_CONTROL`; idle timeout `60 + intdiv($size, 8_000_000)` seconds; afterwards the target is
    HEADed and must have `$size`, else `StorageError('copy_failed')` (CopyObject can answer 200 with an error in the
    body). A missing source is `StorageError('NoSuchKey')`.
  - `Bucket::signedGet(string $key, int $ttl): string` — the library's presign, no `response-*` overrides.
  - `Bucket::signedPut(string $key, int $size, int $ttl): string` — `SignedUrl::presign('PUT',
    objectUrl(name, key), ['content-length' => (string) $size, 'content-type' => 'application/octet-stream'], …)`.
  - `AsyncAwsBucket::__construct(StorageConfig $c, ?HttpClientInterface $http = null, ?\Closure $clock = null,
    ?string $bucket = null)` — `$bucket` overrides `$c->bucket` (the private bucket).
  - `FakeBucket::__construct(string $name = 'fake')`, `public array $peers = []` (name => `FakeBucket`, the buckets
    `copy` may read from; itself always), `public array $signed = []` (every signed link: `['method', 'key', 'size',
    'ttl']`). Its links are `https://fake.invalid/<name>/<key>?method=<GET|PUT>&size=<n>&ttl=<n>`.
    `copy` checks `failOn('copy', $key)` like the other calls. Its ETag stays the quoted MD5 of the body;
    `public ?string $etagOverride = null` replaces it (for the non-MD5 case of Task 5).

- [ ] **Step 1: `SignedUrlTest`**, with AWS's documented example keys (not secrets: `AKIAIOSFODNN7EXAMPLE`,
  `wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY`), region `us-east-1`, `$now` = 2013-05-24T00:00:00Z:
  - `test_matches_the_aws_documented_vector` → `presign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt',
    [], …, 86400, $now)` ends in
    `X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404`.
  - `test_signs_size_and_type_of_a_put` → `presign('PUT',
    'https://examplebucket.s3.amazonaws.com/incoming/0123456789abcdef0123456789abcdef/fedcba9876543210fedcba9876543210',
    ['content-length' => '812345678', 'content-type' => 'application/octet-stream'], …, 3600, $now)` has the query
    `X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20130524T000000Z&X-Amz-Expires=3600&X-Amz-SignedHeaders=content-length%3Bcontent-type%3Bhost&X-Amz-Signature=6549281d178cabfc060b1c8359fda8dbe9d948010ec3196b9a29c5b3595e15a9`.
  - `test_host_keeps_a_non_default_port` (`http://127.0.0.1:19000/b/k` signs `host:127.0.0.1:19000`: the signature
    differs from the same URL without the port); `test_the_secret_is_not_in_the_link`.
- [ ] **Step 2: `BucketContract`** (runs against the fake and, in `tests/S3`, the real bucket):
  `test_copy_replaces_type_and_disposition`, `test_copy_of_a_missing_object_fails` (`NoSuchKey`),
  `test_copy_from_another_bucket` (skipped on a real server without `CHATCMS_S3_PRIVATE_BUCKET`),
  `test_name`. `FakeBucketTest`: links recorded in `$signed`; `copy` honours `failOn`.
- [ ] **Step 3: `tests/S3/AsyncAwsBucketTest`** (real HTTP to the signed links, with PHP's curl):
  `test_a_signed_put_takes_exactly_the_signed_size_and_type` (200 with the right body; **403** with one byte more,
  and with `Content-Type: text/html`), `test_the_etag_of_a_signed_put_is_its_md5`,
  `test_a_signed_get_returns_the_object`, `test_copy_keeps_the_bytes_and_sets_the_headers` (a signed GET of the copy
  answers the new `Content-Type`, `Content-Disposition` and `Cache-Control`).
- [ ] **Step 4: `scripts/test-s3`**: with its own RustFS it also creates `chatcms-test-private` and exports
  `CHATCMS_S3_PRIVATE_BUCKET`; with a preset endpoint the variable is passed through when set.
- [ ] **Step 5: Run** the unit tests → FAIL; **implement**; run `scripts/test`, `scripts/test-s3`, `scripts/lint` →
  PASS.
- [ ] **Step 6: Commit** `feat(media): copy objects and sign upload and download links`.

---

### Task 3: `ObjectSource`: the content checks read parts of an object

**Files:**
- Create: `app/src/Media/S3/ObjectSource.php`, `tests/Unit/Media/S3/ObjectSourceTest.php`

**Interfaces:**
- Consumes: `ByteSource` (part 1), `Bucket::get` with a `bytes=a-b` range.
- Produces: `final class ObjectSource implements ByteSource { __construct(Bucket $bucket, string $key, int $size) }`
  with `public const int WHOLE_MAX = 8 * 1_048_576`, `size()`, `read(int $offset, int $length): string`,
  `all(): string`.
  - An object of at most `WHOLE_MAX`: the first `read` fetches it whole in one GET and keeps it; `all()` returns
    that same string.
  - A larger object: a `read` not inside a kept span fetches one range of `max($length, 262144)` bytes from
    `$offset` (clipped to the size) and keeps it; the 4 newest spans are kept, a span above `WHOLE_MAX` is returned
    but not kept. `all()` fetches the object in one GET and keeps nothing.
  - Same contract as `FileSource`: fewer bytes at the end, `''` past it, `\InvalidArgumentException` for a negative
    offset or length. An answer other than 200/206, or fewer bytes than asked inside the object, is
    `StorageError('changed', …)` (the object was replaced or removed while it was read).

- [ ] **Step 1: Tests.**
  - `test_reads_like_a_file` → the cases of `tests/Unit/Media/ByteSourceTest.php` run against an `ObjectSource`
    over a `FakeBucket` (make that test's cases a shared provider or trait).
  - `test_every_catalogue_type_is_detected_as_from_a_file` → for each fixture `TypeSnifferTest` uses,
    `TypeSniffer::detect(new ObjectSource(…), $name)` equals the result for `FileSource`.
  - `test_a_small_object_costs_one_request` → a 2 MB DOCX: `detect` → `$bucket->requests === 1`.
  - `test_a_large_zip_costs_a_few_ranged_requests` → a 12 MB DOCX (pad with a stored entry): at most 6 requests, and
    the bytes fetched in total stay under 9 MiB.
  - `test_memory_stays_bounded_on_a_huge_object` → a stub `Bucket` in the test that synthesises zero bytes for any
    range of a 1 GB object: `TypeSniffer::detect` raises `memory_get_peak_usage()` by less than 24 MB.
  - `test_all_returns_the_whole_object` (small: no second request; large: one request, nothing kept),
    `test_an_object_that_vanished_is_a_storage_error`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(media): read parts of an S3 object for the content checks`.

---

### Task 4: `MediaProcessor` reads an `Upload` and writes to a `MediaSink`

A refactoring with one new capability (encoding into memory). Uploads through PHP must behave byte for byte as
before.

**Files:**
- Create: `app/src/Media/Upload.php`, `MediaSink.php`, `StagingSink.php`, `CheckedUpload.php`,
  `tests/Support/MemorySink.php`
- Modify: `app/src/Media/MediaProcessor.php`, `IncomingFile.php`, `ProcessedMedia.php`, `MediaLibrary.php`
- Test: `tests/Integration/Media/MediaProcessorTest.php`, `tests/Integration/Media/MediaLibraryTest.php`

**Interfaces:**
- Produces:
  ```php
  /** A received file, wherever it lies. */
  interface Upload
  {
      public function name(): ?string;
      public function size(): int;
      public function sha256(): ?string;          // null when the bytes never passed through PHP
      public function md5(): string;
      public function source(): ByteSource;       // for the content check: parts only
      /** getimagesize()'s answer for the file, false when it has none. */
      public function imageInfo(): array|false;
      /** The whole file. Called once, and only after the image memory rule passed. */
      public function bytes(): string;
  }

  /** Where the files of one processed upload go. */
  interface MediaSink
  {
      /** The upload itself becomes the stored file `$name`, unchanged. */
      public function keep(string $name): void;
      /**
       * A new file `$name`. `$write` is called once with a path to write to, or with null to write to the output
       * buffer; it returns false when the encoder failed. Returns the file's size in bytes.
       * @param \Closure(?string): bool $write
       */
      public function encode(string $name, \Closure $write): int;
  }
  ```
  - `IncomingFile implements Upload` (constructor unchanged; `imageInfo()` is `getimagesize($path)`, `bytes()` is
    the file, `source()` a `FileSource`); its `path` stays public for `StagingSink`.
  - `StagingSink::__construct(string $dir, string $incomingPath)`: `keep` renames the incoming file to
    `$dir/$name`; `encode` calls `$write("$dir/$name")` and returns `filesize`.
  - `MediaProcessor::check(Upload $in): CheckedUpload` — everything that can refuse without the whole file: empty,
    `max_bytes`, listed download by name, the type from `$in->source()`, and for an image `imageByteCap()`, the
    pixel size from `$in->imageInfo()`, `max_pixels`, the WebP side limit and `MediaLimits::imageFits`. Never calls
    `bytes()`. `CheckedUpload` is a readonly value: `Upload $in`, `string $mime`, `string $ext`, `bool $private`,
    `bool $image`, `?int $width`, `?int $height`.
  - `MediaProcessor::finish(CheckedUpload $c, MediaSink $out): ProcessedMedia` — a listed download, an attachment
    and an animated GIF are `keep`; any other image calls `bytes()` once, runs the animation checks, decodes, then
    releases the uploaded bytes **before the first `encode`** (one encoded file takes their place in the memory
    budget), and writes `original.<ext>` and each variant through `$out->encode`.
  - `MediaProcessor::process(IncomingFile $in, string $stagingDir): ProcessedMedia` stays, as
    `finish(check($in), new StagingSink($stagingDir, $in->path))`, still deleting the incoming file in `finally`.
  - `ProcessedMedia::$sha256` becomes `?string`; `MediaLibrary::entryData` leaves `sha256` out when it is null.
  - Duplicate rule (spec, "Duplicates"): `MediaLibrary::matches(array $data, ?string $sha256, string $md5)` —
    both have a `sha256` → they must match; otherwise both must have an `md5` and those must match.
  - `tests/Support/MemorySink`: collects `kept` (list of names) and `files` (name => bytes; `encode` runs
    `$write(null)` inside `ob_start()`/`ob_get_clean()`).

- [ ] **Step 1: Tests.** Every existing `MediaProcessorTest` case keeps passing untouched. New:
  - `test_a_staged_and_a_memory_sink_get_the_same_files` → JPEG, PNG and WebP fixtures: the files `MemorySink`
    collects are byte-identical to the ones `process()` writes to a staging folder, with the same names; the
    `ProcessedMedia` values are equal.
  - `test_check_never_reads_the_whole_file` → an `Upload` double counting `bytes()` calls: 0 after `check`, 1 after
    `finish` for a JPEG, 0 after `finish` for a PDF, a listed download and an animated GIF (those are `kept`).
  - Review Focus 4: `test_an_image_with_padding_is_refused_before_it_is_read` (size above `imageByteCap()`, valid
    header → `too_large` from `check`, `bytes()` never called);
    `test_a_pixel_bomb_is_refused_from_the_header`; `test_an_image_without_a_readable_header_is_corrupt`
    (`imageInfo()` false).
  - Review Focus 2: `test_an_image_named_pdf_falls_under_the_image_rule` (`CheckedUpload::$image` true, stored as
    `original.jpg`); `test_a_listed_extension_is_private_whatever_the_content` (a JPEG named `photo.ifc` → `kept`,
    `private`, mime `application/octet-stream`).
  - `MediaLibraryTest`: `test_duplicates_by_md5_when_a_sha256_is_missing` → entry with both hashes vs. an upload
    with `sha256` null and the same `md5`: duplicate; entry with only `sha256`: not a duplicate; entry with only
    `md5` vs. an upload with both: duplicate; both have `sha256` and they differ while `md5` matches: not a
    duplicate.
- [ ] **Step 2: Run** `scripts/test --filter 'MediaProcessorTest|MediaLibraryTest'` → FAIL.
- [ ] **Step 3: Implement.** `encode()` passes `$file` (possibly null) straight to `imagejpeg`/`imagewebp`/
  `imagepng`/`imagegif`; the "written and not empty" check moves to the returned size.
- [ ] **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `refactor(media): let the processor read any upload and write to any sink`.

---

### Task 5: `S3Store`: the second bucket, `incoming/`, adopt and the bucket sink

**Files:**
- Create: `app/src/Media/S3/IncomingObject.php`
- Modify: `app/src/Media/S3/S3Store.php`, `app/src/App.php`, `tests/Support/TempSite.php`
- Test: `tests/Integration/Media/S3StoreTest.php`, `tests/S3/S3StoreTest.php`

**Interfaces:**
- Consumes: Tasks 2, 3, 4.
- Produces:
  - `S3Store::__construct(Bucket $bucket, string $prefix = '', ?Bucket $private = null)`. The private tier
    (`files/`) and `incoming/` live in `$private ?? $bucket`; every existing method (`put`, `putFile`, `tierOf`,
    `remove`, `stored`, `sizeOf`, `fetch`, `sizes`) follows the tier's bucket; `probe()` probes each distinct bucket.
  - `incomingKey(string $uploadId): string` → `<prefix>incoming/<uploadId>/<32 random hex>`.
  - `signedPut(string $key, int $size, int $ttl): string` (on the incoming bucket).
  - `incoming(string $key, ?string $name, int $size): IncomingObject` — HEADs the object. Missing →
    `MediaRejected('not_uploaded', 'No file has arrived for this upload link yet. Upload the file first, then
    complete the upload.')`; another size → `MediaRejected('empty', 'The file did not arrive completely. Please try
    again.')`. `md5` is the ETag without its quotes when that is 32 hex digits; otherwise the object is streamed
    once (`Bucket::get`, chunk by chunk) through `sha256` and `md5` and both are set.
  - `final readonly class IncomingObject implements Upload` (`key`, name, size, `?sha256`, `md5`, an
    `ObjectSource`): `imageInfo()` is `getimagesizefromstring($source->read(0, TypeSniffer::FINFO_BYTES))` (the
    opening read the type check already made); `bytes()` is `$source->all()`.
  - `sink(string $id, MediaTier $tier, IncomingObject $in, ?\Closure $onProgress = null): MediaSink` — `keep($name)`
    copies the incoming object to the final key of `$id` in the tier's bucket with part 2's headers for `$name`
    (`Bucket::copy`, across buckets when the tiers differ); `encode($name, $write)` captures `$write(null)` in an
    output buffer and `put`s it with the same headers. `$onProgress` is called before and after each call.
  - `dropIncoming(string $key): void` — deletes it; a missing object is fine.
  - `sweepIncoming(int $olderThan): int` — deletes every object under `<prefix>incoming/` modified before
    `$olderThan` (unix time); returns how many.
  - `signedGet(string $id, string $name, int $ttl): string` — the private tier's object.
  - `App::boot(…, ?Bucket $bucket = null, ?Bucket $privateBucket = null)`: with `storage->privateBucket` set the
    private bucket is `$privateBucket ?? new AsyncAwsBucket($c->storage, bucket: $c->storage->privateBucket)`.
    `TempSite::boot` passes the new argument on.
  - The header rules now used by `putFile`, `keep` and `encode` live in one private method.

- [ ] **Step 1: Tests** (`S3StoreTest`, `FakeBucket`s named `pub` and `priv`, peers of each other):
  - `test_listed_downloads_go_to_the_private_bucket` (put, tierOf, remove, stored, sizes all see both buckets;
    without a private bucket everything is in the one bucket, as before).
  - `test_incoming_keys_are_never_media` (`stored()`, `exists`, `sizes()` ignore `incoming/…`).
  - `test_incoming_reads_the_md5_from_the_etag` (no GET at all); `test_a_missing_object_is_not_uploaded`;
    `test_another_size_did_not_arrive`; `test_an_etag_that_is_no_md5_costs_one_read` (`etagOverride =
    '"abc-2"'`: `sha256` and `md5` both set and right, one GET).
  - `test_keep_copies_with_the_final_headers` (a PDF: `media/<id>/report.pdf`, `application/pdf`, `attachment`, no
    GET of the body; a listed download lands in `priv` under `files/<id>/model.ifc` with
    `attachment; filename="model.ifc"`); `test_keep_copies_across_buckets` (incoming in `priv`, target in `pub`).
  - `test_encode_puts_from_memory` (bytes echoed by `$write` are the object's body, type from the name).
  - Review Focus 4: `test_image_info_reads_only_the_opening_bytes` → a 20 MB JPEG whose header is at the start:
    `imageInfo()` gives its size and the bytes fetched stay at `TypeSniffer::FINFO_BYTES`; a 20 MB JPEG whose
    size marker lies beyond that → `false`.
  - `test_push_and_restore_follow_the_tier` (`MediaPushTest`, and the restore test of part 2, with a private
    bucket: a local `data/files/<id>/model.ifc` lands in `priv`, a `public_html/media/<id>/…` file in `pub`).
  - `test_sweep_incoming_takes_only_old_objects`, `test_drop_incoming_of_a_missing_object`,
    `test_signed_get_is_for_the_private_tier`, `test_probe_checks_both_buckets`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.**
- [ ] **Step 4: `tests/S3/S3StoreTest`**: `incoming` after a real signed PUT (MD5 from the ETag), `keep` within the
  bucket and, with `CHATCMS_S3_PRIVATE_BUCKET`, across buckets; `sweepIncoming`.
- [ ] **Step 5: Run** `scripts/test`, `scripts/test-s3`, `scripts/lint` → PASS.
- [ ] **Step 6: Commit** `feat(media): adopt direct uploads from incoming/ and keep downloads in a private bucket`.

---

### Task 6: `UploadTickets`: the ticket's pending upload

**Files:**
- Modify: `app/src/Media/UploadTickets.php`
- Test: `tests/Integration/Media/UploadTicketsTest.php`

**Interfaces:**
- Produces:
  - `pend(string $ticket, array $pending, int $until): array|null|false` — `$pending` is
    `array{key:string, name:?string, size:int}`. In one atomic update of the ticket: stores it as the ticket's one
    pending upload and moves the link's end to `$until` (unix time) when that is later (the ticket record, its
    lifetime in the store, and the upload status' `expires_at`). Returns the pending upload it replaced, `null`
    when there was none, `false` when the ticket cannot take one (unknown, over, out of attempts, or being
    processed). Uses no attempt.
  - `claim()`'s array gains `'pending' => ?array{key:string, name:?string, size:int}`.
  - `giveBack()`, `refuse()` and `complete()` clear the pending upload: after any outcome the ticket has none.
  - `peek()` and `status()` are unchanged (a pending upload does not change `waiting`).

- [ ] **Step 1: Tests.** `test_pend_records_one_upload_and_returns_the_replaced_one`,
  `test_pend_extends_the_link` (a ticket with 10 minutes left, `$until` in 50 minutes: `peek` still answers after
  40 minutes, `status` is `waiting` and its `expires_at` moved; an earlier `$until` shortens nothing),
  `test_pend_is_refused_for_a_dead_or_busy_ticket` (unknown, expired, no attempts, claimed → `false`),
  `test_claim_hands_out_the_pending_upload`, `test_a_given_back_ticket_has_no_pending_upload`,
  `test_pend_uses_no_attempt`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(media): remember the pending direct upload of an upload link`.

---

### Task 7: `MediaLibrary::addObject`: a direct upload becomes media

**Files:**
- Modify: `app/src/Media/MediaLibrary.php`, `app/src/App.php`
- Create: `tests/Integration/Media/DirectAddTest.php`

**Interfaces:**
- Consumes: `MediaProcessor::check`/`finish` (Task 4); `S3Store::sink`, `dropIncoming`, `IncomingObject` (Task 5).
- Produces:
  - `MediaLibrary::__construct(…, ?S3Store $direct = null)` as the last parameter; `App::boot` passes the store
    when `storage->isDirect()`.
  - `addObject(Actor $a, IncomingObject $in, string $alt, ?string $caption = null, ?\Closure $onProgress = null):
    AddResult` — throws `\LogicException` without `$direct`. In order:
    1. `check($in)` (no lock) and the alt/caption validation `addStream` does;
    2. under the write lock: `dedupe` (answers the existing id) or a new id, reserved by creating the empty folder
       `<staging of the tier>/<id>` (what `idTaken` already looks at);
    3. with no lock held: `finish($checked, $direct->sink($id, $tier, $in, $tick))`, `$tick` touching the reserved
       folder and calling `$onProgress`;
    4. under the lock again: the entry (`enterLocked`), with audit details `['source' => 'upload', 'direct' => true]`.
    On any failure after step 2 the objects of the new id are removed (`unstore`) and nothing is entered. In
    `finally`: the reserved folder is removed and `$direct->dropIncoming($in->key)` runs (its own failure is
    swallowed: the sweep takes the object). The entry has `md5`, and `sha256` only when the object had to be read.

- [ ] **Step 1: Tests** (`DirectAddTest`, a `TempSite` in `direct` mode on `FakeBucket`s; the "client's PUT" is a
  `FakeBucket::put` to `incomingKey()`):
  - `test_an_image_is_stored_with_its_variants` (objects `media/<id>/original.jpg` and the variants with image
    types; entry has `md5`, no `sha256`, width and height; `incoming/` empty).
  - `test_a_pdf_is_copied_not_downloaded` (40 MB: the bytes fetched from the bucket stay under 9 MiB; object
    `media/<id>/<slug>.pdf`).
  - Review Focus 2: `test_a_pdf_named_docx_is_stored_as_pdf`, `test_a_file_without_a_name_is_accepted_by_content`,
    `test_a_listed_download_goes_to_the_private_tier` (even when its bytes are a JPEG; nothing under `media/`).
  - `test_a_duplicate_answers_the_existing_id` (same bytes twice: one id, `deduplicated`, no second set of
    objects), `test_the_same_file_through_php_and_direct_is_stored_once` (both orders, `add()` for the PHP way).
  - `test_a_refused_file_leaves_nothing` (unsupported type: `MediaRejected`, no object under any id, no entry, no
    reserved folder).
  - `test_the_incoming_object_is_deleted_in_every_outcome` (stored, duplicate, refused, storage error).
  - Review Focus 3: `test_a_failing_copy_leaves_no_object_and_no_entry` (`failOn('copy', …)`),
    `test_a_failing_variant_removes_the_files_already_written` (`failOn` the second `put`),
    `test_a_failing_entry_removes_the_objects`; in each the id is free again (no folder in staging).
  - `test_the_write_lock_is_free_while_the_file_is_stored` (the probe of `S3UploadTest`: a separate `fopen` and
    `flock(LOCK_EX | LOCK_NB)` inside `failOn`).
  - `test_an_etag_that_is_no_md5_records_both_hashes`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement** (keep `addStream` as it is; share `dedupe`, `enterLocked`,
  `unstore`). **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(media): turn a direct upload into media`.

---

### Task 8: The upload endpoints of `direct` mode

**Files:**
- Create: `app/src/Media/DirectUploadController.php`, `app/src/Media/UploadAnswers.php`,
  `tests/Integration/Media/DirectUploadControllerTest.php`
- Modify: `app/src/Media/UploadController.php`, `public_html/index.php`
- Test: `tests/Integration/Media/UploadControllerTest.php`

**Interfaces:**
- Consumes: `UploadTickets::pend`, `claim()['pending']` (Task 6); `S3Store::incomingKey`, `signedPut`, `incoming`,
  `dropIncoming` (Task 5); `MediaLibrary::addObject` (Task 7).
- Produces:
  - `UploadAnswers` (final): the answer helpers both controllers need, moved out of `UploadController` unchanged
    (`json`, `gone`, `rejected`, `stillProcessing`, the ticket from the query).
  - `DirectUploadController::__construct(UploadTickets $t, ActorResolver $actors, MediaLibrary $lib, MediaLimits
    $limits, ?S3Store $direct, UploadAnswers $answers, Clock $clock)`; `$direct` null → both routes answer 404
    `{"status":"refused","reason":"not_direct"}`.
  - **`POST /upload/direct?t=…`** (`request()`), headers `X-File-Size` (digits, required) and `X-File-Name`
    (optional, read with `FileNames::fromHeader`). JSON, `Cache-Control: no-store`:
    - size missing or not digits → 400 `{status:'refused', reason:'bad_request', message}`; `0` → 422 `empty`;
      above `maxBytes()` → 422 `too_large` (the message of `UploadController::tooLarge`). None of these uses an
      attempt or changes the ticket.
    - `$ttl = max(900, min(43200, (int) ceil($size / 1_000_000)))`; `pend($ticket, ['key' => incomingKey(upload
      id), 'name' => …, 'size' => …], now + $ttl)`: `false` → 410 as `gone`, or 409 `processing` when the ticket is
      being processed; a replaced pending upload's object is deleted (`dropIncoming`).
    - 200 `{status:'ready', put_url, headers: {'Content-Type': 'application/octet-stream'}, expires_at}`.
  - **`POST /upload/complete?t=…`** (`complete()`): `claim` (409 `processing`, 410 gone, as `receive`);
    `ignore_user_abort(true)`, `set_time_limit(0)`; the allow-list check and its 403, as `receive`; no pending
    upload → rejected `not_uploaded`; `incoming()` then `addObject(…, fn () => $t->progress($ticket))`. Outcomes
    exactly as `receive`: 201 `{status:'done', media_id}`; `MediaRejected` → 422 with its reason; `StorageError` →
    502 `storage_error` with `forPeople()` and the log line `S3: <code>`; anything else gives the attempt back as
    `server_error` and rethrows. When `addObject` is never reached, the pending object is deleted here.
  - `UploadController::receive()` with `$direct` (new constructor flag): **does not claim**; answers 400
    `{status:'refused', reason:'use_direct_upload', message, steps: ['POST <base>/upload/direct?t=…', 'PUT the file
    to put_url', 'POST <base>/upload/complete?t=…']}`, or for a multipart form the `upload-done` page with that
    message. `show()` gives the template `direct` (bool) and the page the `connect-src` of Task 9.
  - `index.php` registers `POST /upload/direct` and `POST /upload/complete` next to the other upload routes.

- [ ] **Step 1: Tests** (`DirectUploadControllerTest`, `FakeBucket`s; the PUT is simulated by a `put` to the key in
  the recorded link):
  - `test_the_three_steps_store_a_file` as a data provider: a JPEG, a PDF, a DOCX, a listed download → 200 with a
    `put_url`, then 201 with a media id, `check_upload`'s status `done`.
  - `test_the_link_is_signed_for_the_announced_size` (`FakeBucket::$signed`: method `PUT`, the size, the ttl);
    `test_the_link_lives_as_long_as_the_file_needs` (812_345_678 bytes → ttl 900; 3_000_000_000 → 3000; the
    ticket's `expires_at` moved to match); `test_a_file_above_the_limit_gets_no_link`.
  - Review Focus 1: `test_complete_without_an_upload_is_not_uploaded` (after step 1 without a PUT, and with no
    step 1 at all: 422 `not_uploaded`, one attempt spent); `test_a_second_request_replaces_the_pending_upload`
    (the first object is deleted; only the second key completes); `test_a_second_complete_is_told_processing`
    (a claimed ticket → 409, no second `addObject`); `test_request_during_processing_is_refused` (409).
  - Review Focus 3: `test_a_storage_error_gives_the_attempt_back` (`failOn('copy')` → 502 `storage_error`, the
    message names the S3 code, attempts left one fewer, the incoming object gone, nothing in the answer or the
    captured `error_log` line holds a key).
  - `test_a_refused_file_gives_the_attempt_back_with_its_reason`, `test_a_removed_user_cannot_complete` (403, the
    pending object deleted), `test_the_outcome_is_on_the_status_route`.
  - `UploadControllerTest`: `test_post_upload_is_refused_in_direct_mode` (raw body and multipart; the attempts
    left are unchanged; the answer lists the three steps); `test_direct_routes_do_not_exist_otherwise` (404 with
    local storage and in `server` mode, and no link is signed).
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** `scripts/test`, `scripts/test-http`,
  `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(media): take uploads straight into the bucket in direct mode`.

---

### Task 9: The upload page and the agent's hint in `direct` mode

**Files:**
- Modify: `app/templates-system/upload.js`, `app/templates-system/upload.html.twig`,
  `app/src/Auth/Http/Html.php`, `app/src/Auth/Http/SecurityHeaders.php`, `app/src/Media/UploadController.php`,
  `app/src/Mcp/Tools/MediaTools.php` (and the built `system.css` if a class is new)
- Test: `tests/Integration/Media/UploadControllerTest.php`, `tests/Integration/Mcp/MediaToolsTest.php`, the tests of
  `SecurityHeaders`

**Interfaces:**
- Consumes: the endpoints of Task 8; `Config::uploadOrigins()` (Task 1).
- Produces:
  - `SecurityHeaders::apply(…, array $inlineScripts = [], array $connect = [])` and `Html::page(…, array $scripts =
    [], array $connect = [])`: each origin (validated like a form-action origin) is added after `'self'` in
    `connect-src`. The upload page passes `Config::uploadOrigins()`; every other page passes nothing.
  - Template, `direct` only: the form carries `data-direct="1"` and `hidden`, and a `<noscript>` paragraph says
    `This site needs JavaScript to upload a file. Turn it on for this page, or ask the chat to upload the file for
    you.` The script shows the form. Other modes render exactly as today.
  - `upload.js`, when `form.dataset.direct`: on submit (1) `POST /upload/direct` + the page's query with
    `X-File-Size` and `X-File-Name`; (2) `PUT` the file to `put_url` with the answer's headers, the progress bar
    following `xhr.upload`; (3) `POST /upload/complete`, with `Checking the file…`, its answer handled by the
    existing `answered()` (a lost answer polls the status, as today). A failure in step 1 or 2 costs no attempt:
    the file stays chosen, the button reads `Try again` and starts at step 1. A PUT that fails without a status
    (CORS, network) says `The file could not be sent to the media storage. Check your connection and try again; if
    it keeps failing, ask the site's developer to run the health check.`; a PUT answered 403 says the link expired
    or does not fit the file. Step 1's `too_large`/`empty` messages are shown as they come; 410 and 409 as today.
  - `reasons` gains `not_uploaded: 'The file did not reach the media storage.'`.
  - `MediaTools::requestUpload` in `direct` mode: `upload_hint` is `If you can read the file yourself, three steps:
    1) curl -X POST -H "X-File-Size: <bytes>" -H "X-File-Name: <the file's name, percent-encoded>"
    "<base>/upload/direct?t=<ticket>" answers JSON with put_url; 2) curl -T <file> -H "Content-Type:
    application/octet-stream" "<put_url>"; 3) curl -X POST "<base>/upload/complete?t=<ticket>" answers JSON with the
    media id or a reason. If step 3's connection drops, call check_upload. Otherwise give the user the url.` (plus
    today's sentence about listed download names). `max_bytes` is the direct limit. Other modes: unchanged.

- [ ] **Step 1: Tests.** `test_the_direct_page_needs_javascript` (the `noscript` text, `data-direct`, the form
  hidden), `test_the_direct_page_may_connect_to_the_bucket` (CSP `connect-src 'self' https://b.s3.example.com`;
  the page of a `server` site has `connect-src 'self'` only), `test_other_pages_get_no_extra_connect_source`,
  `test_an_invalid_connect_origin_is_refused`; `MediaToolsTest::test_the_direct_hint_lists_three_steps` (it
  contains `/upload/direct?t=`, `curl -T`, `/upload/complete?t=`, and no `-X POST -T`),
  `test_the_hint_is_unchanged_without_direct`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** Rebuild the system stylesheet the way part 1 and 2 did when a
  template changed (see `scripts/` and the `system.css` fingerprint test).
- [ ] **Step 4: Run** `scripts/test`, `scripts/test-http`, `scripts/lint` → PASS. Report that the script's three
  steps have no automated test: the controller checks them in a browser after Task 12.
- [ ] **Step 5: Commit** `feat(media): upload from the page and from agents in three steps in direct mode`.

---

### Task 10: Serving in `direct` mode: redirects

**Files:**
- Modify: `app/src/Media/MediaController.php`, `app/src/Media/FileDownloadController.php`, `public_html/index.php`
- Test: `tests/Integration/Media/MediaControllerTest.php`, `tests/Integration/Media/FileDownloadControllerTest.php`

**Interfaces:**
- Consumes: `S3Store::signedGet` (Task 5), `Config::mediaBase()`, `StorageConfig::isDirect()`.
- Produces:
  - `MediaController::__construct(?S3Store $s3, bool $fromBucket, Psr17Factory $http, ?string $redirectBase =
    null)`: with a `$redirectBase` (the `public_url`, `direct` mode only) a valid `/media/<id>/<name>` is answered
    `302`, `Location: <redirectBase>/media/<id>/<name>`, `Cache-Control: public, max-age=3600`, the route header,
    `nosniff` and the route's CSP, with **no S3 request**. Invalid paths stay 404.
  - `FileDownloadController::__construct(Paths $p, Psr17Factory $http, ?S3Store $s3 = null, bool $signed = false)`:
    with `$signed` (`direct` mode) a valid name that is not on this disk is answered `302` to
    `$s3->signedGet($id, $name, 300)` with `Cache-Control: no-store`, `nosniff`, the route's CSP and the route
    header; no HEAD of the object first (a missing object is S3's own 404 at the link). A local file still wins.
  - HEAD gets the same redirects (the Router's fallback). Other methods: 405 as today.

- [ ] **Step 1: Tests.** `test_direct_mode_redirects_to_the_public_address` (302, the exact `Location` with a
  `public_url` that has a path, `max-age=3600`, `$bucket->requests === 0`);
  `test_a_bad_path_is_still_a_404_in_direct_mode` (the part 2 list of bad paths; no redirect, no request);
  `test_a_listed_download_redirects_to_a_signed_link` (302, `no-store`, the link recorded in
  `FakeBucket::$signed` as `GET` with ttl 300 on the private bucket; no other request);
  `test_a_local_file_still_wins_in_direct_mode`; `test_head_is_redirected_too`;
  `test_server_mode_still_streams` (unchanged behaviour with the new parameters at their defaults).
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** `scripts/test`, `scripts/test-http`,
  `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(media): redirect media and downloads to the bucket in direct mode`.

---

### Task 11: The `incoming/` sweep and the health checks of `direct` mode

**Files:**
- Modify: `app/src/Ops/Cleanup.php`, `app/src/Ops/Health/HttpProbes.php`, `app/src/Ops/Health/StorageChecks.php`,
  `app/src/App.php`
- Test: `tests/Integration/Ops/CleanupTest.php`, `tests/Integration/Ops/HttpProbesTest.php`, the tests of
  `StorageChecks`

**Interfaces:**
- Consumes: `S3Store::sweepIncoming`, `probe` (Task 5); `StorageConfig::objectUrl`, `incomingBucket` (Task 1).
- Produces:
  - `Cleanup`: whenever the daily media sweep runs with `driver: s3`, it also calls
    `$app->s3->sweepIncoming(time() - 86400)` (result key `incoming`, a count). A `StorageError` there is reported
    like the media sweep's and restores the stamp.
  - `s3_bucket` covers the private bucket (through `probe()`); a failure says which bucket: `The private bucket
    cannot be used (<code>)…`.
  - `s3_public` in `direct` mode: 200 and the written `Content-Type` are enough (no `nosniff`: S3 cannot set it);
    its failure says `check that media.storage.public_url is the bucket's public address, including the prefix,
    and that media/* is publicly readable`.
  - `s3_private` (`direct` only): writes a probe `<prefix>incoming/.probe-<16 hex>` (in the incoming bucket,
    `text/plain`), fetches `<public_url>/incoming/.probe-…`, deletes the probe. **fail** when that answers 200:
    `Uploads that are not checked yet are publicly readable; set media.storage.private_bucket or limit the public
    policy to media/*`. Then, when a listed download is stored, fetches `<public_url>/files/<id>/<name>`: **warn**
    on 200 (`Listed downloads are publicly readable in the bucket; …`). Otherwise ok. The bucket not writable →
    warn `Not checked (<code>)`.
  - `s3_cors` (`direct` only): `OPTIONS objectUrl(incomingBucket, '<prefix>incoming/.cors-probe')` with `Origin:
    <base_url's origin>`, `Access-Control-Request-Method: PUT`, `Access-Control-Request-Headers: content-type`.
    ok when the answer is 2xx and `Access-Control-Allow-Origin` is that origin or `*` and
    `Access-Control-Allow-Methods` holds `PUT`; else **fail**: `The upload page cannot send files to the bucket:
    its CORS rules do not allow PUT from <origin>; see "CORS" in docs/media.md`.
  - `HttpProbes` gets what it needs for the probe object as closures from `App` (as `publicMedia` today), so it
    still names no S3 class.

- [ ] **Step 1: Tests.** Cleanup: `test_the_daily_sweep_removes_old_incoming_objects` (two days old gone, one hour
  old kept; not run again within a day; nothing listed without storage). Health: each of `s3_private` (ok; fail on
  a public `incoming/`; warn on a public `files/`; warn when the probe cannot be written; the probe is deleted in
  every case), `s3_cors` (ok with the origin, ok with `*`, fail without the header, fail when `PUT` is missing,
  fail on 403), `s3_public` in `direct` (ok without `nosniff`; the `direct` wording on failure), `s3_bucket` naming
  the private bucket; none of the three direct checks is listed in `server` mode.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 5: Commit** `feat(health): check CORS and privacy of a direct bucket and sweep incoming uploads`.

---

### Task 12: A whole site in `direct` mode on RustFS

**Files:**
- Create: `tests/S3/DirectModeTest.php`
- Modify: `scripts/test-s3`, `CONTRIBUTING.md` (the S3 test section)

**Interfaces:**
- Consumes: everything above; `tests/S3/ServerModeTest.php` as the model (site set-up, routes, clean-up by prefix).

`scripts/test-s3` (own RustFS only), after creating the buckets, tries two more signed calls and exports a flag for
each that answered 2xx: a bucket policy making `arn:aws:s3:::chatcms-test/*/media/*` readable by anyone
(`CHATCMS_S3_PUBLIC_MEDIA=1`), and a CORS rule allowing `PUT` with `content-type` from `https://site.example`
(`CHATCMS_S3_CORS=1`). Tests that need a flag skip without it, saying which call the server refused. The report
states which flags were set.

- [ ] **Step 1: Write the tests** (a `StorageConfig` built directly, `access: direct`, `public_url` the bucket's
  path-style address plus the test prefix; the PUTs are real HTTP with PHP's curl):
  - `test_three_steps_for_an_image_a_pdf_and_a_listed_download` → the image has its variants under `media/`, the
    30 MB PDF is stored with `application/pdf` and `attachment` while `complete` raises
    `memory_get_peak_usage()` by less than 16 MB, the listed download is in the private bucket; `incoming/` is
    empty afterwards; the published page links `<public_url>/media/<id>/…`.
  - `test_a_put_of_another_size_is_refused_by_the_bucket` (403; `complete` then answers `not_uploaded`).
  - `test_public_media_are_readable_at_the_public_address` (needs `CHATCMS_S3_PUBLIC_MEDIA`: 200 with the content
    type; `incoming/` and `files/` answer 403 or 404 there; `s3_public` and `s3_private` are ok).
  - `test_a_download_goes_through_a_signed_link` (`/_files/…` → 302; following it gives the bytes with
    `attachment; filename=…`), `test_media_route_redirects`.
  - `test_cors_check` (needs `CHATCMS_S3_CORS`: `s3_cors` ok for `https://site.example`, fail for another origin).
  - `test_purge_removes_the_objects_from_both_buckets`, `test_a_duplicate_upload_is_answered_with_the_first_id`.
- [ ] **Step 2: Run** `scripts/test-s3` → fix what fails; a product bug found here is fixed with its own test in
  the owning suite. Run `scripts/test`, `scripts/lint` → PASS.
- [ ] **Step 3: Commit** `test(media): run a whole site in direct mode against RustFS`.

---

### Task 13: Docs

**Files:**
- Modify: `docs/media.md`, `docs/configuration.md`, `docs/operating.md`, `docs/reference.md`,
  `app/config.example.php`

- [ ] **Step 1: Write**, for people running a site (plain words, examples with `https://s3.example.com`, region
  `us-east-1`; the sentence that only RustFS is verified stays):
  - `docs/media.md`: the two access modes and when to pick which (a table: who talks to the bucket, size limit,
    what the upload page needs, what serves a file); for `direct`: `public_url` is the bucket's public address
    including the prefix; which objects must be public (`media/*`) and which must never be (`files/*`,
    `incoming/*`), with an example policy; `private_bucket` and when it is required (a service whose public access
    covers the whole bucket); **CORS** (an example rule: the site's origin, `PUT`, header `content-type`); the
    lifecycle rule expiring `incoming/` after 1 day (the site also sweeps it); the three upload steps; `max_bytes`
    up to 5 GB; move a site to `direct` by pushing **before** switching `driver` to `s3`, because pages link to
    the bucket from then on.
  - `docs/configuration.md`: `access`, `private_bucket`, the 5 GB cap, `public_url`'s two meanings.
  - `docs/operating.md`: the new health checks (`s3_private`, `s3_cors`) and what each failure means; signed
    download links last 5 minutes; the `/media/` redirect is cached for an hour.
  - `docs/reference.md`: `POST /upload/direct`, `POST /upload/complete` (headers, answers, reasons
    `use_direct_upload`, `not_uploaded`, `storage_error`); Known limitations from the spec (one PUT per file, an
    interrupted upload starts again, JavaScript needed, three calls for agents, a CORS mistake blocks every
    upload, an old entry without `md5` is stored again when sent directly).
  - `app/config.example.php`: `access` and `private_bucket` in the commented example, lines at most 120 columns.
- [ ] **Step 2: Check** every statement against the code (config keys, messages, check ids, numbers), then
  `scripts/test` (doc tests, if any) and `scripts/lint` → PASS.
- [ ] **Step 3: Commit** `docs(media): explain direct access to the media bucket`.
