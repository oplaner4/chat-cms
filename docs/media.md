# Images and files

[chat-cms](../README.md) › Images and files

The chat adds images and files for download to the media library; pages refer to them by id. There are two tiers.

- **Checked files** are the types listed in `media.types`. The content is read and verified, so a file called
  `photo.jpg` is really a JPEG. They are served from `/media/…`, and pages can show them (images) or link them (files).
- **Unchecked downloads** are the extensions listed in `media.download_extensions`. Only the end of the file name is
  checked; the content is never looked at. They are only ever downloaded, from `/_files/…` (see
  [Formats you list yourself](#formats-you-list-yourself)).

Which checked types a site accepts is set in `app/config.php` with `'media' => ['types' => [...]]`; the default is
`['jpeg', 'png', 'webp', 'gif', 'pdf']`. The type is decided from the file's content, never its name (CSV and text are
the one exception: see below); SVG and every type not listed here are refused as checked files. They can only be
offered as unchecked downloads.

| Name | Files | Kind |
|---|---|---|
| `jpeg` | JPEG (`.jpg`, `.jpeg`) | image |
| `png` | PNG | image |
| `webp` | WebP (still images only) | image |
| `gif` | GIF, also animated | image |
| `pdf` | PDF | file for download |
| `zip` | ZIP archive | file for download |
| `docx`, `xlsx`, `pptx` | Word, Excel and PowerPoint documents | file for download |
| `odt`, `ods` | OpenDocument text and spreadsheet | file for download |
| `csv`, `txt` | CSV and plain text | file for download |
| `mp4` | MP4 video (`.mp4`, `.m4v`) | file for download |

**Images** are shown in pages, so each is processed before it is stored (see Processing below). **Files for
download** are stored exactly as they came and always served as a download, never shown in the page. They keep a
readable name: `Price List 2026.xlsx` is stored as `/media/<id>/price-list-2026.xlsx` (letters a to z, digits and
dashes, `file` when nothing is left; `Ceník` becomes `cenik` and `Прайс` becomes `prajs`. Latin, Cyrillic and Greek
letters are always transliterated; other scripts, such as Chinese, only when PHP's `intl` extension is installed). DOCX, XLSX and PPTX are told apart from a plain ZIP by what the archive contains;
files with macros (`.docm`, `.xlsm`, `.pptm`), templates (`.dotx`, `.xltx`, `.potx`) and other Office packages are
refused, because Office does not open them under the plain extension.
CSV and plain text look the same inside, so a text file whose name ends in `.csv` is stored as CSV and one with any
other extension as text. A text file without a name (or without an extension) is CSV when its lines have the same
number of commas, semicolons or tabs. A Word file on a site that accepts ZIP but not DOCX is refused, not stored as a ZIP.

- **Upload links.** For a file on your device, the agent calls `request_upload` and gives you a link
  `{base_url}/upload?t=…`. Open it, pick the file (or drop it on the page, or paste an image) and send it; the
  page previews the file, refuses a wrong type or size before sending, and shows the upload's progress. The
  agent then calls `check_upload`.
  A link is for one file and the person who asked for it, works for 15 minutes and allows 3 attempts
  (a refused file can be retried with the same link). No sign-in is needed on that page: the link is the key,
  so do not share it. A second send while the first is still being processed is answered `409` with status
  `processing`. If the answer to a send is lost, the page asks `/upload/status` every 3 seconds. A file that is
  processed for 15 minutes without progress counts as a failed attempt.
- **Agents that can read the file.** An agent with a shell, such as Claude Code on your computer, sends the file to
  the upload link itself instead of giving you the link (`request_upload` tells it how, in `upload_hint`):

  ```bash
  curl -T price-list.xlsx -X POST -H "Content-Type: application/octet-stream" \
       -H "X-File-Name: price-list.xlsx" "https://example.com/upload?t=…"
  ```

  `-T` streams the file; `--data-binary @file` would read it into memory whole. The answer is JSON:
  `{"status":"done","media_id":"m_…"}`, or `{"status":"rejected","reason":…,"message":…,"attempts_left":…}` with
  HTTP 422. The same rules apply as on the page. If the connection drops before the answer arrives, the agent calls
  `check_upload`, which still reports the outcome. A body shorter than its `Content-Length` is refused as not having
  arrived completely. Send `X-File-Name` (the name,
  percent-encoded): without it a file is stored as `file.<ext>`, and a CSV is told from text by its content only.
- **Import from a URL.** `import_media_from_url` downloads a file from a public `https://` address
  (plain `http://` only with `'media' => ['allow_http_import' => true]`). Addresses inside your network are refused,
  at most 3 redirects are followed, and the download stops at the size limit or when its time is up: 15 seconds plus 1 second per 2 MB of `max_bytes`,
  at most 10 minutes.
- **Alt text.** Every image needs alt text (1–500 characters) describing it; for a file for download it is optional and
  serves as its description. Captions are optional (≤ 1000).
- **Processing.** Images are re-encoded (metadata dropped) and get smaller variants (`variant_widths`, default
  800 and 1600 px, as WebP when PHP's GD supports it) for `srcset`. Animated GIFs are stored as they are. Animated WebP is not accepted (upload a GIF or a still image). The same file uploaded
  twice is stored once.

**Limits.** `'media' => ['max_bytes' => …, 'max_pixels' => …]` in `app/config.php` (defaults 10 MB and 25 megapixels;
see `app/config.example.php`). `max_bytes` is the one size limit for every file. Uploads and imports are streamed to
disk while they are checksummed, so a large file does not need memory; raise PHP's `upload_max_filesize` and
`post_max_size` together with `max_bytes`, because the size limit is the smallest of the three. An image is also
bounded by `max_pixels`, and its file may be at most `max_pixels` × 4 bytes. Only an image is read into memory, so
it must fit in `memory_limit`; otherwise it is refused as `too_large` with a message naming the size that would fit.
A ZIP-based file (ZIP, DOCX, XLSX, PPTX, ODT, ODS) whose directory is over 32 MB is refused (`too_many_entries`).
Processing an image needs 12 bytes per pixel above 48 MB of memory, so when
`memory_limit` is lower than that, chat-cms raises it for the request (about 350M for 25 megapixels). Where the host
refuses (`ini_set` disabled, or `memory_limit` set with `php_admin_value`), the pixel limit is lowered to fit instead:
with PHP's default 128M that is about 7 megapixels, so a 12-megapixel phone photo is refused; **set
`memory_limit = 384M`** yourself there (256M allows about 18 megapixels). `site_health` says which applies. PHP's defaults
(`upload_max_filesize = 2M`) are often lower than you want: raise both `php.ini` values to allow larger files.
`describe_site` reports the limits in effect.

**Public before publish.** Uploaded files are reachable by their direct link (`{base_url}/media/…`) immediately,
before the page using them is published. Do not upload anything that must stay secret until launch.

**Removing files.** `delete_media` only removes a file from the draft's library (refused while a page uses it); the
file stays reachable, because older releases may still show it. For a takedown, a publisher runs `purge_media`:
without `confirm` it reports which live pages and releases use the file, and which draft entries still do (`confirm`
is refused until they no longer use it); with `confirm: true` it deletes the file for good (old releases then show a
broken image). Uploads that no page has ever used become eligible for automatic
clean-up after 7 days.

**Orientation.** JPEG photos are turned the right way up from their camera orientation; no PHP extension is needed. A
WebP carrying camera data is kept as stored and the upload reports `orientation_not_checked`.

## Formats you list yourself

For a format chat-cms cannot check, such as IFC or DWG, list its extension in `app/config.php`:

```php
'media' => ['download_extensions' => ['ifc', 'dwg']],
```

Lowercase letters and digits, up to 10 characters. Then a file whose name ends in `.ifc` or `.dwg` is accepted.

- **The content is not checked.** Only the name's extension is compared with the list. A PHP script named
  `script.svg` is stored if `svg` is listed. That is safe because these files are only downloads: they are never shown
  in a page, never served by the web server itself and never run.
- **Served by PHP, from `/_files/<id>/<name>`.** The files are stored in `data/files/`, not in `public_html/media/`.
  Every answer is an attachment of type `application/octet-stream`, with `nosniff` and a policy that blocks script, so
  the browser saves the file and never opens it.
- **Always send the name.** The type is decided from the name alone, so an agent that posts a file to an upload link
  must send `X-File-Name`. Without it the file is refused. The upload page checks the name before sending, for early
  feedback only; the server enforces the lists however the file is sent.
- **Some extensions are refused.** chat-cms refuses to start, and names the extension, when a list holds one a web
  server may run: `php` (and `php3`, `php5`, …), `phtml`, `phar`, `pht`, `phps`, `cgi`, `fcgi`, `pl`, `py`, `rb`, `sh`, `asp`, `aspx`,
  `jsp`, `shtml`, `shtm`, `htaccess`, `htpasswd` and `ini`. On a host where `data/` is inside the web root and
  `data/.htaccess` is ignored, a stored `model.php` could be requested directly and would run.
  A name that is already a checked type (`pdf`, `zip`, `png`, …) belongs in `media.types` instead.
- **Programs get a warning.** `exe`, `msi`, `dmg` and similar are allowed, but `site_health` warns about them
  (`download_extensions`): offering programs from your own domain can get the site flagged as unsafe.
- **Removing an extension keeps the files.** Files already stored stay served and stay in backups (they count with
  the media); only new uploads of that extension are refused.
- The same size limit applies as for other files.

## Not supported

These types would be shown inside the page, where an unsafe file could run script on the site's domain or leak
data; none of them can be turned on as checked files. A site can still offer any of them as an unchecked download
(see above), where it is only ever saved, never shown:

- **SVG:** it can contain script. Accepting it would need a sanitiser that becomes part of the site's security.
- **AVIF:** possible where PHP's GD is built with libavif; not supported yet.
- **HEIC/HEIF** (iPhone photos): PHP's GD cannot read it. Export the photo as JPEG first (on an iPhone, Settings ›
  Camera › Formats › Most Compatible).
- **Video and audio in the page:** MP4 is a file for download only. To show a video, embed it from YouTube or Vimeo.
- **PDF in the page:** PDFs are always downloads; showing them inline would let their scripts and forms run in the
  browser's PDF viewer.
- **ICO and fonts:** a favicon is a PNG in the media library (see [Recipes](recipes.md#add-a-favicon)); fonts belong to
  the site's templates.
