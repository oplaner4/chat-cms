# Downloads of any format the developer lists in config, served through PHP

Date: 2026-12-11. Status: approved.

## Intent

chat-cms is a template that many developers fork for their own sites. Today the media library accepts only the
catalogue in `MediaTypes` (images, PDF, ZIP, Office, OpenDocument, CSV, text, MP4), each with its own content check.
A developer whose site needs another format for download (IFC, DWG, STEP, ODP, MP3, …) has to change chat-cms's code.

This design splits media into two tiers:

- **Checked files** (today's catalogue, chosen with `media.types`): the content is parsed and verified byte by byte,
  so an "image" can never be a PHP script. They are served directly by the web server from `/media/…` and can be
  used in the page (images shown, files linked). Unchanged by this design.
- **Unchecked downloads** (new, chosen with `media.download_extensions`): anything whose content cannot be verified.
  Only the file name's extension is checked against the list; the content is not looked at at all, so a PHP script
  uploaded as `script.svg` is accepted when `svg` is listed. That is acceptable because these files can only ever be
  downloaded: they are never shown in the page, never served by the web server directly, and never run.

The developer lists the extra **file name extensions** in `app/config.php`. Files with those extensions are stored as
they came and are only ever downloaded. They are served by PHP from `data/`, not
by the web server from `public_html/media/`, so their safety does not depend on the host's web server, its modules
or its `.htaccess` handling. The PHP route is also where signed links and access checks will go later (see Future).

This deliberately reverses one non-goal of the 2026-12-09 design ("no free-form types in config"): the catalogue stays
as it is, and the new list is a separate, clearly marked way in.

## Goals

- `'media' => ['download_extensions' => ['ifc', 'dwg', 'step']]` in `app/config.php`. Empty by default, so an
  existing site sees no change.
- A file whose name ends in a listed extension is accepted as a download whatever its content, stored as it came
  under a readable name, and served only as a download.
- The server enforces both lists for every way in (upload page, `curl`/Postman with an upload link, URL import). The
  upload page applies the same lists before sending only to give early feedback; bypassing it changes nothing.
- The files live outside the web root's static serving, in `data/`, and are served by a PHP route that sets every
  security header itself.
- Extensions a web server may run (PHP, CGI and the like) can never be listed: config refuses them when it loads,
  with a message that names the extension and why.
- The route is built around a media id and a storage location, so S3 or signed links can be added later without
  changing URLs in pages or the entry format again.
- Every place that names the accepted files for people, browsers or agents also names the listed extensions.

## Non-goals

- No content check of any kind for unchecked downloads: the name decides.
- No change to the catalogue types: PDF, DOCX, ZIP and the rest keep their content checks and stay in
  `public_html/media/`, served by the web server.
- No wildcard (`'*'`): every extension is listed on purpose.
- No per-extension MIME type: every listed file is served as `application/octet-stream`.
- No display in the page: listed files are never images, video or audio in the page.
- No S3, CDN, signed links or access control now (see Future).
- No larger uploads: the same `max_bytes` and PHP limits apply.

## Anti-goals (a failure even if it works)

- A listed file is shown or run in the browser on the site's domain.
- A listed file is run on the server.
- A misconfiguration fails silently: a developer lists an extension and uploads are refused or files don't download,
  with nothing saying why.
- Existing sites, URLs, backups or published releases change behaviour.

## Approaches considered

- **A. Listed extensions served by the web server from `public_html/media/`.** Smallest change, but safety relies on
  `mod_headers`, on `.htaccess` being read at all (nginx does not) and on a health check passing before uploads are
  allowed. Rejected: for a template on unknown hosts, safety must not depend on host configuration.
- **B. Listed extensions stored in `data/`, served by a PHP route. Chosen.** Safe on any host, and the route is where
  future signed links and access checks go. Cost: PHP runs for each download, and the route must handle ranges and
  caching itself.
- **C. Developers also describe each format (MIME type, opening bytes).** More for each developer to get right, a
  wrong pattern quietly refuses good files, and serving is no safer. Dropped.

Moving everything to S3 was also discussed: it is a separate project that builds on B's route (see Future).

## Design

### Config

`media.download_extensions`: a list of distinct strings. Each must:

- match `^[a-z0-9]{1,10}$` (lowercase; the config error says so if given `IFC` or `.ifc`);
- not be an extension of a catalogue type (`jpg`, `jpeg`, `png`, `webp`, `gif`, `pdf`, `zip`, `docx`, `xlsx`, `pptx`,
  `odt`, `ods`, `csv`, `txt`, `mp4`, `m4v`): those have a content check and are chosen with `media.types`. The message
  says to add the type to `media.types` instead;
- not be on the built-in block list of server-run extensions (below). The message names the extension and the
  reason.

Any violation is a `SchemaError` when config loads, like the other `media` keys: the site refuses to start rather than
warn.

**Block list** (built in, cannot be overridden): extensions a web server may run. At least `php` and every
`php<digits>`, `phtml`, `phar`, `pht`, `phps`, `cgi`, `fcgi`, `pl`, `py`, `rb`, `sh`, `asp`, `aspx`, `jsp`,
`shtml`, `shtm`, `htaccess`, `htpasswd`, `ini` (PHP reads `.user.ini`).

Why only these: through the route every listed file is an `octet-stream` attachment with a sandbox policy, so
browser-shown formats (`html`, `svg`, `js`, `xml`) and programs for the visitor's computer (`exe`, `msi`, `dmg`) are
just downloads and may be listed. Server-run extensions are different: on a host where `data/` sits inside the web
root and `data/.htaccess` is not honoured, a stored `model.php` could be requested directly and would run. No site
needs to offer those for download, so blocking them costs nothing (my call).

`site_health` shows a `warn` when the list contains extensions that run on a visitor's computer (`exe`, `msi`, `bat`,
`cmd`, `ps1`, `scr`, `jar`, `apk`, `dmg`, `pkg`, …): offering them from the site's domain can get the domain flagged
by Google Safe Browsing, and uploads mostly come from agents, which can be misled. It is a warning, not a refusal: a
software company may want to offer installers (my call).

