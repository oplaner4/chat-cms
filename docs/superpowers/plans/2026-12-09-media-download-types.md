# Download files in the media library: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The media library accepts attachment files (PDF, ZIP, DOCX, XLSX, PPTX, ODT, ODS, CSV, TXT, MP4) besides
images, served only as downloads, with the accepted types chosen by `media.types` in `config.php`.

**Architecture:** `MediaTypes` becomes an object holding the site's accepted subset of a fixed catalogue in code; each
type is `MediaKind::Inline` (shown in the page, made safe by `MediaProcessor`) or `MediaKind::Attachment` (stored as
it came, always a download). `MediaLimits::types()` hands it out, so no constructor of the existing classes changes. A
new `TypeSniffer` decides the type from the content (with a ZIP directory reader for Office files and the file name
only to tell CSV from text); attachments are stored under a cleaned name (`FileNames::slug`).

**Tech Stack:** PHP 8.3+, PHPUnit, Twig, Apache `.htaccess`, plain JS (`upload.js`).

**Spec:** `docs/superpowers/specs/2026-12-09-media-download-types-design.md`

## Global Constraints

- PHP 8.3 is the oldest supported; `declare(strict_types=1);` in every PHP file; final classes as elsewhere in `app/src/Media`.
- No new required PHP extension: `zip` and `intl` stay optional (the ZIP reader is plain PHP; `\Normalizer` is used only when it exists).
- `media.types` default: `['jpeg', 'png', 'webp', 'gif', 'pdf']`. Existing sites see no change in what they accept.
- The type is decided by content. The file name is used only to choose CSV over text, and for the stored name. The stored extension always comes from the type.
- SVG, HTML, XML and any type not in the catalogue can never be configured.
- Existing entries keep their stored files (`original.pdf`); nothing is renamed.
- `scripts/lint`: cyclomatic complexity under 20 per method (warns from 15).
- Commits follow `.agents/skills/commit-messages/SKILL.md` (Conventional Commits, imperative, no trailing period) and end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Messages for people follow the existing tone: full sentences, no paths, what to do next.

## Review Focus

1. **Entries stored before this change** (`file: "<id>/original.pdf"`, no `name`) still list, render and purge: pinned in Task 2 (`test_existing_original_pdf_entry_still_works`).
2. **Odd file names**: a Windows path (`C:\Users\x\Price List.xlsx`), only non-Latin characters (`報告.pdf`), `../../x.php`, a 300-character name: always a safe slug or `file`, never an error. Pinned in Task 2 (`FileNamesTest`).
3. **A broken `X-File-Name` header** (bad percent-encoding, invalid UTF-8, longer than 1000 bytes): ignored, the upload still succeeds as `file.<ext>`. Pinned in Task 2 (`test_bad_file_name_header_is_ignored`).
4. **ZIPs from other tools**: an archive comment, ZIP64 end records, and a truncated file: classified, or `corrupt`, never a PHP warning or a 500. Pinned in Task 3 (`ZipEntriesTest`).
5. **A site that accepts only attachments** (no image types): the upload page, `describe()` and `request_upload` still read well. Pinned in Task 1 (`test_describe_attachments_only`) and Task 4 (`test_upload_page_with_only_attachment_types`).

---

### Task 1: `MediaTypes` from config, with kinds (no change in behaviour)

**Files:**
- Create: `app/src/Media/MediaKind.php`
- Modify: `app/src/Media/MediaTypes.php` (whole file), `app/src/Media/MediaLimits.php`, `app/src/Config.php:11,19,184-215`, `app/src/Media/MediaProcessor.php:47-50,118`, `app/src/Media/UploadController.php:51-54`, `app/src/Mcp/Tools/MediaTools.php:24,121,161`, `app/src/Mcp/Tools/SiteTools.php:101`, `app/config.example.php` (media block), `docs/configuration.md` (media rows)
- Test: `tests/Unit/Media/MediaTypesTest.php`, `tests/Unit/ConfigTest.php`, `tests/Integration/Media/UploadControllerTest.php:273-275`, `tests/Integration/Mcp/MediaToolsTest.php:106`, `tests/Integration/Mcp/SiteToolsTest.php:55`

