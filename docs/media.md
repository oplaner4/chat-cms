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
  arrived completely. Send `X-File-Name` (the name, percent-encoded): without it a file is stored as `file.<ext>`,
  and a CSV is told from text by its content only.
- **Import from a URL.** `import_media_from_url` downloads a file from a public `https://` address
  (plain `http://` only with `'media' => ['allow_http_import' => true]`). Addresses inside your network are refused,
  at most 3 redirects are followed, and the download stops at the size limit or when its time is up:
  15 seconds plus 1 second per 2 MB of `max_bytes`, at most 10 minutes.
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

## Storing media in an S3 bucket

By default the media live on the web server's disk. A site with many or large files, or one that wants a CDN in front,
can keep them in an S3 bucket instead. It speaks the S3 protocol and is tested against RustFS only; other services,
Cloudflare R2 among them, are not verified yet (see Testing below).

- **Two access modes** (`access` in `media.storage`). Pick one:

  | | `server` (default) | `direct` |
  |---|---|---|
  | Who talks to the bucket | Only the web server, with the keys in `app/config.php`. The bucket stays private. | The web server, and the browser (or agent) that sends a file, with a short-lived signed link. Part of the bucket is public. |
  | Size limit | `max_bytes`, capped by PHP's upload settings and the request's time limit | `max_bytes`, at most 5 GB (one `PUT`); PHP's upload settings do not apply |
  | What the upload page needs | Nothing special | JavaScript, and a CORS rule on the bucket (see [CORS](#cors)) |
  | What serves a file | PHP, from the bucket (or a CDN whose origin is the site) | The bucket itself, at `public_url`; PHP only redirects |

  Choose `server` for a small site, or when the bucket must stay private. Choose `direct` for large files, or when
  the web server should not carry every file. The rest of this section describes `server`; `direct` is described in
  [Direct access](#direct-access).
- **Addresses do not change.** Pages still link `/media/<id>/<name>`, and downloads are still served from
  `/_files/<id>/<name>`. PHP answers both from the bucket, with the same headers as for a local file (type,
  `nosniff`, the sandbox policy, a one-year cache, `attachment` for everything but images). A file that is still on
  the local disk wins: the web server sends it, and PHP is asked only when the file is missing. The shipped
  `public_html/.htaccess` has the rule for this; a site upgraded by hand needs the new file (the `media_route` health
  check says when it is missing).
- **Key layout.** Public media are `<prefix>media/<id>/<file>` (the main file and its variants) and listed downloads
  are `<prefix>files/<id>/<name>`. `prefix` is optional: `'sites/blog/'` lets several sites share one bucket.
- **A CDN in front.** Without one, every first view of an image is a PHP request and an S3 request, where local
  storage lets the web server send a file. The long cache time keeps it to first views, but a site with real traffic
  should have a CDN. Set `public_url` to the CDN's address (`https://cdn.example.com`, optionally with a path) and
  pages link `<public_url>/media/<id>/<file>`. The CDN's origin is the site itself, not the bucket: the CDN asks
  `{base_url}/media/…` and PHP answers it. With a path in `public_url`, the CDN must map `<public_url>/media/…` to
  `{base_url}/media/…`, dropping the path when it forwards the request. The CDN must pass the response headers on,
  and `public_url` must not be on the site's own host (it is refused then). The address is added to the
  Content-Security-Policy of the live pages and of the preview. Downloads from `/_files/` always stay on the site.
  Pages already rendered keep their old address when `public_url` changes: run `cms render` (see
  [Operating](operating.md#moving-the-media-to-a-bucket)).
- **Size limit.** Uploads still go through PHP in `server` mode, so `max_bytes` is capped by PHP's `upload_max_filesize`
  and `post_max_size` (often 2 MB on shared hosting), and by the request's time limit. Images are also bounded by
  `max_pixels` and `memory_limit`, as before.
- **When the bucket fails**, an upload or import is refused with the reason `storage_error` and the S3 code, for
  example "The media storage refused the file (AccessDenied). Ask the site's developer to run the health check."
- **Removing files.** `purge_media` deletes every object of the file, then lists to check that none are left. The
  clean-up sweep of abandoned uploads needs a listing of the bucket, so on S3 it runs at most once a day (and is tried
  again in the next hourly run if the bucket cannot be listed). With driver `s3` the sweep looks at the bucket only:
  an abandoned upload that is still only on the local disk is swept once `cms media push` has moved it. A purged file
  can stay in a CDN's cache until its cache time (one year) runs out; purge it in the CDN as well if it must go now.
- **Backups do not hold the media** that are in the bucket; turn on versioning for the bucket. See
  [Operating](operating.md#backup).

### Direct access

With `'access' => 'direct'` (and driver `s3`) the browser sends a file straight into the bucket, and pages link to
the bucket's public address. PHP does not carry the file, so large files and slow connections do not tie up the web
server. Set it up in this order.

- **`public_url` is the bucket's public address**, including the prefix, and it is required. It is where pages link
  `<public_url>/media/<id>/<file>`: for `https://s3.example.com` and a bucket `my-site-media` it may be
  `https://my-site-media.s3.example.com` or `https://s3.example.com/my-site-media`, and with
  `'prefix' => 'sites/blog/'` it ends in `/sites/blog`. Its host must differ from the site's (as with a CDN), and it
  is added to the pages' Content-Security-Policy.
- **What must be public, and what must not.** Only the objects under `media/` (images and checked files, with their
  variants) may be public. `files/*` (listed downloads) and `incoming/*` (uploads that are not checked yet) must
  never be: a download is served through a signed link that lives 5 minutes, and an unchecked upload could be
  anything. An example policy for a bucket `my-site-media` and no prefix (the exact syntax depends on the service):

  ```json
  {
    "Version": "2012-10-17",
    "Statement": [{
      "Effect": "Allow",
      "Principal": "*",
      "Action": ["s3:GetObject"],
      "Resource": ["arn:aws:s3:::my-site-media/media/*"]
    }]
  }
  ```

  With a prefix the resource is `arn:aws:s3:::my-site-media/sites/blog/media/*`. The `s3_private` health check
  fetches a probe under `incoming/` and a listed download at `public_url`, and fails or warns when either is readable.
  With a `private_bucket` it does not fetch them: they are not in the public bucket then, and a probe in the private
  bucket fetched at `public_url` would prove nothing, so keep the private bucket private yourself.
- **The upload link does not pin every header.** The signed `PUT` link signs the size, the content type and the
  host, but not `x-amz-*` headers such as `x-amz-acl`, and some S3-compatible services may honour such a header even
  though it is not signed. So `incoming/` must stay private by the bucket's own policy (or the private bucket), not
  by the upload; the site deletes the object of every upload once it is checked, and the daily sweep removes
  leftovers.
- **`private_bucket`.** Some services can only make a whole bucket public. Then create a second bucket, name it in
  `private_bucket` (it must differ from `bucket` and must stay private), and chat-cms keeps `incoming/*` and `files/*`
  there while `media/*` stays in the public one. Both buckets use the same endpoint, keys and prefix, and the keys
  must be allowed to write in both.
- **Bucket names with dots.** With `https`, a bucket name that contains dots (`media.example.com`) does not match the
  service's TLS certificate when it is put in the host name. Set `'path_style' => true` for such a bucket.
- **CORS.** The browser sends the file with a `PUT` from the site's page, so the bucket (the private one, when there
  is one) must answer the browser's preflight request. Add a rule that allows the site's origin (not `*` if you can
  avoid it), the method `PUT` and the header `content-type`:

  ```json
  [{
    "AllowedOrigins": ["https://example.com"],
    "AllowedMethods": ["PUT"],
    "AllowedHeaders": ["content-type"],
    "MaxAgeSeconds": 3600
  }]
  ```

  Use the site's `base_url` origin. A mistake here blocks every upload from the page; `site_health` reports it as
  `s3_cors`.
- **Abandoned uploads.** A file that was sent but never completed stays under `incoming/`. The site deletes
  such objects older than 1 day in its daily sweep, but add a lifecycle rule to the bucket that expires `incoming/`
  after 1 day as well (the private bucket, when there is one), so it does not depend on the site being visited.
- **The three steps of an upload.** The upload page does them by itself, and an agent that can read the file does
  them with `curl` (`request_upload` says how, in `upload_hint`):

  1. `POST {base_url}/upload/direct?t=…` with the header `X-File-Size` (bytes) and, if known, `X-File-Name`. It
     answers a signed link, `put_url`, for exactly that size.
  2. `PUT` the file to `put_url` with `Content-Type: application/octet-stream`.
  3. `POST {base_url}/upload/complete?t=…`. The site checks the file as it checks any upload and answers
     `{"status":"done","media_id":"m_…"}` or a refusal.

  The file is checked only in step 3, so a wrong file costs an attempt then, not before. A plain `POST /upload` with a
  file is refused in this mode (see [the reference](reference.md#direct-upload-endpoints)). If the answer to step 3 is
  lost, call `check_upload` or ask `/upload/status`.
- **Size.** `max_bytes` is the one limit, at most 5 GB (5000000000) in `direct` mode, because the file is one `PUT`.
  PHP's `upload_max_filesize` and `post_max_size` do not apply. The link lives one second per MB of the file: at
  least 15 minutes, about 83 minutes for a 5 GB file. Images are still bounded by `max_pixels` and `memory_limit`, because an
  image is read into memory to be re-encoded.
- **Identical files.** The duplicate check of a direct upload uses the MD5 that the bucket reports as the object's
  ETag, so it costs no extra read. Where the ETag is not an MD5 (a bucket with SSE-KMS or SSE-C encryption), chat-cms
  reads the object once through the hash functions instead, which takes longer for a large file and still finds the
  duplicate. An old library entry without an `md5` cannot be matched by a direct upload, so the same file sent
  directly is stored again, which is harmless.
- **Addresses.** Pages link to `public_url`. An old `/media/<id>/<name>` link is answered by a redirect to
  `<public_url>/media/<id>/<name>`, which browsers may keep for an hour. A download from `/_files/…` is
  redirected to a signed link that works for 5 minutes.
- **Moving a site to `direct`.** Pages link to the bucket from the moment `driver` is `s3`, so the files must be there
  first. Add the storage with `'driver' => 'local'` and `'access' => 'direct'` (configured, not switched: uploads still
  go through PHP to the disk), run `cms media push`, and only then set `'driver' => 's3'` and run `cms render`.
  The full order is in [Moving the media to a bucket](operating.md#moving-the-media-to-a-bucket).

Settings are in [Configuration](configuration.md#media-in-an-s3-bucket). To move a site that already has media, see
[Moving the media to a bucket](operating.md#moving-the-media-to-a-bucket).

**Testing.** `scripts/test-s3` runs the S3 tests against a throw-away RustFS. To try another service, set
`CHATCMS_S3_ENDPOINT` and the other `CHATCMS_S3_*` variables before running it (see
[CONTRIBUTING.md](https://github.com/oplaner4/chat-cms/blob/main/CONTRIBUTING.md)), for example
`CHATCMS_S3_ENDPOINT=https://s3.example.com scripts/test-s3`. A passing run is not yet a claim of support.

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
