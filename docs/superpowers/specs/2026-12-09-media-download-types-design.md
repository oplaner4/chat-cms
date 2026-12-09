# Download files in the media library, with the accepted types chosen in config

Date: 2026-12-09. Status: proposed.

## Intent

The media library accepts five fixed types (JPEG, PNG, WebP, GIF, PDF). A site cannot offer other files for
download (a price list as XLSX, a manual as DOCX, a ZIP of drawings), and cannot turn off a type it does not want.

Images are shown in the page, so each is decoded and written fresh (`MediaProcessor`): that cleans out anything that
is not pixels, drops metadata, makes the `srcset` variants and gives the width and height. A file that is only
downloaded needs none of that: it is stored as it came and always served as an attachment, which is how PDFs already
work. This design names the two kinds after how they are served: **inline** (shown in the page) and **attachment**
(always downloaded). It turns the PDF path into the attachment kind, adds vetted attachment formats, and lets
`config.php` choose which types a site accepts.

## Goals

- Two kinds of type in `MediaTypes`, `MediaKind::Inline` and `MediaKind::Attachment`, named after how they are
  served (the `Content-Disposition` terms). **Inline** types are shown in the page, so each must be made safe to show:
  re-encoded, checked or, for a future type, sanitised; how is up to `MediaProcessor` per type (animated GIFs are
  checked and stored as they came). **Attachment** types are never shown: stored as they came, always served as a
  download. Docs for people still say "images" and "files for download".
- Attachment types defined in code: PDF, ZIP, DOCX, XLSX, PPTX, ODT, ODS, CSV, TXT, MP4.
- `'media' => ['types' => [...]]` in `config.php` chooses the accepted types from that catalogue. The default is
  today's five (`jpeg`, `png`, `webp`, `gif`, `pdf`), so an existing site sees no change.
- The type is still decided by the file's content. The name of the file is used only where the content cannot tell
  (CSV or plain text, both harmless text), never to accept a type the content does not show.
- Attachments keep a readable name: `media/<id>/price-list-2026.xlsx`, not `original.xlsx`.
- Every place that names the types for people, browsers or agents follows the config.
- What is deliberately not supported (types shown in the page) is written down as a known limitation.

## Non-goals