**Interfaces:**
- Produces:
  - `enum MediaKind: string { case Inline = 'inline'; case Attachment = 'attachment'; }`
  - `MediaTypes::__construct(list<string> $names)`: names already validated by `Config`; keeps catalogue order, not config order.
  - static `MediaTypes::catalogueNames(): list<string>`
  - static `MediaTypes::extensionOf(string $mime): ?string`: stored extension of any catalogue type (variants use it for WebP even when WebP uploads are off).
  - static `MediaTypes::kindOf(string $mime): ?MediaKind`
  - `names(): list<string>`, `mimes(): list<string>`, `accepts(string $mime): bool`, `fileExtensions(): array<string,string>` (extension => mime, accepted types only), `describe(bool $plural = false): string`
  - `MediaLimits::types(): MediaTypes`: built from `$config->media['types']`.
  - `Config::MEDIA_DEFAULTS['types'] = ['jpeg', 'png', 'webp', 'gif', 'pdf']`
- The private catalogue row: `name => [mime, MediaKind, stored ext, list<other ext>, name for people with article]`. In this task it holds only today's five (`'pdf' => ['application/pdf', MediaKind::Attachment, 'pdf', [], 'a PDF']`, `'jpeg' => ['image/jpeg', MediaKind::Inline, 'jpg', ['jpeg'], 'a JPEG']`, …).

- [ ] **Step 1: Write the failing tests**

`MediaTypesTest` (replace the static calls):
```php
public function test_catalogue_and_subset(): void
{
    self::assertSame(['jpeg', 'png', 'webp', 'gif', 'pdf'], MediaTypes::catalogueNames());
    $t = new MediaTypes(['pdf', 'png']);
    self::assertSame(['png', 'pdf'], $t->names());                 // catalogue order
    self::assertSame(['image/png', 'application/pdf'], $t->mimes());
    self::assertTrue($t->accepts('image/png'));
    self::assertFalse($t->accepts('image/jpeg'));
    self::assertSame('jpg', MediaTypes::extensionOf('image/jpeg'));  // catalogue, not subset
    self::assertNull(MediaTypes::extensionOf('image/svg+xml'));
    self::assertSame(MediaKind::Attachment, MediaTypes::kindOf('application/pdf'));
    self::assertSame(MediaKind::Inline, MediaTypes::kindOf('image/gif'));
    self::assertNull(MediaTypes::kindOf('text/html'));
    self::assertSame(['png' => 'image/png', 'pdf' => 'application/pdf'], $t->fileExtensions());
}

public function test_describe(): void
{
    $all = new MediaTypes(MediaTypes::catalogueNames());
    self::assertSame('JPEG, PNG, WebP or GIF images, or a PDF', $all->describe(plural: true));
    self::assertSame('a JPEG, PNG, WebP or GIF image, or a PDF', $all->describe());
    self::assertSame('a PNG image', (new MediaTypes(['png']))->describe());
}

public function test_describe_attachments_only(): void
{
    self::assertSame('a PDF', (new MediaTypes(['pdf']))->describe());
    self::assertSame('a PDF', (new MediaTypes(['pdf']))->describe(plural: true));
}
```
`ConfigTest::test_media_defaults_and_validation`: the default array gains `'types' => ['jpeg', 'png', 'webp', 'gif', 'pdf']`; `['types' => ['pdf', 'png']]` loads as given; each of these throws `SchemaError` with message starting `Config: media.types must be a non-empty list of distinct names from: jpeg, png, webp, gif, pdf`: `[]`, `['svg']`, `['pdf', 'pdf']`, `'pdf'`, `['a' => 'pdf']`, `[1]`.
`MediaToolsTest:106` and `SiteToolsTest:55`: keep `['jpeg', 'png', 'webp', 'gif', 'pdf']`, and add a case with `media.types = ['pdf']` expecting `['pdf']`.
`UploadControllerTest:273-275`: build the expectations from `$limits->types()` instead of static calls.