### Deciding the type

In `MediaProcessor::detect` the order becomes:

1. If the file name's extension (lowercased, after the last dot) is in `download_extensions`, the file is a **listed
   download** and the steps below are skipped. This is checked first so that formats that
   happen to be ZIPs (`ifczip`, `3mf`, `sketchup` exports) or text are not refused as an unaccepted catalogue type.
2. Otherwise, as today: the content decides, the catalogue type must be accepted.

A file with no name (an agent's `curl` without `X-File-Name`, or a URL import whose path has no extension) can never
be a listed download; its rejection message says to send the file name.

A listed extension is never checked against the content: a PHP script named `script.svg`, or a Windows program named
`model.ifc`, is stored when that extension is listed. What keeps it harmless is how it is stored and served: under
its listed (never server-run) extension in `data/`, which the web server does not serve; read and sent by the route
without being executed (no `include`/`require`); and delivered as an `octet-stream` attachment.

The checked tier is unchanged: as today, the content decides its type and the name is not required to match (a JPEG
named `photo.png` is stored as `photo.jpg`; a real PDF sent without a name is stored as a PDF). A name with an
unlisted extension whose content is not an accepted checked type is refused, whichever way it was sent.

### Storage

- Listed downloads are stored in `data/files/<id>/<slug>.<ext>`, with the same id scheme (`m_` + 12 hex) and the same
  `FileNames::slug` as other downloads. The extension is the listed one, lowercased.
- The media entry records where the file lives: `'store' => 'private'` for these (absent means today's
  `public_html/media/`), `'mime' => 'application/octet-stream'`, `'file' => '<id>/<slug>.<ext>'`, no variants, no
  width or height.
- One place turns an entry into its URL (today duplicated in `MediaLibrary::summary`, `MediaLibrary::get` and
  `ContentSnapshot::media`): `/media/<file>` for public files and `/_files/<file>` for private ones. Templates are
  unchanged: `media(block.file).url` gives the right URL, and the recipe's `url|split('.')|last` still gives the
  extension.
- Everything that walks or checks media folders covers both locations: `findDuplicate`, `newId`, `purge`,
  `sweepAbandoned`, `Cleanup`'s staging count, `site_health`'s local checks. Staging can stay in
  `public_html/media/.staging/` or move under `data/`; the move into place must be a `rename` on the same file
  system, so staging for private files goes under `data/` (builder's choice how).
- The same bytes uploaded again are stored once, as today, whichever location the first copy went to.
- The media entry schema (`media` type in `SchemaRegistry`, `additionalProperties: false`) gains the optional
  `store` property.
- **When `data/` is inside the web root** (`Paths::fromPublic` layouts), `data/files/` is protected by
  `data/.htaccess` exactly like the site's secrets in `data/`; a host that ignores it already leaks those, and
  `site_health`'s `private_dirs` check already fails it. My call: accept this, and add a `data/files/…` path to the
  `private_dirs` probe so the failure names it.
- **Removing an extension from config** stops new uploads of it only. Files already stored stay served by the route,
  exported and restored, like a catalogue type removed from `media.types` (my call: content already published must
  not break because config changed).

### The route

`GET` and `HEAD /_files/<id>/<name>` (rewrite rule `^_files/[^/]+/[^/]+$` → `index.php`, next to `^upload$`).

The leading underscore is deliberate (my call, like `_preview` and `_health`): page slugs are `[a-z0-9-]` only, so no
existing page can live under `/_files/` and no slug needs reserving or migrating. `_files` is still added to
`Ids::RESERVED` for completeness.

- `<id>` must match the media id pattern and `<name>` must match `FileNames`' output plus extension; anything else is
  404. The file is served if `data/files/<id>/<name>` exists, without checking the draft or releases, which is
  today's `/media/` behaviour (reachable from upload until purged). Future access checks go here.
- Headers on every answer, set by PHP:
  - `Content-Type: application/octet-stream`;
  - `Content-Disposition: attachment; filename="<name>"`;
  - `X-Content-Type-Options: nosniff`;
  - `Content-Security-Policy: default-src 'none'; sandbox`;
  - `Cache-Control: public, max-age=31536000, immutable`, plus `ETag` and `Last-Modified`;
  - `Content-Length` and `Accept-Ranges: bytes`.
- `If-None-Match` and `If-Modified-Since` give 304. A single `Range` gives 206, an unsatisfiable range 416, and
  several ranges are answered with the whole file (200). Large files are streamed in chunks with output buffering
  off; they are never read into memory whole.
- Other methods: 405 with `Allow: GET, HEAD`. Missing file: 404 with a short plain-text body and the same
  `nosniff` and CSP headers.
- No session, cookie or auth work on this route (it must stay cheap and must not set cookies on downloads).

### Rendering and link checks

- `ContentSnapshot::mediaUrls()` includes `/_files/…` URLs, so the broken-link check accepts them.
- `Links::isMedia` treats `/_files/…` like `/media/…`: never under the preview prefix.
- The draft preview serves the same `/_files/…` URL (no preview prefix), as it does for `/media/…`.

### Upload page, agents and descriptions

- `MediaTypes` (or a small companion) adds the listed extensions to `accept()` (as `.ext`), to `fileExtensions()`
  (mapped to `application/octet-stream`) and to `describe()` ("…, or a file ending in .ifc, .dwg or .step").
- The upload page's own pre-send checks accept a listed extension by name.
- `describe_site` reports `download_extensions`. `request_upload`'s `upload_hint` reminds agents to send
  `X-File-Name`, since without it a listed download is refused.
- `DraftService::mediaTextErrors` already treats non-image types as downloads (alt text optional), so no change.

### Backups and restore

`export_site` includes `data/files/` with the media and counts its bytes toward `export_max_media_bytes` (both are
left out together when over the limit, and the "copy by FTP" message names both folders). `SiteRestorer` accepts and
restores them under a strict name rule (my call): `files/<media id>/<name>` where `<name>` has `FileNames::slug`'s
shape plus one extension matching `^[a-z0-9]{1,10}$` that is not on the block list and not a catalogue extension.
It does not depend on the restoring site's current `download_extensions`, so a backup restores on a site whose list
has since changed. Any other name under it refuses the backup, as `dataNameAllowed` does today. How they are laid out in the ZIP is the builder's choice, as long as a backup made before this change
still restores.

### Health

`site_health` gets a `files_route` probe, run only when `download_extensions` is not empty: it requests
`/_files/m_000000000000/probe.bin` and expects the route's own 404 (identified by a header or body only the route
sends), not the live release's 404 page. A failing probe says the `/_files/` rewrite rule is missing from
`public_html/.htaccess` (likely in a fork that updated the code but not the web root files). No header probe is
needed: PHP sets the headers.

### Docs

- `docs/media.md`: the two tiers (checked files and unchecked downloads), and a "Formats you list yourself"
  section: what it does, the block list and why, that the content is
  not checked, that files are served by PHP from `/_files/…`, the `X-File-Name` requirement. The "Not supported"
  section's "cannot be configured" wording is adjusted.
- `docs/configuration.md`: the new key.
- `app/config.example.php`: a commented example.
- `docs/reference.md` Known limitations: listed downloads are not content-checked, and are subject to the same size
  limit.

## Future (not built now)

The private store and `/_files/` route are the seam for these:

- **S3 storage** (any S3-compatible service: AWS, Cloudflare R2, MinIO, Wasabi), optional, with the local `data/`
  folder as the default. Needs request signing on `curl` rather than the AWS SDK, to stay deployable by FTP.
- **Signed links and CDN.** With S3, `/_files/<id>/<name>` answers with a redirect to a short-lived signed S3 or CDN
  link instead of streaming. URLs in pages do not change.
- **Access control.** Downloads only for signed-in visitors or behind a token, checked in the same route.
- **Moving the catalogue's downloads** (PDF, DOCX, ZIP, …) to the route and the store, with redirects from their
  `/media/…` URLs for published pages and older releases.
- **Images on S3 or CDN**: rendered URLs point at the CDN, which needs a re-render when storage changes.
- **Larger files**: chunked, resumable uploads, to get past `upload_max_filesize` for big models and videos.
- **Per-extension MIME types**, if a format needs a specific `Content-Type` for desktop apps to recognise it.

## Left to the builder

- Exact class layout for the storage seam (a `MediaStore` with a public and a private location, or two path helpers).
- Where private staging lives under `data/`, and the ZIP layout of backups.
- The full block list beyond the minimum above.
- The exact text of messages, in the style of the existing ones.

## Testing

- Config: valid list; uppercase, dotted, too-long, duplicate, catalogue and blocked extensions each refused with
  their own message.
- Processor: a listed extension is stored under `data/files/` whatever the content (text, ZIP, binary, a PHP
  script named `script.svg`, a Windows EXE named `model.ifc`); no name means not a listed download; an unlisted
  extension falls to the content check (an EXE named `document.pdf` with PDF accepted is refused; `content.xml` with
  `xml` not listed is refused); checked files unchanged.
- Route: 200 with every header; HEAD; 304 on ETag; 206 and 416 ranges; 404 for a bad id, bad name, `..`, a missing
  file and a file under `public_html/media/`; 405 for POST; no `Set-Cookie`.
- Library: dedupe, purge and sweep across both locations; ids never collide across them.
- Render: `/_files/…` links pass the broken-link check; refused under the preview prefix.
- Export and restore round-trip with private files, and a pre-change backup still restores; a backup with a
  blocked extension (`files/m_…/x.php`) or a malformed name under `files/` is refused.
- A file stays served after its extension is removed from config.
- Health: `files_route` ok with the rule, fail without it, absent when the list is empty; a `warn` when the list
  contains `exe` or another extension that runs on a visitor's computer.
- HTTP test (`./t-http`) on Apache for the rewrite rule and a real download.