- No free-form types in config (no MIME types or extensions of the operator's choosing): the operator picks from the
  catalogue. A new format is a code change with its own content check.
- No new formats shown in the page: no SVG, AVIF, HEIC, inline video or audio, inline PDF (see Known limitations).
- No rename of files already stored: existing PDFs keep `original.pdf`.
- No change to how images are processed.

## Anti-goals

- Script running on the site's domain from an uploaded file (stored XSS). HTML, SVG, XML and every other type a
  browser renders as a document stay impossible to configure.
- A file served under a type its content is not (a ZIP stored as `.docx`, HTML stored as `.txt`).
- A stored file name taken from user input without cleaning (path parts, dots, `.php`).
- A new required PHP extension (`zip` stays optional).

## Design

### The catalogue (`MediaTypes`)

Each type has: a config name, a kind, the MIME type it is served and reported as, the stored extension, other file
name extensions, and a name for people (with its article).

| Name | Kind | MIME | Stored as | Also | For people |
|---|---|---|---|---|---|
| `jpeg` | inline | `image/jpeg` | `jpg` | `jpeg` | a JPEG |
| `png` | inline | `image/png` | `png` | | a PNG |
| `webp` | inline | `image/webp` | `webp` | | a WebP |
| `gif` | inline | `image/gif` | `gif` | | a GIF |
| `pdf` | attachment | `application/pdf` | `pdf` | | a PDF |
| `zip` | attachment | `application/zip` | `zip` | | a ZIP archive |
| `docx` | attachment | `application/vnd.openxmlformats-officedocument.wordprocessingml.document` | `docx` | | a Word document (DOCX) |
| `xlsx` | attachment | `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` | `xlsx` | | an Excel workbook (XLSX) |
| `pptx` | attachment | `application/vnd.openxmlformats-officedocument.presentationml.presentation` | `pptx` | | a PowerPoint presentation (PPTX) |
| `odt` | attachment | `application/vnd.oasis.opendocument.text` | `odt` | | an OpenDocument text (ODT) |
| `ods` | attachment | `application/vnd.oasis.opendocument.spreadsheet` | `ods` | | an OpenDocument spreadsheet (ODS) |
| `csv` | attachment | `text/csv` | `csv` | | a CSV file |
| `txt` | attachment | `text/plain` | `txt` | | a text file |
| `mp4` | attachment | `video/mp4` | `mp4` | `m4v` | an MP4 video |

`MediaTypes` becomes an object built from `Config` (`new MediaTypes($config)`), holding the accepted subset. The
static catalogue stays private to it. Its methods keep today's names: `mimes()`, `extension()`, `fileExtensions()`,
`describe()`, plus `names()` (the config names, for agents), `isAttachment(mime)`, and `catalogueNames()` for the
config check.

`describe()` lists the inline types first, then the attachment types: "a JPEG, PNG or GIF image, a PDF or an Excel workbook (XLSX)".
With only attachment types it has no image part; with only inline types, no attachment part.

### Config

`media.types`: a non-empty list of distinct names from the catalogue. Anything else stops the app with a
`SchemaError` naming the allowed values, so `'svg'` or `'html'` are refused at start, not at upload. Default:
`['jpeg', 'png', 'webp', 'gif', 'pdf']`. `app/config.example.php` and `docs/configuration.md` document it.

### Deciding the type (`MediaProcessor`)

1. `finfo` on the bytes, as today.
2. Refinements, because `finfo` cannot tell these apart (checked with file 5.46: Office files made by other programs
   than Office, and the ones in our tests, report `application/zip`; CSV reports `text/plain`):
   - **ZIP-based Office files.** When `finfo` says `application/zip` or one of the three OOXML types, the ZIP's
     central directory is read (a small reader in PHP, bounded by the file size; no `zip` extension): with
     `[Content_Types].xml` and a `word/document.xml`, `xl/workbook.xml` or `ppt/presentation.xml` entry the file is
     DOCX, XLSX or PPTX; otherwise a plain ZIP. A file whose central directory cannot be read is `corrupt`.
     ODT and ODS are recognised by `finfo` itself (their `mimetype` entry) and need no refinement.
   - **Text.** When `finfo` says `text/plain` or `text/csv`, the file is CSV when the name given with it ends in
     `.csv`, otherwise plain text. `text/html`, `text/xml` and every other text type stay refused.
   - **MP4.** Only `video/mp4`. QuickTime (`video/quicktime`) and audio-only `audio/x-m4a` are refused.
3. The resulting type must be in the accepted list; otherwise `unsupported_type` with `describe()`. A DOCX on a site
   that accepts ZIP but not DOCX is refused, not stored as a ZIP.
4. An attachment is written to the staging folder as it came, under its stored name (below). `ProcessedMedia` gets the
   file name it was written under, so `MediaLibrary` no longer assumes `original.<ext>`.

`process()` gains an optional `?string $fileName` (the name the file came with). It is used for the CSV choice and
the stored name only.

### The stored name of an attachment

`<slug>.<ext>`: the slug is made from the name the file came with, without its extension: transliterated to ASCII,
lower case, runs of anything but `a-z0-9` turned into one `-`, trimmed of `-`, at most 60 characters. Empty, or no
name given: `file`. The extension always comes from the type, never from the name. Images keep `original.<ext>` and
their variants.

Where the name comes from:
- **Upload page, multipart form:** the part's client file name.
- **Upload page, script:** `upload.js` sends the raw body with a new header `X-File-Name` (the name, percent-encoded).
- **Agents posting the raw body:** the same header, optional.
- **`import_media_from_url`:** the last segment of the URL's path, decoded.

The same bytes uploaded again under another name keep the first file and its name (deduplication as today).

### Serving (`public_html/media/.htaccess`)

- `Content-Disposition: attachment` on every file, then removed again for the image extensions
  (`jpg|jpeg|png|webp|gif`). A file is therefore an attachment unless it is one of the inline types, including types added
  later.
- `AddType` for each attachment extension, so the served type does not depend on the host's `mime.types` (`.csv` as
  `text/csv; charset=utf-8`, `.txt` as `text/plain; charset=utf-8`).
- `nosniff`, the sandbox CSP and the denied script extensions stay as they are.
- `tests/Http/HtaccessTest.php` checks a DOCX, a CSV and an MP4 come as attachments with the right type, and that
  images still come inline.

### Text with an attachment

No change in rules: alt text is required for inline types and optional for attachments (`DraftService::mediaTextErrors`
already decides by type). `request_upload` still asks for alt text up front, because the agent does not know which
file the user will pick; for an attachment it is kept as the file's description. The tool descriptions say "an image or
file" instead of "an image or PDF".