- [ ] **Step 2: Run them to see them fail**

Run: `scripts/test --filter 'MediaTypesTest|ConfigTest|MediaToolsTest|SiteToolsTest|UploadControllerTest'`
Expected: FAIL (`MediaKind` not found, static `MediaTypes::mimes()` has no instance form, `types` missing from config).

- [ ] **Step 3: Implement**

`MediaKind`, the instance `MediaTypes` as in Interfaces (`describe()` keeps today's algorithm: inline types by kind, not by `image/` prefix), `Config::media()` validating `types` with the message above, `MediaLimits::types()`. Switch the callers: `MediaProcessor` uses `$this->limits->types()->accepts($mime)` and `MediaTypes::extensionOf()`, and its PDF branch tests `MediaTypes::kindOf($mime) === MediaKind::Attachment`; `UploadController::show` uses `$this->limits->types()`; remove `MediaTools::TYPES` and use `$this->limits->types()->names()` in `requestUpload` and `$this->limits->types()->describe()` in `uploadRejected`; `SiteTools::media()` uses `$limits->types()->names()`. Add `// 'types' => ['jpeg', 'png', 'webp', 'gif', 'pdf'],  // accepted file types; see docs/media.md` to `config.example.php` and a `media.types` row to `docs/configuration.md`.

- [ ] **Step 4: Run the whole suite**

Run: `scripts/test && scripts/lint`
Expected: all pass, no complexity error.

- [ ] **Step 5: Commit**

```bash
git add app/src/Media/MediaKind.php app/src/Media/MediaTypes.php app/src/Media/MediaLimits.php app/src/Config.php app/src/Media/MediaProcessor.php app/src/Media/UploadController.php app/src/Mcp/Tools/MediaTools.php app/src/Mcp/Tools/SiteTools.php app/config.example.php docs/configuration.md tests
git commit  # feat(media): choose the accepted file types in config
```

---

### Task 2: Attachments stored under a cleaned name

**Files:**
- Create: `app/src/Media/FileNames.php`
- Modify: `app/src/Media/ProcessedMedia.php`, `app/src/Media/MediaProcessor.php`, `app/src/Media/MediaLibrary.php:50-60,325-341`, `app/src/Media/UploadController.php:80-82,123-155`, `app/src/Media/MediaImporter.php:28-44`, `app/src/Render/ContentSnapshot.php:178-195`
- Test: `tests/Unit/Media/FileNamesTest.php`, `tests/Integration/Media/MediaProcessorTest.php`, `tests/Integration/Media/MediaLibraryTest.php`, `tests/Integration/Media/UploadControllerTest.php`, `tests/Integration/Media/MediaImporterTest.php`, `tests/Integration/Render/ContentSnapshotTest.php` (or wherever `media()` is tested now: `grep -rn "->media(" tests`)

**Interfaces:**
- Consumes: `MediaTypes::kindOf`, `MediaKind` (Task 1).
- Produces:
  - static `FileNames::slug(?string $name): string`: drop everything up to the last `/` or `\`, drop the last extension (`.xyz` at the end), NFD plus removal of `\p{Mn}` when `\Normalizer` exists, lower case, every run outside `[a-z0-9]` becomes `-`, cut to 60 bytes, trim `-`; `''` becomes `file`.
  - static `FileNames::fromHeader(string $value): ?string`: `rawurldecode`, null when longer than 1000 bytes before decoding, not valid UTF-8 after it, or empty.
  - static `FileNames::fromUrl(string $url): ?string`: last non-empty segment of the URL's path, `rawurldecode`d; null when none.
  - `ProcessedMedia` gains `public string $file` (the file name inside the staging folder, e.g. `original.jpg`, `price-list.pdf`), as the 3rd constructor argument after `$ext`.
  - `MediaProcessor::process(string $bytes, string $stagingDir, ?string $fileName = null): ProcessedMedia`: an attachment is written to `FileNames::slug($fileName) . '.' . $ext`.
  - `MediaLibrary::add(Actor $a, string $bytes, string $alt, ?string $caption = null, string $source = 'upload', ?string $sourceHost = null, ?string $fileName = null): AddResult`
  - `ContentSnapshot::media()` also returns `'mime' => string` and `'bytes' => int`.

- [ ] **Step 1: Write the failing tests**

`FileNamesTest`:
```php
public static function slugs(): array
{
    return [
        ['Price List 2026.xlsx', 'price-list-2026'],
        ['C:\\Users\\x\\Price List.xlsx', 'price-list'],
        ['../../x.php', 'x'],
        ['Příloha č. 1.pdf', 'priloha-c-1'],          // with intl; skip the case when \Normalizer is missing
        ['報告.pdf', 'file'],
        ['.pdf', 'file'],
        ['', 'file'],
        [null, 'file'],
        ['a.tar.gz', 'a-tar'],
        [str_repeat('a', 300) . '.pdf', str_repeat('a', 60)],
        [str_repeat('a', 59) . ' b.pdf', str_repeat('a', 59)],  // cut, then trimmed of '-'
    ];
}
/** @dataProvider slugs */
public function test_slug(?string $in, string $out): void { self::assertSame($out, FileNames::slug($in)); }

public function test_from_header(): void
{
    self::assertSame('Příloha.pdf', FileNames::fromHeader(rawurlencode('Příloha.pdf')));
    self::assertNull(FileNames::fromHeader('%C3%28'));          // invalid UTF-8
    self::assertNull(FileNames::fromHeader(str_repeat('a', 1001)));
    self::assertNull(FileNames::fromHeader(''));
}

public function test_from_url(): void
{
    self::assertSame('Price List.xlsx', FileNames::fromUrl('https://ex.com/files/Price%20List.xlsx?x=1'));
    self::assertNull(FileNames::fromUrl('https://ex.com/'));
}
```
`MediaProcessorTest::test_pdf_stored_as_is` becomes: `process(ImageFixtures::pdf(), $dir, 'Annual Report.pdf')` gives `$p->file === 'annual-report.pdf'` and that file holds the bytes; without a name, `file.pdf`. Image tests assert `$p->file === 'original.jpg'` (one existing test is enough).
`MediaLibraryTest`: `test_attachment_url_uses_its_name` (add a PDF with `fileName: 'Price List.pdf'`, `get()['url']` ends with `/price-list.pdf`) and `test_existing_original_pdf_entry_still_works` (write an entry with `file: "<id>/original.pdf"` and the file in place, as `DraftServiceTest:525` does; `list()`, `get()` and `purge(confirm: true)` work and the URL ends with `/original.pdf`).
`UploadControllerTest`: `test_multipart_file_name_is_kept` (an `UploadedFile` with client name `Report.pdf` gives a media URL ending `/report.pdf`), `test_raw_file_name_header_is_kept` (`X-File-Name: Annual%20Report.pdf` gives `/annual-report.pdf`), `test_bad_file_name_header_is_ignored` (`%C3%28` gives 201 and `/file.pdf`).
`MediaImporterTest::test_imported_pdf_is_named_from_the_url`: `https://example.com/docs/Price%20List.pdf` gives `/price-list.pdf`.
The `media()` test: a PDF entry gives `mime: 'application/pdf'` and its `bytes`.

- [ ] **Step 2: Run them to see them fail**

Run: `scripts/test --filter 'FileNamesTest|MediaProcessorTest|MediaLibraryTest|UploadControllerTest|MediaImporterTest|ContentSnapshot'`
Expected: FAIL (`FileNames` not found, `$p->file` undefined).

- [ ] **Step 3: Implement**

`FileNames` as in Interfaces. `MediaProcessor`: pass the name through; images set `file` to `original.<ext>`. `MediaLibrary::entryData` stores `'file' => "$id/{$pm->file}"`. `UploadController::receive` gets the name: multipart from `$file->getClientFilename()`, raw from `FileNames::fromHeader($r->getHeaderLine('X-File-Name'))` when the header is present; `multipartBytes`/`rawBytes` may return `[bytes, name]` or the name is read separately. Pick the simpler one. `MediaImporter` passes `FileNames::fromUrl($url)`. `ContentSnapshot::media()` adds `mime` and `bytes` from the entry (`(string) ($d['mime'] ?? '')`, `(int) ($d['bytes'] ?? 0)`).

- [ ] **Step 4: Run the whole suite**

Run: `scripts/test && scripts/lint`
Expected: all pass.

- [ ] **Step 5: Commit**

`feat(media): store attachments under the name they came with`

---

### Task 3: The new attachment types and their content checks

**Files:**
- Create: `app/src/Media/ZipEntries.php`, `app/src/Media/TypeSniffer.php`
- Modify: `app/src/Media/MediaTypes.php` (catalogue rows), `app/src/Media/MediaProcessor.php:46-58`, `tests/Support/ImageFixtures.php` (new fixtures)
- Test: `tests/Unit/Media/ZipEntriesTest.php`, `tests/Unit/Media/TypeSnifferTest.php`, `tests/Unit/Media/MediaTypesTest.php`, `tests/Integration/Media/MediaProcessorTest.php`

**Interfaces:**
- Consumes: `MediaTypes`, `MediaKind` (Task 1); `process(..., ?string $fileName)` and `FileNames` (Task 2).
- Produces:
  - Catalogue rows exactly as in the spec's table (names `zip docx xlsx pptx odt ods csv txt mp4`, kinds, MIME types, `mp4` with other extension `m4v`, names for people with their article). Catalogue order: the inline types, then `pdf zip docx xlsx pptx odt ods csv txt mp4`.
  - static `ZipEntries::names(string $bytes): ?list<string>`: the entry names from the central directory, or null when it cannot be read. No `ZipArchive`.
  - static `TypeSniffer::detect(string $bytes, ?string $fileName): ?string`: the catalogue MIME type of the content, or null. It does not look at the site's subset: `MediaProcessor` checks `accepts()` after it.

`ZipEntries::names` algorithm (the signature does not determine it):
1. Find the last `PK\x05\x06` (end of central directory, EOCD) in the last `22 + 65535` bytes; none gives null.
2. From the EOCD (`unpack('vdisk/vcdDisk/vcountHere/vcount/Vsize/Voffset/vcomment', ...)` at offset +4): when `count == 0xFFFF` or `size`/`offset == 0xFFFFFFFF`, read the ZIP64 locator (`PK\x06\x07`, 20 bytes right before the EOCD) and the ZIP64 EOCD record it points to (`PK\x06\x06`; count at +32 as `P`, size at +40, offset at +48).
3. Reject when `offset + size` exceeds the bytes or `count > 65535 * 16`.
4. Walk `count` headers from `offset`: each must start with `PK\x01\x02`; the name length is at +28, extra at +30, comment at +32 (`v`), the name at +46; advance by `46 + n + e + c`, staying inside `offset + size`. Any read past the end gives null.

`TypeSniffer::detect` rules:
- `finfo` MIME `application/zip` or any of the three OOXML MIME types: `ZipEntries::names()`; null gives null (the processor reports `corrupt` for a zip-looking file whose directory cannot be read: see Step 3); with `[Content_Types].xml` and `word/document.xml` it is DOCX, `xl/workbook.xml` XLSX, `ppt/presentation.xml` PPTX; otherwise `application/zip`.
- `text/plain` or `text/csv`: `text/csv` when `$fileName` ends in `.csv` (case-insensitive), else `text/plain`.
- Any other `finfo` MIME that is in the catalogue: that MIME. Everything else: null.

- [ ] **Step 1: Write the failing tests**

Fixtures in `ImageFixtures` (built with `ZipArchive` only inside tests, marking the test skipped when the class is missing): `zip()`, `docx()`, `xlsx()`, `pptx()` (minimal `[Content_Types].xml` plus the part, with `[Content_Types].xml` *last* so `finfo` says `application/zip`), `odt()`, `ods()` (stored `mimetype` entry first), `mp4()` (`"\0\0\0\x18ftypmp42\0\0\0\0mp42isom"` plus 64 zero bytes), `quicktime()` (brand `qt  `).
`ZipEntriesTest`: `test_lists_names` (`['a.txt', 'b/c.xml']`), `test_archive_comment` (`ZipArchive::setArchiveComment('x')`), `test_zip64_end_records` (a hand-built archive with one stored entry and ZIP64 EOCD plus locator, count field `0xFFFF`), `test_truncated_gives_null` (cut the fixture at half and at `strlen - 10`), `test_not_a_zip_gives_null` (`'hello'`, `''`).
`TypeSnifferTest`:
```php
self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', TypeSniffer::detect(ImageFixtures::docx(), null));
self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', TypeSniffer::detect(ImageFixtures::xlsx(), null));
self::assertSame('application/vnd.openxmlformats-officedocument.presentationml.presentation', TypeSniffer::detect(ImageFixtures::pptx(), null));
self::assertSame('application/zip', TypeSniffer::detect(ImageFixtures::zip(), 'x.docx'));     // the name never upgrades a type
self::assertSame('application/vnd.oasis.opendocument.text', TypeSniffer::detect(ImageFixtures::odt(), null));
self::assertSame('text/csv', TypeSniffer::detect("a,b\n1,2\n", 'Prices.CSV'));
self::assertSame('text/plain', TypeSniffer::detect("a,b\n1,2\n", 'prices.txt'));
self::assertSame('text/plain', TypeSniffer::detect("a,b\n1,2\n", null));
self::assertNull(TypeSniffer::detect('<html><body>x</body></html>', 'x.txt'));
self::assertSame('video/mp4', TypeSniffer::detect(ImageFixtures::mp4(), null));
self::assertNull(TypeSniffer::detect(ImageFixtures::quicktime(), 'x.mp4'));
self::assertSame('image/png', TypeSniffer::detect(ImageFixtures::png(4, 4), null));
```
`MediaProcessorTest`: `test_attachment_types_are_stored_as_they_came` (data provider over every attachment fixture with all types accepted: `$p->mime`, `$p->file === 'doc.<ext>'` for name `Doc.<anything>`, bytes unchanged, no variants, null width and height), `test_type_not_accepted_is_refused` (DOCX with `types: ['zip']` gives `unsupported_type`, nothing written), `test_unreadable_zip_is_corrupt` (`substr(ImageFixtures::docx(), 0, -10)` with `docx` and `zip` accepted gives `corrupt`).
`MediaTypesTest::test_describe` with the full catalogue: `'a JPEG, PNG, WebP or GIF image, a PDF, a ZIP archive, a Word document (DOCX), an Excel workbook (XLSX), a PowerPoint presentation (PPTX), an OpenDocument text (ODT), an OpenDocument spreadsheet (ODS), a CSV file, a text file, or an MP4 video'`.

- [ ] **Step 2: Run them to see them fail**

Run: `scripts/test --filter 'ZipEntriesTest|TypeSnifferTest|MediaTypesTest|MediaProcessorTest'`
Expected: FAIL (classes missing, catalogue rows missing).

- [ ] **Step 3: Implement**

The catalogue rows, `ZipEntries`, `TypeSniffer` as above. In `MediaProcessor::process`, replace the `finfo` lines with `TypeSniffer::detect($bytes, $fileName)`. When it returns null and `finfo` said `application/zip` or an OOXML type, throw `MediaRejected('corrupt', 'The file could not be read; it may be damaged or incomplete.')`. Otherwise refuse as `unsupported_type` like today, also when `!accepts()`. The rest of the attachment path is Task 2's. Keep the WebP check after detection.

- [ ] **Step 4: Run the whole suite**

Run: `scripts/test && scripts/lint`
Expected: all pass.

- [ ] **Step 5: Commit**

`feat(media): accept ZIP, Office, OpenDocument, CSV, text and MP4 as attachments`

---

### Task 4: Serving and the upload page

**Files:**
- Modify: `public_html/media/.htaccess:20-26`, `app/src/Media/MediaTypes.php` (new `accept()`), `app/src/Media/UploadController.php:53`, `app/templates-system/upload.js` (type check, header), `app/templates-system/upload.html.twig` (no structural change unless needed)
- Test: `tests/Http/HtaccessTest.php`, `tests/Unit/Media/MediaTypesTest.php`, `tests/Integration/Media/UploadControllerTest.php`

**Interfaces:**
- Consumes: catalogue (Task 3).
- Produces: `MediaTypes::accept(): string`: inline MIME types, then `.`-prefixed extensions of the accepted attachments (stored and other ones), comma-separated, e.g. `image/png,.pdf,.csv`.

- [ ] **Step 1: Write the failing tests**

`MediaTypesTest::test_accept`: `(new MediaTypes(['png', 'pdf', 'mp4']))->accept() === 'image/png,.pdf,.mp4,.m4v'`.
`UploadControllerTest`: the page's `accept="` uses `$limits->types()->accept()`; `test_upload_page_with_only_attachment_types` (config `types: ['pdf', 'csv']`): page says `Accepted: a PDF, or a CSV file` (today's `describe()` joining, unchanged), `accept=".pdf,.csv"`.
`HtaccessTest::test_media_never_executes`: also write `doc.docx`, `data.csv`, `clip.mp4` and `w800.webp`. Assert: each of `doc.docx`, `data.csv`, `clip.mp4`, `doc.pdf` has `content-disposition` starting `attachment` and the content type `application/vnd.openxmlformats-officedocument.wordprocessingml.document`, `text/csv; charset=utf-8`, `video/mp4`, `application/pdf`; `pic.jpg` and `w800.webp` have no `content-disposition`.

