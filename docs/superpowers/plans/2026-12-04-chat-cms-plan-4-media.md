# Chat CMS Plan 4: Media Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Images and PDFs get into the site safely: the agent hands the user a one-time upload link (or imports a public URL), every file is checked by content, size and pixel count, images are re-encoded with orientation applied and given width variants, the result becomes a `media` entry in the draft, and editors manage the library (list, inspect, edit alt text, hide) while publishers can physically purge a file.

**Architecture:** One processing pipeline (`MediaProcessor`) turns untrusted bytes into files in a staging folder; one domain service (`MediaLibrary`) moves staged files into `public_html/media/<id>/`, deduplicates by SHA-256 and writes `media` entries through two new narrow `DraftService` methods, so draft revision and audit rules stay in one place. Bytes arrive by two paths only: the `/upload` page behind a single-use ticket (`UploadTickets`, on Plan 3's `AuthStore`) and `MediaImporter` on Plan 3's `SafeFetcher`. `MediaReferences` scans entry versions and release manifests to answer "where is this used" for `get_media`, `delete_media`, `purge_media` and the abandoned-upload sweep. Eight MCP tools expose it.

**Tech Stack:** PHP 8.3, `intervention/image` 4.4 (GD driver), `ext-gd`, `ext-fileinfo`, optional `ext-exif`, existing `mcp/sdk` 0.10, Twig (system page), Plan 3's `AuthStore` / `SafeFetcher` / `Router` / `Html`, PHPUnit 12, Docker.

**Spec:** `docs/superpowers/specs/2026-12-03-chat-managed-website-design.md` — §11 (media), §7 last bullet, §9 media tools, §14 upload rows; **§18 wins** where it differs. Roadmap: `docs/superpowers/plans/2026-12-03-chat-cms-roadmap.md`.

## Global Constraints

- Plans 1–3 Global Constraints still apply (PHP 8.3, `declare(strict_types=1)`, namespace `ChatCms\`, no DB, Composer never on the host, snake_case for agent-facing names, no filesystem paths, secrets or stack traces in responses).
- **Do not open, copy or imitate `~/Documents/chat-cms-prototype`.**
- `gd` and `fileinfo` become **required** extensions (add `ext-gd`, `ext-fileinfo` to `composer.json`); `exif` stays optional.
- **Allowed types, decided by content only** (`finfo` on the bytes, never the client's name or `Content-Type`): `image/jpeg` → `jpg`, `image/png` → `png`, `image/webp` → `webp`, `image/gif` → `gif`, `application/pdf` → `pdf`. **SVG is never accepted.** For images, `getimagesizefromstring()` must report the same type as `finfo`, otherwise the file is rejected (polyglot guard).
- **Limits:** `max_bytes` default 10 MB (10 000 000), effective value = min(config, `post_max_size`, `upload_max_filesize`); `max_pixels` default 25 000 000, effective value = min(config, ⌊(`memory_limit` − 48 MiB) / 12⌋) when `memory_limit` ≠ −1 (divisor raised from 10 after the final review measured the peak; see the README). The pixel check reads the header **before** any decoding.
- **Every image is re-encoded with GD** (static GIF included); the original bytes are never stored for images except **animated GIFs**, which are stored as-is after their first frame decodes. EXIF orientation is applied to the pixels before encoding when `exif` is loaded; otherwise the result carries the warning `orientation_not_checked`. Transparency survives for PNG and WebP. PDFs are stored as-is.
- **Variants:** widths from config, default `[800, 1600]`, only those strictly smaller than the image width; encoded as WebP when GD can write WebP (`imagetypes() & IMG_WEBP`), else in the original's format (PNG for static GIF). No variants for animated GIFs or PDFs. Quality: 88 for the re-encoded original (JPEG/WebP), 82 for variants.
- **Storage:** `public_html/media/<id>/original.<ext>` and `public_html/media/<id>/w<width>.<ext>`; id `m_` + 12 lowercase hex from `random_bytes`; extension from the detected type only. Files are staged in `public_html/media/.staging/<random>/` and moved into place with one `rename()` of the folder.
- **Media entry data** (the built-in `media` type from Plan 1): `{file: "<id>/original.<ext>", variants: {"800": "<id>/w800.webp", …}, mime, width?, height?, bytes, sha256, alt, caption?}`. `sha256` is of the **received** bytes (dedupe key). `width`/`height` are after orientation.
- **Alt text:** required (1–500 characters after trimming) for images, optional for PDFs; caption ≤ 1000 characters.
- **Upload tickets:** 128-bit random (`bin2hex(random_bytes(16))`), bound to the requesting user (provider, uid, client), 15 min, consumed by a successful upload; a rejected upload gives the ticket back with one fewer attempt, 3 attempts in total. The allow-list is re-checked when the file arrives.
- **Uploads are public by direct link immediately**, before publish (accepted by the user, spec §11). README and `describe_site` say so.
- **Physical deletion** happens only in `purge_media` (publisher, `confirm: true`) and in the abandoned-upload sweep (never referenced by any non-media entry version, older than 7 days). `delete_media` only removes the entry from the draft.
- Agent-facing errors are `DomainError`s with details (Plan 2's `ErrorPresenter`); the `/upload` page shows a plain message and never a path.

## Review Focus

1. **A file that is two things at once** (JPEG with PHP in a comment, GIF/PHP polyglot, PDF named `.php`, HTML labelled as an image, SVG) → either rejected, or stored under a server-chosen image/PDF extension with the payload gone (re-encoded) and never executed from `media/`. → Task 2 (`polyglot_jpeg_loses_payload`, `rejects_svg_html_and_mismatched_type`), Task 5 (`php_in_media_is_not_executed`).
2. **A phone photo taken in portrait** (EXIF orientation 6) → stored upright: width and height swapped, EXIF gone. → Task 2 (`exif_orientation_is_applied_and_stripped`).
3. **A decompression bomb** (small file, 20 000 × 20 000 px header) or a file just over the byte limit → rejected before decoding with a message asking for a smaller file; nothing staged is left behind. → Task 2 (`pixel_limit_checked_before_decoding`, `byte_limit`), Task 3 (`rejected_upload_leaves_no_files`).
4. **The same upload link used twice, after 15 minutes, by a removed user, or reused after a rejected file** → second success impossible; expired and removed users get a clear page; a rejected file leaves the link usable for the remaining attempts. → Task 5 (`ticket_rules`).
5. **Deleting or purging media still in use** → `delete_media` refuses while the draft uses it (listing where); `purge_media` without `confirm` only reports the releases and versions that would break; old releases and versions are never silently broken by the sweep. → Task 4 (`delete_refuses_when_draft_uses_it`, `purge_reports_impact_then_deletes`, `sweep_keeps_anything_ever_referenced`).

---

## File Structure

```
app/src/Media/
  MediaLimits.php        effective max_bytes / max_pixels / variant widths / capabilities (webp, exif)
  MediaProcessor.php     bytes → ProcessedMedia in a staging folder (sniff, limits, orient, re-encode, variants)
  ProcessedMedia.php     value object
  MediaLibrary.php       add (dedupe, move into place, draft entry), list, get, update, delete, purge, sweepAbandoned
  AddResult.php          value object returned by MediaLibrary::add
  MediaReferences.php    which entry versions / releases / draft entries mention a media id
  MediaImporter.php      import from URL via SafeFetcher, then MediaLibrary::add
  UploadTickets.php      issue / peek / claim / give back tickets and upload status (AuthStore kinds upload_tickets, uploads)
  UploadController.php   GET/POST /upload
app/src/Error/MediaRejected.php   reason code + message
app/src/Error/MediaInUse.php      media id + where used
app/src/Mcp/Tools/MediaTools.php  the eight media tools
app/templates-system/upload.html.twig, upload-done.html.twig
public_html/media/.htaccess        shipped (only file in media/ that is committed)
```
Modified: `composer.json`/lock, `app/src/Config.php`, `app/config.example.php`, `app/src/Paths.php`, `app/src/App.php`, `app/src/Draft/DraftService.php`, `app/src/Mcp/McpEndpoint.php` (register tools), `app/src/Mcp/Tools/SiteTools.php`, `app/src/Mcp/Instructions.php`, `app/src/Mcp/ErrorPresenter.php`, `public_html/index.php`, `public_html/.htaccess`, `.gitignore`, `README.md`.

**Rulings taken in this plan (deviations from the spec text):**
- Tickets live in `data/auth/upload_tickets/` (Plan 3's `AuthStore`, with its locked single-use `take`) instead of a separate `data/tickets/`; both folders are excluded from backups in Plan 5 anyway.
- `curl` is already required since Plan 3, so `import_media_from_url` is always available; there is no "disabled" state for it.
- The `hidden` field Plan 1 put in the media schema stays unused: hiding is removal from the draft manifest, like deleting a page; the versions remain.
- A purged media id is never reused; uploading the same bytes again after a purge creates a new id (dedupe skips ids whose folder is gone).
- Automatic scheduling of `sweepAbandoned` is Plan 5's hourly clean-up; this plan delivers and tests the method.

---

### Task 1: Dependency, media config and limits

**Files:**
- Modify: `composer.json` (+ lock), `app/src/Config.php`, `app/config.example.php`, `app/src/Paths.php`, `tests/Unit/ConfigTest.php`
- Create: `app/src/Media/MediaLimits.php`
- Test: `tests/Unit/Media/MediaLimitsTest.php`

**Interfaces — Produces:**
```php
// Config gains:
public array $media;   // ['max_bytes' => int, 'max_pixels' => int, 'variant_widths' => list<int>, 'allow_http_import' => bool], defaults 10_000_000, 25_000_000, [800, 1600], false
// Paths gains:
public function media(): string;          // {public}/media
public function mediaStaging(): string;   // {public}/media/.staging
final class MediaLimits {
    /** @param ?\Closure(string $iniName): string $ini default ini_get; @param ?\Closure(): array{webp:bool, exif:bool} $caps */
    public function __construct(Config $c, ?\Closure $ini = null, ?\Closure $caps = null) {}
    public function maxBytes(): int; public function maxPixels(): int;
    /** @return list<int> ascending */ public function variantWidths(): array;
    public function webp(): bool;            // GD can write WebP
    public function exif(): bool;            // exif_read_data exists
    public static function iniBytes(string $v): int;   // "8M" → 8388608, "1G", "512K", "-1" → -1, "0" → 0
}
```
`Config::fromFile` validates `media` (each key optional; `max_bytes` and `max_pixels` positive ints; `variant_widths` 1–4 distinct ints in 100–4000; `allow_http_import` bool) → `SchemaError` naming the key. Composer: `intervention/image:^4.4`, `ext-gd`, `ext-fileinfo`.

- [ ] **Step 1: Add the dependency** — `docker compose run --rm dev composer require intervention/image:^4.4 ext-gd:* ext-fileinfo:*`; `./t` stays green.
- [ ] **Step 2: Write the failing tests**
```php
// ConfigTest
public function test_media_defaults_and_validation(): void { /* absent → defaults above; variant_widths [50] → SchemaError mentioning media.variant_widths; max_bytes 0 → SchemaError; allow_http_import "yes" → SchemaError */ }
// MediaLimitsTest
public function test_ini_bytes(): void { self::assertSame(8388608, MediaLimits::iniBytes('8M')); self::assertSame(1073741824, MediaLimits::iniBytes('1G')); self::assertSame(524288, MediaLimits::iniBytes('512K')); self::assertSame(-1, MediaLimits::iniBytes('-1')); self::assertSame(1000, MediaLimits::iniBytes('1000')); }
public function test_max_bytes_is_capped_by_php_limits(): void { /* config 10_000_000, post_max_size 8M, upload_max_filesize 2M → 2097152; both 0 or -1 → 10_000_000 */ }
public function test_max_pixels_follows_memory_limit(): void { /* memory_limit 128M → intdiv(128*1048576 - 48*1048576, 12) = 6990506; 1G → 25_000_000 (config wins); -1 → 25_000_000 */ }
```
- [ ] **Step 3: Run** `docker compose run --rm dev app/vendor/bin/phpunit tests/Unit/Media/MediaLimitsTest.php tests/Unit/ConfigTest.php` → FAIL. **Step 4: Implement.** **Step 5: Run** → PASS; `./t` green.
- [ ] **Step 6: Commit** — `feat(media): add media config, limits and the image library`

---

### Task 2: Processing pipeline

**Files:**
- Create: `app/src/Media/{MediaProcessor,ProcessedMedia}.php`, `app/src/Error/MediaRejected.php`, `tests/Support/ImageFixtures.php`
- Test: `tests/Integration/Media/MediaProcessorTest.php`

**Interfaces — Consumes:** `MediaLimits` (Task 1). **Produces:**
```php
final class MediaRejected extends DomainError {
    public function __construct(public readonly string $reason, string $message) {}   // reason ∈ too_large, empty, unsupported_type, type_mismatch, too_many_pixels, corrupt
}
final readonly class ProcessedMedia {
    public function __construct(
        public string $mime, public string $ext, public ?int $width, public ?int $height,
        public string $sha256,          // of the received bytes
        public int $bytes,              // size of the stored original
        /** @var array<int,string> width => file name inside the staging dir, e.g. 800 => 'w800.webp' */ public array $variants,
        /** @var list<string> e.g. 'orientation_not_checked' */ public array $warnings,
    ) {}
}
final class MediaProcessor {
    public function __construct(MediaLimits $limits) {}
    /** Writes original.<ext> and the variants into $stagingDir (must exist, empty). @throws MediaRejected */
    public function process(string $bytes, string $stagingDir): ProcessedMedia;
}
// tests/Support/ImageFixtures.php — built with GD at test time, no binary fixtures in git:
final class ImageFixtures {
    public static function jpeg(int $w, int $h): string; public static function png(int $w, int $h, bool $alpha = false): string;
    public static function webp(int $w, int $h): string; public static function gif(int $w, int $h): string;
    public static function animatedGif(int $w, int $h, int $frames = 2): string;   // two GD frames joined with a NETSCAPE2.0 loop block
    public static function jpegWithOrientation(int $w, int $h, int $orientation): string;  // inserts an APP1 Exif segment (big-endian TIFF, one IFD0 entry 0x0112 SHORT) after SOI
    public static function pngHeaderClaiming(int $w, int $h): string;              // valid signature + IHDR with these dimensions, truncated after it
    public static function pdf(): string;                                          // minimal "%PDF-1.4 … %%EOF"
}
```
Order of checks in `process`: empty → `empty`; `strlen > maxBytes` → `too_large`; `finfo` type not in the allow-list → `unsupported_type`; image whose `getimagesizefromstring` type differs → `type_mismatch`; `w*h > maxPixels` → `too_many_pixels` (message names both numbers and asks for a smaller image); decode failure → `corrupt`. Use Intervention's GD driver for decode/orient/scale/encode; **confirm the v4 option and method names** (orientation handling, metadata stripping, `scaleDown`/`encodeUsingFormat`) in `app/vendor/intervention/image/src` before writing the calls. Animated GIF = more than one image descriptor; validate by decoding the first frame with `imagecreatefromstring`, then copy the bytes. Messages are written for a person ("This image is 20000 × 20000 pixels; the limit is 25 megapixels. Please upload a smaller image.").

- [ ] **Step 1: Write the failing tests**
```php
public function test_jpeg_is_reencoded_with_variants(): void { $p = $proc->process(ImageFixtures::jpeg(2000, 1000), $dir);
    self::assertSame(['image/jpeg', 'jpg', 2000, 1000], [$p->mime, $p->ext, $p->width, $p->height]); self::assertSame([800 => 'w800.webp', 1600 => 'w1600.webp'], $p->variants);
    self::assertSame(800, getimagesize("$dir/w800.webp")[0]); self::assertSame(hash('sha256', $bytes), $p->sha256); self::assertFileExists("$dir/original.jpg"); }
public function test_no_variant_at_or_above_original_width(): void { /* 800×600 → variants [] */ }
public function test_png_alpha_survives(): void { /* png(1000,10,alpha) → original.png and w800.webp keep a transparent pixel (imagecolorat alpha 127) */ }
public function test_exif_orientation_is_applied_and_stripped(): void {   // Review Focus 2; markTestSkipped when !function_exists('exif_read_data')
    $p = $proc->process(ImageFixtures::jpegWithOrientation(40, 20, 6), $dir); self::assertSame([20, 40], [$p->width, $p->height]);
    self::assertFalse(@exif_read_data("$dir/original.jpg")['Orientation'] ?? false); }
public function test_without_exif_it_warns(): void { /* MediaLimits caps closure exif=false → warnings ['orientation_not_checked'] */ }
public function test_polyglot_jpeg_loses_payload(): void {   // Review Focus 1
    $bytes = ImageFixtures::jpeg(50, 50); $bytes = substr($bytes, 0, 2) . "\xFF\xFE\x00\x14<?php echo 1; ?>  " . substr($bytes, 2);   // COM segment
    $proc->process($bytes, $dir); self::assertStringNotContainsString('<?php', file_get_contents("$dir/original.jpg")); }
public function test_rejects_svg_html_and_mismatched_type(): void { /* '<svg xmlns="http://www.w3.org/2000/svg"/>' → unsupported_type; '<html><body>x' → unsupported_type; "GIF89a" + random bytes → corrupt or type_mismatch; nothing written to $dir */ }
public function test_pixel_limit_checked_before_decoding(): void {   // Review Focus 3
    $this->expectExceptionObject(new MediaRejected('too_many_pixels', '')); /* compare reason only */ $proc->process(ImageFixtures::pngHeaderClaiming(20000, 20000), $dir); }
public function test_byte_limit_and_empty(): void { /* maxBytes 1000 via config → 1001 bytes too_large; '' → empty */ }
public function test_animated_gif_kept_as_is(): void { $b = ImageFixtures::animatedGif(30, 30); $p = $proc->process($b, $dir); self::assertSame($b, file_get_contents("$dir/original.gif")); self::assertSame([], $p->variants); }
public function test_static_gif_is_reencoded(): void { /* original.gif differs from input bytes, still a GIF */ }
public function test_pdf_stored_as_is(): void { $p = $proc->process(ImageFixtures::pdf(), $dir); self::assertSame(['application/pdf', 'pdf', null, null, []], [$p->mime, $p->ext, $p->width, $p->height, $p->variants]); }
public function test_falls_back_to_original_format_without_webp(): void { /* caps webp=false: jpeg(2000,1000) → w800.jpg; static gif → w800.png */ }
```
- [ ] **Step 2: Run** `docker compose run --rm dev app/vendor/bin/phpunit tests/Integration/Media/MediaProcessorTest.php` → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(media): add the upload processing pipeline`

---

### Task 3: Media library — add, dedupe, list, get, update

**Files:**
- Create: `app/src/Media/{MediaLibrary,MediaReferences}.php`
- Modify: `app/src/Draft/DraftService.php`, `app/src/App.php`
- Test: `tests/Integration/Media/MediaLibraryTest.php`, `tests/Integration/Media/MediaReferencesTest.php`, `tests/Integration/Draft/DraftServiceTest.php` (media methods)

**Interfaces — Consumes:** `MediaProcessor`, `ProcessedMedia`, `MediaLimits` (Tasks 1–2); `EntryStore`, `ManifestStore`, `WriteLock`, `AuditLog`, `Clock`, `Paths` (Plan 1). **Produces:**
```php
// DraftService gains (the only way to write the built-in media type; the existing entry methods keep refusing it):
/** Validates against the media schema, appends a version, puts it in the draft, bumps revision/changedAt, audits $action. Takes the write lock unless $locked. @return int version */
public function putMedia(?Actor $a, string $id, array $data, ?int $baseVersion, string $action, bool $locked = false): int;
/** Removes media/<id> from the draft (revision/changedAt/audit). No-op if absent. */
public function removeMedia(?Actor $a, string $id, string $action, bool $locked = false): void;

final class MediaReferences {
    public function __construct(Paths $p, EntryStore $e, ManifestStore $m) {}
    /** @return list<string> draft keys (type/id) whose current version mentions $id */ public function inDraft(string $id): array;
    /** @return list<string> keys in the live release that mention $id */ public function inLive(string $id): array;
    /** @return list<string> release ids whose manifest points at a version mentioning $id */ public function inReleases(string $id): array;
    /** @return list<string> "type/id@vN" for every non-media version mentioning $id */ public function inVersions(string $id): array;
    /** @return array<string,true> every media id mentioned by any non-media version */ public function everReferenced(): array;
}   // "mentions" = the version's data, JSON-encoded, contains the id (regex m_[0-9a-f]{12}); over-matching only keeps files longer, which is safe

final readonly class AddResult { public function __construct(public string $id, public bool $deduplicated, /** @var list<string> */ public array $warnings) {} }   // app/src/Media/AddResult.php
final class MediaLibrary {
    public function __construct(Paths $p, MediaProcessor $proc, DraftService $draft, ManifestStore $m, EntryStore $e, MediaReferences $refs, WriteLock $lock, AuditLog $audit, Clock $clock) {}
    /** Process, then under the write lock: dedupe by sha256, else move the staging folder to media/<id> and putMedia. @throws MediaRejected */
    public function add(Actor $a, string $bytes, string $alt, ?string $caption = null, string $source = 'upload'): AddResult;
    /** @return list<array{id:string, url:string, mime:string, width:?int, height:?int, bytes:int, alt:string, caption:?string, version:int, at:string}> draft media, newest first */
    public function list(int $limit = 100, int $offset = 0): array;
    /** @return array{id,url,mime,width,height,bytes,alt,caption,version,variants:array<int,string>, used_in_draft:list<string>, used_live:list<string>} urls are site-relative /media/... @throws NotFound */
    public function get(string $id): array;
    /** @throws Conflict|ValidationFailed|NotFound */ public function update(Actor $a, string $id, int $baseVersion, ?string $alt, ?string $caption): int;
}
```
Rules: ids checked with `Ids::mediaId` before any path use. Dedupe looks at every `entries/media/<id>` whose `media/<id>/` folder still exists and whose latest version has the same `sha256`: if it is in the draft → return it (`deduplicated: true`, staging removed); if it was removed from the draft → `putMedia` its latest data again (keeping its alt) and return it. Audit actions `media.add`, `media.update`, `media.restore` (re-added by dedupe). Alt/caption rules from Global Constraints → `ValidationFailed` with paths `/alt`, `/caption`. The staging folder is removed in a `finally` on every failure.

- [ ] **Step 1: Write the failing tests**
```php
public function test_add_creates_files_and_draft_entry(): void { $r = $lib->add(Actors::editor(), ImageFixtures::jpeg(1000, 500), 'A red square');
    self::assertMatchesRegularExpression('/^m_[0-9a-f]{12}$/', $r->id); self::assertFileExists("$public/media/{$r->id}/original.jpg"); self::assertFileExists("$public/media/{$r->id}/w800.webp");
    $e = $draft->get('media', $r->id); self::assertSame(['file' => "{$r->id}/original.jpg", 'variants' => ['800' => "{$r->id}/w800.webp"]], array_intersect_key($e->data, ['file' => 1, 'variants' => 1]));
    self::assertTrue($draft->mediaExists($r->id)); /* draft revision +1; audit has media.add */ }
public function test_same_bytes_deduplicate(): void { $b = ImageFixtures::png(10, 10); $a = $lib->add($ed, $b, 'x'); $c = $lib->add($ed, $b, 'y'); self::assertSame($a->id, $c->id); self::assertTrue($c->deduplicated); /* one folder under media/ besides .staging */ }
public function test_rejected_upload_leaves_no_files(): void { /* add('<svg…') → MediaRejected; media/ has no id folder and .staging is empty; draft revision unchanged */ }   // Review Focus 3
public function test_alt_rules(): void { /* image with alt '  ' → ValidationFailed /alt; pdf with alt '' → ok (its empty variants must validate as an object); caption 1001 chars → /caption */ }
public function test_entry_tools_still_refuse_media(): void { /* $draft->save($ed, 'media', $id, [...], 1) → NotAllowed */ }
public function test_update_alt_with_base_version(): void { /* update(v1, alt 'New') → 2; update(v1, …) again → Conflict */ }
public function test_list_and_get_with_usage(): void { /* add image; save page with hero.image = id; get(id).used_in_draft == ['page/home']; used_live == [] until published; list() contains it with url '/media/<id>/original.jpg' */ }
// MediaReferencesTest
public function test_references_across_versions_and_releases(): void { /* page v1 uses m_a, v2 not; publish r_0001 with v1; inDraft(m_a) == []; inVersions(m_a) == ['page/home@v1']; inReleases(m_a) == ['r_0001']; everReferenced has m_a; media entries themselves never count */ }
```
- [ ] **Step 2: Run** `docker compose run --rm dev app/vendor/bin/phpunit tests/Integration/Media tests/Integration/Draft/DraftServiceTest.php` → FAIL. **Step 3: Implement** (wire `MediaLimits`, `MediaProcessor`, `MediaReferences`, `MediaLibrary` into `App` as public readonly `media`). **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(media): add the media library with dedupe and usage lookup`

---

### Task 4: Delete, purge and the abandoned-upload sweep

**Files:**
- Modify: `app/src/Media/MediaLibrary.php`
- Create: `app/src/Error/MediaInUse.php`
- Test: `tests/Integration/Media/MediaLifecycleTest.php`

**Interfaces — Produces:**
```php
final class MediaInUse extends DomainError { public function __construct(public readonly string $mediaId, /** @var list<string> */ public readonly array $usedBy) {} }
// MediaLibrary gains:
/** Removes from the draft only; files stay. @throws MediaInUse when inDraft() is not empty, NotFound when not in the draft */
public function delete(Actor $a, string $id): void;
/** Publisher only (Forbidden otherwise). Without $confirm: returns the impact and changes nothing. With $confirm: refuses with MediaInUse while the draft uses it, else deletes media/<id>/ and removes the entry from the draft, audits media.purge with the impact.
 *  @return array{purged:bool, live_affected:bool, releases:list<string>, versions:list<string>} */
public function purge(Actor $a, string $id, bool $confirm): array;
/** Deletes media never referenced by any non-media version (MediaReferences::everReferenced) whose first version is older than 7 days; also removes it from the draft (audit media.sweep, actor null). Clears media/.staging folders older than 1 hour. @return list<string> swept ids */
public function sweepAbandoned(): array;
```
- [ ] **Step 1: Write the failing tests**
```php
public function test_delete_refuses_when_draft_uses_it(): void {   // Review Focus 5
    /* page uses id → delete → MediaInUse with usedBy ['page/home']; remove it from the page; delete → ok; mediaExists false; file still on disk; get_draft_changes shows media/<id> */ }
public function test_deleted_media_comes_back_on_reupload(): void { /* delete then add same bytes → same id, back in the draft, deduplicated true */ }
public function test_purge_reports_impact_then_deletes(): void {   // Review Focus 5
    /* page v1 uses id, published as r_0001, then page edited to drop it; purge(confirm:false) → ['purged'=>false,'live_affected'=>true,'releases'=>['r_0001'],'versions'=>['page/home@v1']] and the folder exists;
       purge(confirm:true) → folder gone, not in draft, audit media.purge; editor calling purge → Forbidden; re-adding the same bytes → a new id */ }
public function test_sweep_keeps_anything_ever_referenced(): void {   // Review Focus 5
    /* A unused 8 days old → swept; B used only by an old page version, 8 days → kept; C unused 2 days → kept; stale .staging/x older than 1 h → removed */ }
```
- [ ] **Step 2: Run** `docker compose run --rm dev app/vendor/bin/phpunit tests/Integration/Media/MediaLifecycleTest.php` → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(media): add delete, purge and the abandoned-upload sweep`

---

### Task 5: Upload tickets, the `/upload` page and `media/.htaccess`

**Files:**
- Create: `app/src/Media/{UploadTickets,UploadController}.php`, `app/templates-system/{upload,upload-done}.html.twig`, `public_html/media/.htaccess`
- Modify: `public_html/index.php`, `public_html/.htaccess`, `.gitignore`, `tests/Http/SmokeTest.php`
- Test: `tests/Integration/Media/UploadTicketsTest.php`, `tests/Integration/Media/UploadControllerTest.php`

**Interfaces — Consumes:** `AuthStore` (Plan 3), `ActorResolver` (Plan 2), `MediaLibrary::add`, `Html`, `Router`. **Produces:**
```php
final class UploadTickets {
    public const TTL = 900; public const ATTEMPTS = 3;
    public function __construct(AuthStore $s, Clock $c) {}
    /** @return array{upload_id:string, url_token:string, expires_at:string} url_token is the secret ticket; upload_id is the non-secret handle for check_upload */
    public function issue(array $claims /* provider, uid, client */, string $alt, string $purpose): array;
    /** Ticket data without consuming it, or null (missing/expired). @return ?array{upload_id,claims,alt,purpose,attempts_left,expires_at} */
    public function peek(string $ticket): ?array;
    public function claim(string $ticket): ?array;                       // atomic take
    public function giveBack(string $ticket, array $data, string $reason): void;   // attempts_left-1; re-put with the remaining TTL when > 0; records the rejection on the upload status
    public function complete(string $uploadId, string $mediaId, array $warnings): void;
    /** @return array{status:'waiting'|'done'|'rejected'|'expired', media_id?:string, reason?:string, attempts_left?:int, warnings?:list<string>} */
    public function status(string $uploadId): array;
}   // AuthStore kinds: upload_tickets (key = ticket, TTL 900) and uploads (key = upload_id, TTL 86400)
final class UploadController {
    public function __construct(UploadTickets $t, ActorResolver $actors, MediaLibrary $lib, MediaLimits $limits, Html $html) {}
    public function show(ServerRequestInterface $r): ResponseInterface;    // GET /upload?t=
    public function receive(ServerRequestInterface $r): ResponseInterface; // POST /upload?t=
}
```
Behaviour:
- `GET /upload?t=<ticket>`: valid → page with the purpose, the alt text that will be used, accepted types, max size, attempts left, a `multipart/form-data` form (field `file`) posting to the same URL; no JavaScript. Missing/expired/used → 410 page "This upload link has expired or was already used. Ask the chat for a new one." `Cache-Control: no-store`, `Referrer-Policy: no-referrer` (via `Html`).
- `POST /upload?t=<ticket>`: claim the ticket; re-check the allow-list with `ActorResolver::resolve($claims)` (NotAllowed → 403 page, ticket not given back); body is the `file` part of a multipart request, otherwise the raw request body (read at most `maxBytes + 1`). PHP upload errors `UPLOAD_ERR_INI_SIZE`/`FORM_SIZE` and an empty multipart (post_max_size exceeded) → `too_large`/`empty`. `MediaRejected` → `giveBack`, status 422. Success → `complete`, 201. Multipart requests get HTML (`upload-done` with "Uploaded. You can go back to the chat." or the rejection message and attempts left); other requests get JSON `{"status":"done","media_id":…}` or `{"status":"rejected","reason":…,"message":…,"attempts_left":…}`.
- Routes `GET /upload` and `POST /upload` are registered in `index.php` **always** (sign-in not required). `.htaccess`: `RewriteRule ^upload$ index.php [L]` and exclude `^/media/` from the release catch-all.
- `public_html/media/.htaccess` (this exact content):
```apache
# Uploaded files only: nothing here may ever run as code. Works under mod_php, PHP-FPM and LiteSpeed.
Options -Indexes -ExecCGI
<IfModule mod_php.c>
    php_flag engine off
</IfModule>
<IfModule mod_php7.c>
    php_flag engine off
</IfModule>
SetHandler default-handler
RemoveHandler .php .php3 .php4 .php5 .php7 .php8 .phtml .phar .pht .phps .cgi .pl .py .sh
RemoveType .php .php3 .php4 .php5 .php7 .php8 .phtml .phar .pht .phps
<FilesMatch "(?i)\.(php\d?|phtml|phar|pht|phps|cgi|pl|py|sh|htaccess|htpasswd)$">
    Require all denied
</FilesMatch>
<FilesMatch "^\.">
    Require all denied
</FilesMatch>
# Files being processed sit in .staging/ for a moment; never serve them.
RedirectMatch 404 "/media/\."
<IfModule mod_headers.c>
    Header set X-Content-Type-Options "nosniff"
    Header set Content-Security-Policy "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox"
    Header set Cache-Control "public, max-age=31536000, immutable"
    <FilesMatch "(?i)\.pdf$">
        Header set Content-Disposition "attachment"
    </FilesMatch>
</IfModule>
```
- `.gitignore`: `/public_html/media/*` and `!/public_html/media/.htaccess`.

- [ ] **Step 1: Write the failing tests**
```php
// UploadTicketsTest — Review Focus 4
public function test_ticket_rules(): void { /* issue → peek ok; claim → data; claim again → null; giveBack ×2 then third claim+giveBack → peek null (3 attempts); +901 s → peek null and status expired; status after complete → done with media_id; ticket and upload_id differ; 32 hex chars */ }
// UploadControllerTest (ServerRequest built with nyholm; FixedClock; App from TempSite::createFromShipped)
public function test_raw_upload_creates_media(): void { /* POST raw jpeg → 201 JSON media_id; status(upload_id) done; second POST same ticket → 410 */ }
public function test_multipart_upload_html(): void { /* UploadedFile in field file → 201 text/html containing "Uploaded" */ }
public function test_rejection_keeps_ticket_for_remaining_attempts(): void { /* POST svg → 422 JSON reason unsupported_type attempts_left 2; POST jpeg → 201 */ }
public function test_removed_user_is_refused(): void { /* ticket for bob, config without bob → 403, no media created */ }
public function test_get_page_and_expired_page(): void { /* GET valid → 200 with purpose (escaped: purpose '<b>x</b>' appears as &lt;b&gt;), form enctype multipart; expired → 410 */ }
// SmokeTest (php -S, real index.php) additions
public function test_upload_endpoint_end_to_end(): void { /* issue ticket via UploadTickets on the test site's data dir; curl-like POST raw PNG to /upload?t=… → 201; GET /media/<id>/original.png → 200 image/png */ }
```
- [ ] **Step 2: Run** `docker compose run --rm dev app/vendor/bin/phpunit tests/Integration/Media/UploadTicketsTest.php tests/Integration/Media/UploadControllerTest.php` → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `./t` green (incl. Http).
- [ ] **Step 5: See it work on Apache** (`docker compose up -d web`, mod_php): issue a ticket (`docker compose run --rm dev php -r '…'` or a short script under the scratchpad), upload a JPEG with `curl --data-binary @photo.jpg`, open `/media/<id>/original.jpg` (200, `X-Content-Type-Options: nosniff`, long cache); `test_php_in_media_is_not_executed`: copy a file `x.php` containing `<?php echo "RAN";` into `public_html/media/m_000000000000/` → `GET` returns 403 and never `RAN`; a PDF answers with `Content-Disposition: attachment`; `GET /media/.staging/` → 404; `GET /media/` → 403/404, not a listing. Record the outputs in the task report; remove the probe file; `docker compose down`.
- [ ] **Step 6: Commit** — `feat(media): add one-time upload links and lock down the media folder`

---

### Task 6: Import from URL

**Files:**
- Create: `app/src/Media/MediaImporter.php`
- Test: `tests/Integration/Media/MediaImporterTest.php`

**Interfaces — Consumes:** `SafeFetcher::get(string $url, int $maxBytes, int $timeoutSeconds, bool $allowHttp = false, int $maxRedirects = 3): FetchResult` (Plan 3; its SSRF tests already live there), `MediaLibrary::add`, `MediaLimits`, `Config::$media['allow_http_import']`. **Produces:**
```php
final class MediaImporter {
    public function __construct(SafeFetcher $f, MediaLibrary $lib, MediaLimits $limits, Config $c) {}
    /** 15 s timeout, 3 redirects, maxBytes from MediaLimits. Non-200 → FetchRefused("the server answered HTTP <n>"); oversize → MediaRejected too_large. @throws FetchRefused|MediaRejected */
    public function import(Actor $a, string $url, string $alt, ?string $caption = null): AddResult;
}
```
Audit `media.add` with `source: import` and the URL's host only (no query string).

- [ ] **Step 1: Write the failing tests** (SafeFetcher with injected resolver/transport closures)
```php
public function test_imports_public_image(): void { /* transport returns 200 + png bytes → AddResult id; media file exists */ }
public function test_refuses_private_address(): void { /* resolver → ['10.0.0.5'] → FetchRefused; nothing stored; transport never called */ }
public function test_http_only_when_enabled(): void { /* http://… with allow_http_import false → FetchRefused; true → ok */ }
public function test_non_200_and_oversize(): void { /* 404 → FetchRefused mentioning 404; transport signals the byte limit → MediaRejected too_large */ }
public function test_html_page_is_not_an_image(): void { /* 200 text/html body → MediaRejected unsupported_type */ }
```
- [ ] **Step 2: Run** `docker compose run --rm dev app/vendor/bin/phpunit tests/Integration/Media/MediaImporterTest.php` → FAIL. **Step 3: Implement** (wire into `App` as `mediaImporter`). **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: Commit** — `feat(media): import media from a public URL`

---

### Task 7: MCP media tools, describe_site, instructions, README

**Files:**
- Create: `app/src/Mcp/Tools/MediaTools.php`
- Modify: `app/src/Mcp/McpEndpoint.php`, `app/src/Mcp/Tools/SiteTools.php`, `app/src/Mcp/Instructions.php`, `app/src/Mcp/ErrorPresenter.php`, `README.md`
- Test: `tests/Integration/Mcp/MediaToolsTest.php`, `tests/Integration/Mcp/SiteToolsTest.php`, `tests/Unit/Mcp/ErrorPresenterTest.php`

**Interfaces — Consumes:** everything above; `ToolDefinition`, `ToolArgs`, `McpHarness`. **Produces — tools** (all `Role::Editor` unless noted; results snake_case; URLs absolute `{base_url}/media/…`):

| Tool | Args | Result | Annotations |
|---|---|---|---|
| `request_upload` | `alt` (string, required), `purpose` (string ≤ 200, required) | `{upload_id, url: "{base_url}/upload?t=…", expires_at, max_bytes, types}` | — |
| `check_upload` | `upload_id` | `UploadTickets::status` + `media` (as `get_media`) when done | read_only |
| `import_media_from_url` | `url`, `alt`, `caption?` | `{media_id, deduplicated, warnings, media}` | — |
| `list_media` | `limit?` (1–200, default 100), `offset?` | `{media: [...], total}` | read_only |
| `get_media` | `media_id` | `MediaLibrary::get` with absolute URLs | read_only |
| `update_media` | `media_id`, `base_version`, `alt?`, `caption?` (at least one) | `{media_id, version}` | idempotent |
| `delete_media` | `media_id` | `{media_id, deleted: true}` | destructive |
| `purge_media` | `media_id`, `confirm?` (bool, default false) | `MediaLibrary::purge` | destructive, **Role::Publisher** |

- `ErrorPresenter` details: `MediaRejected` → `{reason}`; `MediaInUse` → `{media_id, used_by}`; `FetchRefused` keeps its message.
- `describe_site` gains `media: {max_bytes, max_pixels, types: ['jpeg','png','webp','gif','pdf'], variant_widths, webp_variants: bool, orientation_checked: bool, public_before_publish: "Uploaded files are reachable by their direct link immediately, before the page using them is published."}`.
- `Instructions::TEXT` gains: "For images or PDFs from the user, call request_upload and give them the link; then call check_upload. Write alt text that describes the image; ask the user if you cannot tell. Ask the user before delete_media or purge_media."
- README section "Images and files": upload links, import from URL, limits and how `php.ini` caps them, the public-before-publish rule, purge for takedowns, `exif` recommended.

- [ ] **Step 1: Write the failing tests**
```php
public function test_tools_are_listed_with_roles(): void { /* all eight present; purge_media minRole publisher; delete_media and purge_media destructive */ }
public function test_request_upload_then_check(): void { /* request_upload → url starts with base_url/upload?t=, upload_id; check_upload → waiting; push bytes through UploadController with that ticket; check_upload → done with media.url absolute */ }
public function test_media_tool_flow(): void { /* list_media, get_media used_in_draft, update_media alt with base_version, delete_media in use → isError MediaInUse details used_by, purge_media as editor → Forbidden, as publisher without confirm → impact */ }
public function test_import_error_shape(): void { /* harness with SafeFetcher resolver returning 127.0.0.1 → isError FetchRefused, no path in message */ }
public function test_describe_site_reports_media_limits(): void { /* media.max_bytes == MediaLimits::maxBytes(); types list; public_before_publish text */ }
public function test_error_details(): void { /* MediaRejected('too_large', …) → details.reason; MediaInUse → details.used_by */ }
```
- [ ] **Step 2: Run** `docker compose run --rm dev app/vendor/bin/phpunit tests/Integration/Mcp/MediaToolsTest.php tests/Integration/Mcp/SiteToolsTest.php tests/Unit/Mcp/ErrorPresenterTest.php` → FAIL. **Step 3: Implement** (`McpHarness` may need a way to inject a `SafeFetcher`; add an optional parameter rather than a global). **Step 4: Run** → PASS; `./t` green.
- [ ] **Step 5: See it work** on the Apache dev host with a dev token: `tools/call request_upload` over `/mcp` with curl, upload a photo to the returned URL, `check_upload` → done, `save_entry` a hero with that image, `preview`, open `/_preview/` (dev sign-in) and see the image with `srcset`. Record outputs; `docker compose down`.
- [ ] **Step 6: Commit** — `feat(mcp): add the media tools`

---

## Self-review notes

- **Spec coverage:** §11 getting files in (ticket 128-bit, bound to user, 15 min, single use, raw POST — plus a multipart form for browsers; import with scheme rule, SSRF pinning via SafeFetcher, 3 redirects, 15 s, size abort), processing 1–7 (byte limit capped by PHP, finfo allow-list, no SVG, pixel limit before decoding with memory-based lowering, GD re-encode, orientation with exif warning, transparency, animated GIF as-is, PDF as-is with attachment header, server-chosen extension, media entry and sha256 dedupe), serving (`media/.htaccess` per spec incl. `<IfModule mod_php.c>`, nosniff, cache, PDF attachment), public-before-publish documented, clean-up rule (`sweepAbandoned`), alt text required for images; §7 files never deleted while referenced (delete hides only, purge requires publisher + confirm and reports impact); §9 tool list and roles; §14 executable uploads, SSRF, resource exhaustion rows.
- **Deferred to Plan 5:** scheduling `sweepAbandoned` and `AuthStore::purgeExpired` (tickets) in the hourly clean-up; the health-check probe that `media/` answers 200/404 and not 500; verifying `media/.htaccess` under PHP-FPM (the Docker FPM mode arrives with Plan 5); backups excluding `data/auth` (tickets live there).