### Upload page

- `accept` lists the inline MIME types and the attachment extensions (`.docx`, `.csv`, …): browsers report different
  MIME types for the same CSV or ZIP (`application/vnd.ms-excel`, `application/x-zip-compressed`).
- `upload.js` checks a chosen file by its extension first, and by its MIME type when it has no name (a pasted image).
  The server decides in the end; this check only saves an attempt.
- The preview stays for images; an attachment shows its name and size.

### Agents

- `request_upload` and `describe_site` report `types` from the config (today a constant `MediaTools::TYPES`).
- The `unsupported_type` message uses `describe()` from the config.
- `get_media` and `list_media` are unchanged (they report `mime`, `bytes` and `url`).
- **Agents that can read the file themselves.** `UploadController` already takes the raw body and answers JSON, but
  nothing tells an agent so: `Instructions.php` says only to give the user the link. An agent with a shell (Claude
  Code on the user's computer) should send the file itself. `Instructions.php` and the `request_upload` description
  say: if you can read the file yourself (for example with a shell), POST its bytes to the url as the request body,
  with the header `X-File-Name: <the file's name, percent-encoded>`, instead of giving the link to the user; the
  answer is JSON (`done` with `media_id`, or `rejected` with `reason` and `attempts_left`). Otherwise give the user
  the link. The header matters: without it a CSV is stored as text and an attachment is named `file.<ext>`.
  `request_upload`'s answer gains `upload_hint`, the same sentence with a `curl --data-binary @<file>` example.
  Ticket rules are unchanged (one file, 15 minutes, 3 attempts, the alt text given to `request_upload`).
  `docs/media.md` shows the same example under "Upload links".

### Templates

`media()` already gives `url`, `alt`, `width` and `height`; it also gives `mime` and `bytes` so a template can show
"XLSX, 24 kB". `docs/recipes.md` gets a "Download link" recipe: a `media` field and the link markup.

### Known limitations (`docs/media.md` and `docs/reference.md`)

Types shown in the page are not supported, with the reason for each:
- **SVG:** can contain script; would need a sanitiser as a security boundary.
- **AVIF:** possible with GD where PHP is built with libavif; not yet.
- **HEIC/HEIF** (iPhone photos): GD cannot read it; export as JPEG.
- **Video and audio in the page:** MP4 is a download only; embedding YouTube or Vimeo is the way to show video.
- **PDF in the page:** PDFs are downloads; showing them inline would let their scripts and forms run in the browser's
  viewer.
- **ICO, fonts:** favicons are PNG in the media library; fonts belong to the site's templates.

## Testing

- `MediaTypesTest`: catalogue lookups, the subset from config, `describe()` for inline only, attachments only and both.
- `ConfigTest`: default, a valid list, unknown name, empty list, duplicates, non-list.
- `MediaProcessorTest`: each attachment type accepted and stored as it came under its slug; DOCX/XLSX/PPTX told apart
  from a plain ZIP; a ZIP with an unreadable central directory is `corrupt`; CSV vs text by name; HTML in a `.txt`
  refused; QuickTime refused; a type not in the config refused (DOCX with only ZIP accepted); slug cleaning
  (path parts, dots, Unicode, empty, long names, `x.php`).
- `UploadControllerTest`: the name from the multipart part and from `X-File-Name` (percent-encoded, with path parts
  and a missing header); `accept` and the data attributes follow the config.
- `MediaImporterTest`: the name from the URL path.
- `MediaToolsTest`, `SiteToolsTest`: `types` follows the config; `request_upload` gives `upload_hint`.
- `McpEndpointTest` (where the instructions text is checked): it mentions posting the file with `X-File-Name`.
- `HtaccessTest` (real Apache): attachments and types as above.

## Rollout

One feature branch, in commits that each pass the tests:
1. `MediaTypes` becomes config-driven, with `media.types` (only today's five in the catalogue): no change in
   behaviour.
2. The attachment kind and stored names: PDF moves to it, `ProcessedMedia` carries the file name, the name plumbing.
3. The new attachment types with their content checks, `.htaccess`, upload page.
4. Agents posting the file themselves: instructions, `request_upload` description and `upload_hint`.
5. Docs: configuration, media (with the `curl` example), recipes, known limitations.