- [ ] **Step 2: Run them to see them fail**

Run: `scripts/test --filter 'MediaTypesTest|UploadControllerTest' && scripts/test-http`
Expected: FAIL (`accept()` missing; CSV without attachment and with Apache's default type).

- [ ] **Step 3: Implement**

`.htaccess`, inside `<IfModule mod_headers.c>`, in place of the PDF-only block:
```apache
    # Every file is a download, except the image types shown in pages (MediaKind::Inline).
    Header set Content-Disposition "attachment"
    <FilesMatch "(?i)\.(jpe?g|png|webp|gif)$">
        Header unset Content-Disposition
    </FilesMatch>
```
and, outside it, `<IfModule mod_mime.c>` with one `AddType` per attachment extension (`AddType "text/csv; charset=utf-8" .csv`, `AddType "text/plain; charset=utf-8" .txt`, the OOXML, ODF, ZIP, PDF and `video/mp4 .mp4 .m4v` types).
`upload.js`: `choose()` accepts a file when its name's extension is in `extensions`, or, when it has no extension, when `f.type` is one of the `accept` entries without a leading dot. The send adds `xhr.setRequestHeader('X-File-Name', encodeURIComponent(file.name))` when `file.name` is set. Update the comment at line 25 (`accept` now mixes MIME types and extensions).

- [ ] **Step 4: Run the suites**

Run: `scripts/test && scripts/lint && scripts/test-http`
Expected: all pass (`scripts/test-http` needs Docker).

- [ ] **Step 5: Commit**

`feat(media): serve every file but images as a download and let the upload page pick attachments`

---

### Task 5: Agents send the file themselves when they can

**Files:**
- Modify: `app/src/Mcp/Instructions.php:34`, `app/src/Mcp/Tools/MediaTools.php` (`request_upload` description, `requestUpload()` answer; "image or PDF" wording in `request_upload`, `import_media_from_url`)
- Test: `tests/Integration/Mcp/MediaToolsTest.php`, `tests/Integration/Mcp/McpEndpointTest.php`

**Interfaces:**
- Produces: `request_upload` answer gains `upload_hint: string`.

Exact copy:
- `Instructions::TEXT` line 34 becomes: `For images or files from the user, call request_upload. If you can read the file yourself (for example with a shell), POST its bytes to the url as the request body with the header X-File-Name (the file's name, percent-encoded); the answer is JSON. Otherwise give the user the link. Then call check_upload. Write alt text that describes the image; ask the user if you cannot tell. Ask the user before delete_media or purge_media.` (keep the `str_replace` for non-publishers working: it replaces the last sentence only).
- `request_upload` description: replace `Get a one-time link where the user uploads one image or PDF from their device.` with `Get a one-time link for one image or file. If you can read the file yourself (for example with a shell), POST its bytes to the url with the header X-File-Name; otherwise the user opens the link on their device.` Keep the rest.
- `upload_hint`: `sprintf('If you can read the file yourself: curl --data-binary @<file> -H "X-File-Name: <the file\'s name, percent-encoded>" "%s". The answer is JSON. Otherwise give the user the url.', $url)`.
- `import_media_from_url` description: `an image or PDF` becomes `an image or file`.

- [ ] **Step 1: Write the failing tests**

`MediaToolsTest`: in the existing `request_upload` test, `assertStringContainsString('curl --data-binary @<file>', $s['upload_hint'])` and `assertStringContainsString($s['url'], $s['upload_hint'])`; a new `test_agent_upload_by_post_completes` that POSTs a PNG raw body with `X-File-Name: logo.png` to the issued url through the `UploadController` the test already builds, then `check_upload` gives `done`.
`McpEndpointTest`: `assertStringContainsString('X-File-Name', $instructions)` for an editor and a publisher, and the editor text still ends its media sentence with `Ask the user before delete_media.`

- [ ] **Step 2: Run them to see them fail**

Run: `scripts/test --filter 'MediaToolsTest|McpEndpointTest'`
Expected: FAIL (`upload_hint` missing, the text has no `X-File-Name`).

- [ ] **Step 3: Implement the copy above**

- [ ] **Step 4: Run the whole suite**

Run: `scripts/test`
Expected: all pass.

- [ ] **Step 5: Commit**

`feat(mcp): let agents with a shell send the file to the upload link themselves`

---

### Task 6: Docs

**Files:**
- Modify: `docs/media.md`, `docs/recipes.md`, `docs/reference.md` (Known limitations), `docs/configuration.md` (row from Task 1: check the wording), `README.md` only if it lists the media types (`grep -n "PDF" README.md`)

- [ ] **Step 1: Write**

`docs/media.md`:
- The opening says: images (JPEG, PNG, WebP, GIF) and files for download. Which are accepted is set by `'media' => ['types' => [...]]`; the default is images and PDF. Add a table of every type name with its file types, and note which are images and which are files for download.
- Files for download: stored as they came, always downloaded (never shown in the page), named after the uploaded file (`/media/<id>/price-list.xlsx`); CSV and text are told apart by the file name, everything else by content.
- Under "Upload links": a paragraph for agents with a shell, with `curl --data-binary @price-list.xlsx -H "X-File-Name: price-list.xlsx" "<url>"` and its JSON answers.
- A "Not supported" section with the six items from the spec's Known limitations, each with its reason.

`docs/recipes.md`: a "Download link" recipe after the favicon one: a `media` field (`'file' => ['type' => 'media']`) and the markup:
```twig
{% set f = block.file ? media(block.file) : null %}
{% if f %}<a href="{{ f.url }}" download>{{ f.alt ?: 'Download' }}</a> ({{ f.mime|split('/')|last|upper }}, {{ (f.bytes / 1000)|round }} kB){% endif %}
```
Before writing, check the existing recipes for how a block field is reached (`block.` versus `entry.`) and use the same.
`docs/reference.md` Known limitations: one bullet, "**Media types:** SVG, AVIF, HEIC, video and audio in the page, and PDFs shown in the page are not supported; see [Images and files](media.md#not-supported)."

- [ ] **Step 2: Check the links**

Run: `grep -n "media.md#not-supported" docs/*.md` and open `docs/media.md` to confirm the heading `## Not supported` exists.
Expected: the anchor resolves.

- [ ] **Step 3: Commit**

`docs(media): describe attachment types, agent uploads and what is not supported`
