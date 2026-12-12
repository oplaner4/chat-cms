# Media on S3-compatible storage, with direct or server-only bucket access

Date: 2026-12-12. Status: approved.

## Intent

chat-cms is a template that many developers fork for their own sites. It runs on plain PHP webhosting, and today all
media live on that host: checked files (images, their resized copies, PDF, Office, MP4, …) in `public_html/media/`,
served by the web server, and listed downloads in `data/files/`, streamed by PHP at `/_files/…` (2026-12-11 design).
Every upload passes through PHP and is held in memory whole, which is why `media.max_bytes` defaults to 10 MB.

That limits how far a site can grow: the host's disk holds every file, the host sends every image and download, and
large files (models, videos, big PDFs) cannot be uploaded at all. The 2026-12-11 design named S3 as the next step and
built `/_files/<id>/<name>` as the seam for it.

This design adds **optional S3-compatible storage** (AWS S3, Cloudflare R2, Wasabi, self-hosted servers such as RustFS, …) for **all** media, in
one of two **access modes**, because a bucket may be reachable by visitors' browsers or only by the web server:

- **`direct`**: browsers reach the bucket. Large files upload straight to S3 with a signed link, pages link media to a
  public address (the bucket's own, or a CDN in front of it), and downloads redirect to signed links. Disk and traffic
  leave the host.
- **`server`** (default): only the web server reaches the bucket (a private bucket, or one on an internal network).
  Uploads pass through PHP, which streams them to S3; PHP serves the media from the bucket, optionally behind a CDN in
  front of the site. Disk leaves the host; traffic leaves it only with a CDN.

Local storage stays the default when no `storage` is configured.

Why: scalability (disk and traffic off the PHP host, large files) and CDN support.

## Goals

- `'media' => ['storage' => [...]]` in `app/config.php` switches a site to S3, in `server` or `direct` mode. Without
  it, a site keeps local storage.
- With S3, the bucket holds the only copy of every new upload (checked files with all their variants, and listed
  downloads); nothing stays on the host after the upload completes.
- **Every file is uploaded the same way**, whatever it is: an image, another checked file, or an unchecked listed
  download. Uploading never looks at what the file is; only the steps after it do (check, then processing).
- No file other than an image is held in memory whole, so large files can be uploaded: up to 5 GB in `direct` mode,
  up to the host's PHP upload limits otherwise. Images are read into memory for GD, only after their size and pixel
  count are known to fit the request's memory (see Image memory rule).
- Each mode has one upload path. In `direct` mode every file goes from the browser or the agent straight to the
  bucket through a short-lived signed link; in `server` and local mode every file goes through PHP, streamed to disk.
- Rendered pages link public media to `<public_url>/media/<id>/<file>` when `public_url` is set, else to
  `/media/<id>/<file>` on the site. Listed downloads keep `/_files/<id>/<name>`.
- An existing site moves to S3 with one CLI command, without broken images or links, including in rollbacks and in
  external links to `/media/…`.
- Works with any S3-compatible service through the S3 API with Signature Version 4. No full AWS SDK: the light
  AsyncAws S3 client, deployable by FTP with the rest of `vendor/`, as today.
- Backups in S3 mode hold content and settings only; the bucket protects media (its versioning or replication).

## Non-goals

- No multipart uploads (to S3 from the browser or from PHP): one `PUT` per object, so 5 GB per file at most, and an
  interrupted upload starts again.
- No upload through PHP in `direct` mode, and no direct upload in `server` mode: no fallbacks between paths.
- No signed CDN links (CloudFront, Bunny token auth). Listed downloads use signed S3 links in `direct` mode.
- No CDN cache purge (see Known limitations).
- No moving back from S3 to local storage with a command.
- No mixed storage: a site is either local or S3, for all its media (apart from the migration window, below).
- No access control for downloads (still future, in the same route).
- No change to how templates reach media (`media(id).url`, `.variants`). The media entry changes only by one
  optional property, `md5`, and `sha256` becoming optional (see Duplicates).

## Anti-goals (a failure even if it works)

- A media file is served from the site's own origin without the safety headers it has today (`nosniff`, sandbox CSP,
  `attachment` for non-inline types).
- A file becomes media without the content check its tier requires, because it took the direct path.
- A credential (access key, secret) ends up in a page, a backup, a log, a health result, an agent answer or a signed
  link's visible parts beyond the access key id S3 itself requires.
- Switching to S3 breaks images or download links on the live site, in a rollback, or in links from other sites.
- A failed or half-done upload leaves an entry that points at objects that are not in the bucket.
- A purged file stays reachable from the site or the bucket (a CDN cache aside).
- A misconfiguration fails silently: a wrong key, bucket, CORS rule or public address must show in `site_health` and
  in the upload error, naming what is wrong.
- Local sites change behaviour beyond uploads being streamed to disk (which only allows larger files).

## Approaches considered

**Storage:**

- **A. A storage interface with a local and an S3 implementation. Chosen.** Every place that touches media files
  (the final move after processing, dedupe, id allocation, purge, sweep, serving, health, export, restore) goes through
  one `MediaStore`. `LocalStore` keeps today's behaviour; `S3Store` makes the bucket the only copy.
- **B. Local stays primary, files are copied to S3.** The host still stores everything; removing local copies turns it
  into A. Rejected.
- **C. A PHP stream wrapper for `s3://`.** Rename, listing and `stat` behave differently on S3, which shows up as subtle
  bugs in dedupe and sweep. Rejected.

**S3 client:**

- **AWS SDK for PHP** (`aws/aws-sdk-php`). Covers every AWS service: tens of MB to upload by FTP for six operations.
  Rejected.
- **A small Signature V4 client of our own on Guzzle.** No new dependency, but signing (canonical encoding of keys,
  signed links), XML errors and paging are where hand-written S3 clients break, and the project would maintain that
  code. Rejected after checking the alternative below.
- **AsyncAws S3** (`async-aws/s3`). **Chosen.** An S3-only client with signing, signed links, custom endpoints,
  path-style addresses, streamed bodies, ranged and conditional reads, copy, listing with paging and typed errors.
  Cost: `async-aws/core`, `async-aws/s3`, `symfony/http-client`, `symfony/http-client-contracts` and `psr/cache` are
  added (a second HTTP client next to Guzzle). Three points were not confirmed from its documentation and are
  checked first (see S3 client).

**Uploads:**

- **Everything through PHP.** Works with any bucket, but large files hit the host's upload, time and memory limits.
  Kept as the `server` mode path.
- **Every file straight to S3 with a signed link, checked afterwards. Chosen for `direct` mode.** Large files never
  touch the host; images are fetched back once for GD processing. Needs CORS on the bucket and a three-step flow for
  agents and the upload page.
- **Images through PHP, other files direct.** Saves images one trip from S3, but mixes two ways in one mode. Rejected
  by the user: a chosen mode uses one path.
- **Size-dependent paths (small through PHP, large direct).** Two paths for the same files. Rejected.
- **Multipart.** Needed only beyond 5 GB or for resumable uploads. Left for later.

The two access modes were the user's requirement: a bucket may be private or reachable from the web server only.

## Design

### Config

```php
'media' => [
    'storage' => [
        'driver'     => 's3',
        'access'     => 'server',               // 'server' (default) or 'direct'
        'endpoint'   => 'https://<account>.r2.cloudflarestorage.com', // or https://s3.eu-central-1.amazonaws.com
        'region'     => 'auto',                 // AWS region; 'auto' for R2
        'bucket'     => 'example-site',
        'access_key' => getenv('S3_ACCESS_KEY'),
        'secret_key' => getenv('S3_SECRET_KEY'),
        // optional:
        'public_url'     => 'https://media.example.com', // required for 'direct'; optional CDN for 'server'
        'prefix'         => 'site-a/',      // key prefix, to share a bucket between sites; default ''
        'path_style'     => false,          // true for most self-hosted servers; default false
        'private_bucket' => 'example-files',// 'direct' only: listed downloads in a never-public bucket
    ],
    'max_bytes' => 2_000_000_000,           // existing key: now the one size limit for every file
],
```

Validated when config loads (`SchemaError`, the site refuses to start, like other `media` keys):

- `driver` is `local` (same as no `storage`) or `s3`; `access` is `server` or `direct`.
- `endpoint` is `https://host[:port]` with no path; `http://` only for `localhost`/`127.0.0.1` (a local S3 server in tests).
- `bucket` and `private_bucket` follow S3 bucket naming (3–63 chars, `[a-z0-9.-]`).
- `access_key` and `secret_key` are non-empty strings. Their values never appear in any message.
- `public_url` is `https://host[/path]`, no trailing slash, no query. It is the address under which `media/` lives,
  so it already includes `prefix` when the bucket's own address is used (`https://bucket.example.com/site-a`).
  - In `direct` mode it is required, and its host must differ from `base_url`'s host: files served by S3 lack
    `nosniff` and the sandbox CSP, so they must not be on the site's origin.
  - In `server` mode it is optional: a CDN whose origin is the site itself. Its host may be anything but `base_url`'s
    host (it would be pointless). PHP sets the safety headers, the CDN passes them on.
- `prefix` is empty or `[a-z0-9-]+/` segments ending in `/`.
- `private_bucket` is refused in `server` mode (nothing there is public anyway).
- `max_bytes` (existing key, default unchanged at 10 MB) becomes the one size limit for **every** file, images
  included; no separate limit by type. At most 5 GB in `direct` mode (one `PUT`). In `server` and local mode the
  effective limit is also capped by PHP's `upload_max_filesize` and `post_max_size`, as `MediaLimits::maxBytes` does
  today; `direct` uploads are not. Images are additionally bounded by the Image memory rule (Uploads), so a large
  `max_bytes` is safe for them too.

### Bucket layout

- Public media: `<prefix>media/<id>/<file>` (main file and variants, the same names as in `public_html/media/<id>/`).
- Listed downloads: `<prefix>files/<id>/<name>`, in `private_bucket` if set.
- Direct uploads before their check: `<prefix>incoming/<upload_id>/<name>` (in the bucket that will hold the file).

Every object under `media/` is written with headers that mirror `public_html/media/.htaccess`:
`Content-Type` (the catalogue type's), `Cache-Control: public, max-age=31536000, immutable`, and
`Content-Disposition: attachment` for every type except the inline images (`MediaKind::Inline`). Listed downloads are
written as `application/octet-stream` with `Content-Disposition: attachment; filename="<name>"`.

What S3 cannot set (`nosniff`, the sandbox CSP) is replaced by origin isolation in `direct` mode, and set by PHP in
`server` mode.

### Storage seam

One `MediaStore` interface with `LocalStore` and `S3Store`, chosen from config at startup. For a media id in the public
or private tier it covers:

- `put(id, tier, localFolder)`: move a processed staging folder into place (local: `rename`; S3: one PutObject per
  file, streamed from disk, then delete the staging folder);
- `putFiles(id, tier, files)`: S3 only, `direct` mode: write a set of in-memory files (a processed image and its
  variants), deleting those already written if one fails;
- `adopt(id, tier, incomingKey, name)`: S3 only, `direct` mode: CopyObject from `incoming/` to the final key with the
  final headers, then delete the incoming object;
- which tier holds an id (for `folderOf`, `findDuplicate`'s "still stored");
- `remove(id)` (purge, sweep);
- `exists(id)`: anything at all stored under the id (so a purged id is never reused);
- `stored()`: every stored media id with its age (local: a folder scan, as today; S3: a full ListObjectsV2 of the
  prefix grouped by id, using each object's `LastModified`; see Purge and sweep for how often);
- `open(id, file, range, conditions)`: a readable stream with size, mtime and etag, for serving (local: the file; S3:
  one GetObject with `Range` and the request's `If-None-Match`/`If-Modified-Since` passed through, so a 304 costs
  one request and no body);
- `signedGet(id, name, ttl)` and `signedPut(key, size, ttl)`: `direct` mode only.

Exact method names and shapes are the builder's.

**Staging is used wherever a file passes through PHP**: client uploads in local and `server` mode, and the
server-side ways in (`import_media_from_url`, `cms restore`) in every mode. It is a local working folder
(`public_html/media/.staging/<random>/`, `data/files/.staging/<random>/`, as today) where a file is prepared before it
becomes media:

- the streamed upload lands there, so it is never held whole in memory, and the check reads it there;
- image processing writes the re-encoded main file and the variants there;
- only when everything succeeded are the id allocated and the folder put into place in one step (local: a `rename`,
  so a half-written file is never served under `/media/`; S3: one PutObject per file, then the folder is deleted);
- a failure deletes one folder; leftovers from a crash are cleared after 1 hour by the clean-up, as today.

With S3 nothing in staging is ever served, so the public staging folder may move under `data/` (builder's choice).

A client upload in `direct` mode is already in the bucket, so it is not staged: non-image files are checked by ranged
reads and copied inside S3, and images are processed in memory (below). `incoming/` plays staging's role there.

### Content checks on parts of a file

Today `TypeSniffer` and `ZipEntries` take the whole file as a string. They are changed to read through a small
**random-access reader** (`size()`, `read(offset, length)`) with two implementations: a local file, and an S3 object
(ranged GetObject, with a small read cache so a ZIP's directory costs a few requests). The check runs the same way for
every type, images included, on whichever copy the mode has: the temp file, or the object under `incoming/`.

The S3 reader fetches a small object whole, in one GetObject into memory, when it is at most 8 MB (my call), and uses
ranged reads above that. A small ZIP-based file then costs one request instead of four or five; the check itself is the
same either way. Nothing of a direct upload is ever written to the server's disk: `incoming/` is in the bucket.

What each check reads must stay bounded (my call, builder sets the exact numbers): the opening bytes for the magic
number and `finfo` (a few KB); for ZIP-based types the end-of-central-directory search (last 64 KB plus the ZIP64
locator), the central directory itself (capped generously, such as 32 MB, so a real archive with very many files is
not refused; above the cap the message says the archive has too many entries), and the one entry that names the
format (`[Content_Types].xml`, `mimetype`), capped as today; for CSV/TXT, the sample the text check uses today.
Whether `finfo` reads beyond the bytes it is given on the target PHP versions is checked by the builder; the opening
read is sized so the result is the same as on the whole file.

### Uploads: one flow for every file

Every file goes through the same three stages, in every mode. Only the stages after the upload depend on the type:

```
upload (same for all files)  ->  check (by type)  ->  process (by type)  ->  store
```

- **Upload** never looks at the content or the name: the server only checks the ticket and the size against
  `max_bytes`. Images, other checked files and listed downloads are uploaded identically. As today, a file without a
  name or with an unknown extension is accepted when its content is an accepted type; the upload page keeps its own
  early check of extension and type, which only saves an attempt.
- **Check** decides the type and verifies it, through the reader (above): listed downloads by name only; every
  catalogue type, images included, by content, as today. A failed check refuses the file and removes the uploaded
  copy.
- **Process** is each type's own step, as in `MediaProcessor` today. Images: read the pixel size from the header and
  refuse above `max_pixels` before decoding, then decode, re-orient, re-encode and write the resized variants: new
  files. Every other type: nothing; the uploaded file is kept as it came.
- **Image memory rule, every mode.** An image is read into memory only after two things are known to fit: its pixel
  count (from the header, within `max_pixels`) and its file size. `MediaLimits` budgets
  `MEMORY_HEADROOM + pixels × BYTES_PER_PIXEL` today, sized for files of at most 10 MB; the file's bytes beyond what
  that headroom already covers are now added to what the request needs (so nothing accepted today is refused), and
  the image is refused as `too_large` (naming the size that would fit) when the
  request's memory cannot cover it. Independently, an image file above `max_pixels` × 4 bytes (about 100 MB with the
  defaults; my call) is refused before any of it is read: `max_pixels` bounds the decoded image but not the file,
  which can carry huge padding (oversized PNG chunks, JPEG segments) behind a small header. Whether a file is an image
  is decided by the check, from its opening bytes, never by its name.
- **Store** puts the result in place through the store: the new files (images), or the uploaded file itself (others).

**One path per mode** (the user's requirement: a chosen mode never mixes ways):

| | local and `server` | `direct` |
|---|---|---|
| Upload page and agents | `POST /upload?t=…`, streamed to a temp file | three steps, straight to S3 |
| `POST /upload?t=…` with a file | accepted | refused with `use_direct_upload` and the three steps |
| Where check and process read | the temp file | the object under `incoming/` (images: read into memory for GD) |
| Store | `put` of the staged folder | images: `putFiles` from memory; others: `adopt` (copy inside S3) |
| Duplicate key | SHA-256 and MD5, computed while streaming to disk | MD5, taken from the object's ETag (no full read) |
| Limit | `max_bytes`, capped by PHP's upload settings | `max_bytes`, at most 5 GB |

Server-side ways in are not client uploads and work the same in every mode, writing through the store:
`import_media_from_url` (the server fetches the URL, streamed to a temp file, with a time limit that grows with
`max_bytes`: 15 s plus 1 s per 2 MB, at most 10 minutes), `cms media push` and `cms restore`.

All client paths use the existing one-time upload links (`request_upload`, `UploadTickets`, `check_upload`): the
ticket stays the credential, with its alt text, attempts and status.

**Local and `server` mode:** the raw body (agents) or the multipart file (upload page) is written to a temp file under
staging, counting bytes, never held whole in memory; above `max_bytes` it is refused as `too_large`. PHP's own
multipart temp file is used as it is. Then check, process and store as above.

**`direct` mode:**

1. **Request.** The client sends `POST /upload/direct?t=…` with the file name and size (`X-File-Name`,
   `X-File-Size`). The site checks the ticket (without using an attempt) and the size against `max_bytes`. It records
   the **pending upload** on the ticket (name, size, object key) and answers with a signed `PUT` URL for
   `incoming/<upload_id>/<random>` whose signature covers `content-length` (S3 refuses any other size) and
   `content-type: application/octet-stream`, plus the headers to send. A ticket has one pending upload: a new request
   replaces it and deletes the previous object, so a ticket can never hold more than one object in `incoming/`. The
   link's lifetime follows the size: about 1 MB/s, at least 15 minutes, at most 12 hours (my call); the ticket is
   extended to the link's expiry so a slow upload of a large file can still complete.
2. **Upload.** The client `PUT`s the file to that URL.
3. **Complete.** The client sends `POST /upload/complete?t=…`. The site claims the ticket (one attempt, as `receive`
   does today), HEADs the pending upload's object (it must exist with the recorded size), then:
   - **check** through the S3 reader; the content decides the type, exactly as in a PHP upload (a PDF named
     `report.docx` is stored as `report.pdf`: the copy can target any key);
   - **duplicate:** an entry in the same tier with the same MD5 → the existing id is answered;
   - **process**, images only, in memory, under the Image memory rule: size (from the HEAD) and pixel count (header,
     ranged read) are checked before anything else is downloaded; then the object is read into memory, decoded by GD,
     and the main file and each variant are encoded into memory;
   - **store**: images: one PutObject per encoded file, straight from memory; others: `adopt` the object (CopyObject
     inside S3 to its final key, named from the decided type, with the final headers, `MetadataDirective: REPLACE`;
     no data through PHP).
   The incoming object is deleted in every outcome: stored, duplicate or refused. A refusal gives the ticket back
   with its reason, as today.

**Completing survives a lost connection.** Copying a multi-GB object inside S3 (and, in `server` mode, sending a large
file on to S3) can take longer than a gateway allows a request (often 30 to 100 seconds), after the ticket is already
claimed. So in every mode:

- the work after the claim continues when the client disconnects (`ignore_user_abort`), and its outcome is always
  recorded on the upload status (`UploadTickets`: done with the media id, or rejected with the reason), as today;
- while it runs the status is `processing` (new), so a second `complete` or `POST /upload` for the same ticket
  answers "still processing" instead of starting again;
- the upload page, on a timeout or a lost answer, polls the upload's status (`GET /upload/status?t=…`, new, returns
  what `check_upload` returns) until it is done or rejected; agents use `check_upload`, as today;
- a run that died (the process was killed) leaves `processing` behind: after 15 minutes without progress the status
  becomes rejected with `server_error` and the attempt is given back; the incoming object, if any, goes with the
  sweep. "Without progress" matters for uploads through PHP: on some servers the body is still arriving after the
  claim, so the mark is refreshed while bytes arrive (at most every 30 seconds) and the ticket lives as long as it is
  claimed;
- an upload through PHP whose body is shorter or longer than its `Content-Length` is refused as not arrived
  completely: with `ignore_user_abort`, a dropped connection must never be stored as a complete file.

**Duplicates: one rule on every path.** Today duplicates are found by `sha256`. A direct upload never passes through
PHP, so its SHA-256 is unknown without reading it back whole; what S3 gives for free is the ETag, which for a single
`PUT` without SSE-KMS or SSE-C is the content's MD5 (AWS, R2, RustFS). So:

- the media entry gains an optional `md5` property (of the uploaded original, like `sha256`); `sha256` becomes
  optional, and an entry must have at least one of the two (schema change in `SchemaRegistry`);
- every path where the bytes pass through PHP (local and `server` uploads, `import_media_from_url`) computes both
  while streaming and records both;
- a direct upload records `md5` from the ETag when it has MD5's shape (32 hex digits, no `-`), and no `sha256`. When
  the ETag is something else (a bucket with SSE-KMS, for example), PHP reads the object once and computes both (my
  call: rare, and it keeps "at least one of the two" true);
- two files are duplicates when their `sha256` match, or, when either lacks `sha256`, their `md5`. Size is not part
  of the rule: an entry's `bytes` is the size of the stored original, which for an image is the re-encoded file, not
  the upload.

MD5 is used only to spot identical uploads by people allowed to upload, never as a safety check: the content check
runs before the duplicate lookup, so a crafted collision can only resolve to a file that already passed its check. Entries written
before this change have only `sha256`, so a direct upload of a file first stored before the change is stored again
(my call: harmless, and avoids reading whole files back through PHP).

**`incoming/` is never public.** Until a file passes its check it exists only under `incoming/`, never linked and never
served. The docs say a public policy must cover `media/*` only, and `s3_private` (Health) also probes `incoming/`. On a
service whose public access is bucket-wide (an R2 public bucket), `private_bucket` is required in `direct` mode and
`incoming/` goes there for every upload (my call); the adopt step then copies across buckets, which CopyObject does
within the same service.

**The upload page in `direct` mode** (`upload.js`):

- Picks or drops a file and checks type and size in the browser, as today.
- Runs the three steps with `XMLHttpRequest`, showing the `PUT`'s progress, then "Checking the file…" during step 3
  (polling the status when the answer is lost, above), then the same done or rejected message as today with the
  attempts left.
- A failure before step 3 (network, CORS, expired link) is shown with a retry, which starts again at step 1 and uses
  no attempt.
- Without JavaScript the page says JavaScript is needed to upload on this site, instead of a form that cannot work.
- The page's CSP gets `connect-src` for the bucket's origin, in `direct` mode only.

**Agents in `direct` mode:** `request_upload`'s `upload_hint` gives the three steps with `curl` examples:

```
curl -X POST "$URL/direct" -H 'X-File-Name: model.ifc' -H 'X-File-Size: 812345678'   -> {put_url, headers}
curl -T model.ifc -H 'Content-Type: application/octet-stream' "$put_url"
curl -X POST "$URL/complete"                                                       -> {status, media_id} or {reason}
```

`check_upload` reports the result as today. `curl -T` streams the file; `--data-binary @file` reads it into memory
whole, so the existing hint for uploads through PHP (`MediaTools`) changes to
`curl -X POST -T <file> -H "X-File-Name: …" "<url>"` as well, now that large files are possible.

**Upload order and failure** (the half-done upload anti-goal): objects are written before the entry. If a PutObject or
CopyObject fails, the objects already written for that id are deleted and no entry is written; if the entry write
fails, the objects are deleted (as `Fs::removeTree($target)` today). Whether the S3 work runs inside the write lock or
with the id reserved and the lock released is the builder's choice; for files above a few MB releasing it is preferred,
since holding it blocks other writes for the upload's length.

**Abandoned direct uploads:** the docs tell the developer to add a lifecycle rule expiring `incoming/` after 1 day;
the site's sweep also deletes `incoming/` objects older than 1 day, so it works without the rule.

### Serving

| | local | `server` | `direct` |
|---|---|---|---|
| Page links to public media | `/media/…` | `/media/…`, or `<public_url>/media/…` with a CDN | `<public_url>/media/…` |
| `/media/…` on the site | web server, from disk | PHP streams from S3 | PHP answers 302 to `public_url` |
| `/_files/…` | PHP streams from disk | PHP streams from S3 | PHP answers 302 to a signed GET |

- **The `/media/` fallback.** The shipped `public_html/.htaccess` gains a rule: a request under `/media/` for a file
  that does not exist on disk goes to `index.php`. With local storage that is the existing 404. Paths are validated
  like `/_files/` (media id, file name shape); anything else is 404. A `site_health` probe checks the rule when S3 is
  on, as `files_route` does.
- **PHP streaming in `server` mode** reuses `FileDownloadController`'s handling (ETag, `If-None-Match`,
  `If-Modified-Since`, single ranges, 416, HEAD, chunked output, no session) with the store's `open`. For `/media/…` it
  sets what `media/.htaccess` sets today: the catalogue `Content-Type`, `nosniff`, the sandbox CSP, the long cache, and
  `attachment` except for inline images. For `/_files/…` its headers stay as they are.
- **The signed GET in `direct` mode** is valid 5 minutes (my call). It carries no `response-*` overrides: the object
  is already stored as `application/octet-stream` with `Content-Disposition: attachment`. The redirect carries
  `Cache-Control: no-store`, `nosniff` and the route's CSP. No HeadObject first; a missing object shows as S3's own
  404 at the signed link (my call).
- **The `/media/` redirect in `direct` mode** is a `302` with `Cache-Control: public, max-age=3600` (my call), not a
  `301`: browsers keep a permanent redirect indefinitely, which would pin visitors to an old address after
  `public_url` changes.
- **`server` mode without a CDN is slower than local storage for images**: each first view of an image is a PHP
  request plus an S3 request, where the web server used to send a file. The long cache time limits it to first views.
  The docs recommend a CDN (`public_url`) for `server` mode on any site with real traffic.

### URLs and rendering

- `MediaUrl::of` takes the store's public base: `''` when no `public_url`, else `public_url`. Variants in
  `ContentSnapshot::media` use the same base (today hard-coded `'/media/'`). Listed downloads stay `/_files/…`.
- `ContentSnapshot::mediaUrls()` contains the URLs pages will use, so the broken-link check accepts them.
- **`/media/…` written by hand** into content (Markdown links, template `url()`): with a `public_url`, the renderer
  rewrites a valid `/media/<id>/<file>` to `<public_url>/media/<id>/<file>` and the broken-link check accepts the
  relative form as before (my call: content written before the switch keeps publishing, and the fallback would
  redirect it anyway).
- `Links::isMedia` also treats URLs under `public_url` as media (never prefixed).
- **CSP:** the origin of `public_url` is added to the live site's CSP (`FixedRoutes::csp`: `default-src` and
  `img-src`, so video via `media-src` falls back to `default-src`) and to the draft preview's (`SecurityHeaders::preview`:
  `img-src` and `media-src`). `site_health`'s `live_page` check compares against the same value.
- **The media base is part of a release.** The release manifest records the base it was rendered with.
  `site_health` warns when the live release's base differs from config. **Rollback** re-renders the target release
  when its recorded base (absent = `''`) differs from the current one, as it already re-renders a pruned release (my
  call: an old release's CSP would otherwise block its redirected images).
- The MCP media tools return the same URLs pages use.

### Moving an existing site: `cms media push`

A CLI command (CLI only: no request time limits):

1. Requires `storage` to be valid and the bucket reachable (the `s3_bucket` check); works whether `driver` is
   already `s3` or still `local` with the `s3` settings present (`driver: local` plus the other keys is allowed and
   means "configured, not switched").
2. Uploads every `public_html/media/<id>/` file and every `data/files/<id>/` file to its key with the headers above.
   Skips an object that already exists with the same size (resumable). Prints progress and a summary; exits non-zero
   if any file failed.
3. `--remove-local` (a separate run, only with `driver: s3`): deletes each local file whose object exists with the
   same size, and each local media folder whose id has no media entry at all.

**Purge and sweep during the migration** (my call): whenever `storage` settings are present, purge and sweep remove an
id from both places, the bucket and the local folders, so a takedown never leaves a copy behind.

Documented order: add `storage` with `driver: local` → `cms media push` → set `driver: s3` → `cms media push` again
(catches files uploaded since the first push; from the switch on, new uploads go to the bucket) → `cms render` → check
the site and `site_health` → `cms media push --remove-local`. Rendering comes after the second push: pages rendered
earlier would link to objects that are not in the bucket yet.

While local copies remain with `driver: s3`: id allocation and the duplicate check look in both places; the web server
keeps serving a local `/media/…` file that still exists (the fallback only handles missing files); `--remove-local` also
removes the emptied folders.

### Purge and sweep

Same rules as today, through the store. With S3, purge deletes every object under the id's prefix in both tiers (and
both buckets) and lists to confirm none remain. Deleting objects does not purge a CDN's cache.

**On S3 the sweep runs from one bucket listing, at most once a day.** The sweep needs to know which ids are stored
and how old they are. Locally that is a folder scan, done on every run (hourly, `Cleanup::INTERVAL`), as today. On S3
it is a full listing of the prefix, which for a large bucket costs hundreds of requests, so there the whole sweep runs
at most once a day (the time of the last run is kept like `data/cleanup-last`). From that one listing it removes, by
today's rules, ids that no page ever referenced and are old enough, ids without any entry (left by a crash between
writing objects and writing the entry), and `incoming/` objects older than 1 day. The media entries cannot drive the
sweep instead: purged and already swept media keep their entry history, so each would have to be looked up in the
bucket again on every run.

### Backups and restore

- **Export with S3:** the zip holds `data/` only. The manifest records `media_included: false` and
  `media_store: 's3'`. `export_site`'s answer says media live in the bucket and recommends bucket versioning.
  `export_max_media_bytes` does not apply.
- **Restore into an S3 site** (`cms restore`): a backup's `media/` and `files/` are uploaded to the bucket (skipping
  objects that exist with the same size) instead of written locally, then the live release is re-rendered. A backup
  without media restores as today and expects the bucket to hold the files.
- **Restore into a local site** of a backup made in S3 mode: as a backup without media today; the message says the
  media must be copied from the bucket.

### Health

With S3 settings present, `site_health` adds:

- `s3_bucket`: PutObject, HeadObject and DeleteObject on `<prefix>media/.probe-<random>` (and in `private_bucket` if
  set). Fail with the S3 error code (`AccessDenied`, `NoSuchBucket`, `SignatureDoesNotMatch`, …) and what it usually
  means; never the keys.
- `media_route` (`driver: s3`): the `/media/` fallback reaches PHP.
- `s3_public` (`public_url` set): one stored public object through `public_url` answers 200 with the `Content-Type`
  written (in `server` mode through the CDN, so also the `nosniff` header). Fail names the URL.
- `s3_private` (`direct`): writes a probe object under `incoming/` (and reads one stored listed download, if any,
  under `files/`) and fetches each at `public_url`'s address. **Fail** if the `incoming/` probe answers 200: unchecked
  uploads would be public before their check (typical for an R2 public bucket); the message says to set
  `private_bucket` or limit the public policy to `media/*`. **Warn** if only `files/` answers 200.
- `media_leftover` (`driver: s3`): warns when local media folders remain whose files are not in the bucket (run
  `cms media push`), and notes, without warning, local copies that are (run `--remove-local` when ready).
- `s3_cors` (`direct`): a CORS preflight for `PUT` from the site's origin to the bucket's endpoint. Fail says the
  upload page cannot upload and points to the docs' CORS example.
- The existing `media_folder` probe and local disk checks of media run only with local storage.

Upload errors caused by S3 (network, auth) are reported to the uploader as "the media storage refused the file:
<code>" and logged; the agent is told to run `site_health`.

### S3 client

**AsyncAws S3** (`async-aws/s3` ^3.5, PHP ^8.2), wrapped in one small class of ours so the store never touches the
library directly (and tests can fake that class):

- constructed from config: `endpoint`, `region`, `pathStyleEndpoint` from `path_style`, credentials from
  `access_key`/`secret_key`;
- operations used: `putObject` (body as a stream resource, with `ContentType`, `CacheControl`,
  `ContentDisposition`), `headObject`, `getObject` (with `Range`, `IfNoneMatch`, `IfModifiedSince`; body read as a
  stream), `copyObject` (`MetadataDirective: REPLACE`), `deleteObject`, `listObjectsV2` (its own paging), and
  `presign()` for the signed GET link (the signed PUT link is our own, see finding 5);
- errors: the library's typed exceptions (`NoSuchKeyException`, `NoSuchBucketException`, …) and its HTTP exceptions are
  turned into our code-and-message form for uploads and `site_health`; never the keys;
- timeouts: connect 10 s, request scaled to size (my call), set on the Symfony HTTP client it uses.

**Spike findings** (run 2026-12-12 with `async-aws/s3` 3.5.0 against RustFS in a container; MinIO's free edition
was archived in April 2026 and its images are gone, so RustFS, a single container with an Apache licence, takes its
place as the local test server):

1. **Packages.** 3.4 MB in `app/vendor/`. On the project's PHP 8.3 floor Composer picks `symfony/http-client` 7.4
   (8.x needs PHP 8.4) and adds `symfony/polyfill-php83`.
2. **Operations.** Put from a stream with content type, cache control and disposition; head; ranged get; get as a
   stream; conditional get; copy with replaced metadata; paged listing; delete; signed GET: all work, with region
   `us-east-1` and with `auto`, path-style, a key holding a space, `+` and a non-ASCII letter. The ETag is the MD5.
3. **Errors as the library gives them.** A missing key: `NoSuchKeyException`. A missing bucket: `NoSuchBucketException`
   on a listing, but `NoSuchKeyException` on a head (a head has no body to tell them apart). Wrong keys:
   `ClientException` 403, with the code `SignatureDoesNotMatch` only when the answer has a body. A conditional get
   that matches: `RedirectionException` 304, to be caught as "not modified", not as a failure.
4. **No `headBucket`.** The library has `bucketExists()` and `listObjectsV2`; the `s3_bucket` health check lists with
   `MaxKeys: 1`, which also proves the keys may list. It has `getBucketCors` (for `s3_cors`) and `deleteObjects`
   (removing a media id's objects in one call). It has no call to set a bucket policy; tests that need a public
   prefix (part 3) set it another way.
5. **A signed PUT link from the library does not pin the size or the type.** Its signed links cover only the `host`
   header: a body of another size or type is accepted. A link signed by a function of our own (about 20 lines,
   Signature V4 over `content-length`, `content-type` and `host`, payload unsigned) is enforced: another size or type
   gets 403. **Decision for part 3:** that one link is signed by our own function, tested with fixed-clock vectors and
   against the local server; everything else stays with the library.

**Not yet verified: Cloudflare R2** (it needs a bucket and keys). Region `auto` and the calls above are expected to
work there as on RustFS; the script used for the spike takes an endpoint, region and keys, and is run against R2
before the docs name R2 as supported. If it fails there, the result decides between a workaround and dropping R2 from
the list.

### Docs

- `docs/media.md`: "Storing media on S3": the two access modes and when to pick which, the public address and CDN,
  the bucket layout, which objects must be public in `direct` mode (`media/*`) and which must not (`files/*`,
  `incoming/*`), `private_bucket`, the CORS rule for `direct` mode, the `incoming/` lifecycle rule, `max_bytes` as the
  one size limit.
- `docs/configuration.md`: the `storage` keys and `max_bytes`'s new meaning.
- `docs/operating.md`: moving a site with `cms media push`, backups in S3 mode, bucket versioning.
- `app/config.example.php`: a commented example with `getenv`.
- `docs/reference.md`: the new CLI command, the new upload endpoints, Known limitations.

### Known limitations

- A purged file can stay reachable in a CDN's cache until its cache time runs out (one year by default); purge it in
  the CDN by hand if it must disappear now.
- One `PUT` per file: at most 5 GB in `direct` mode, and an interrupted upload starts again.
- In `server` and local mode, file size is limited by PHP's upload settings and the request's time limit.
- `server` mode without a CDN serves every first view of an image through PHP and S3: slower than local storage.
- GD decodes an image in memory: images are also limited by `max_pixels`, in every mode.
- In `direct` mode the upload page needs JavaScript, agents need three calls per file, and a CORS mistake on the
  bucket blocks every upload (`s3_cors` reports it).

## Build order

One design, three plans, each shippable and useful alone:

1. **Streamed uploads and the storage seam, local only.** `MediaStore` with `LocalStore`; uploads streamed to disk;
   reader-based content checks; the Image memory rule; `md5` in entries; `processing` status and status polling;
   `curl -T` in the hint. No S3. A local site gains large files and nothing else changes.
2. **S3 in `server` mode.** The S3 client wrapper (the AsyncAws spike is done, see S3 client), `S3Store`, config, PHP serving of `/media/…` and `/_files/…` from the
   bucket, optional CDN `public_url` with URL, CSP and rollback handling, `cms media push`, purge and sweep on S3,
   backups, health.
3. **`direct` mode.** Signed uploads with `incoming/`, in-memory image processing, `adopt`, the upload page's and
   agents' three steps, `public_url` on the bucket, redirects, `private_bucket`, CORS and privacy health checks.

## Left to the builder

- Exact `MediaStore` and reader interfaces and class layout; how `Paths` and the store split.
- Whether S3 work runs inside the write lock.
- The read caps of the partial content checks.
- Where public staging lives with S3; the `/media/` fallback rule's exact form.
- Message texts, in the style of the existing ones.

## Testing

- S3 client wrapper: config to client options (endpoint, region, path style); each library exception mapped to its
  code and message with no key in it; signing itself is the library's and is exercised by the integration run against a local S3 server.
- Config: each invalid key refused with its own message; `public_url` on the site's host refused; `private_bucket` in
  `server` mode refused; `max_bytes` above 5 GB in `direct` refused; keys never in messages.
- Reader-based checks: every catalogue type accepted and rejected as today through a local-file reader and the S3
  reader, with the same fixtures; the S3 reader makes one request for an object up to 8 MB and ranged reads above; ZIP64, a ZIP with its directory over the cap, and a 1 GB sparse file read with bounded memory.
- Store contract tests against `LocalStore` and `S3Store` over a fake of our S3 client wrapper: put, adopt, exists, remove, ids
  with ages, open with ranges; a failure in the middle of a put leaves no objects and no entry.
- Uploads, local and `server`: any file (an image too) above `memory_limit` streams to disk; `too_large` above
  `max_bytes`; an image above `max_pixels` refused before decoding.
- Uploads, `direct`: `POST /upload` with a file refused; the same three steps for an image, a PDF, a DOCX and a listed
  download; signed PUT bound to the size; link lifetime and ticket extension follow the size; a renamed file stored
  under its content's type; a file without a name accepted by content; a missing or wrong-size object refused; a
  second request replaces the pending upload and deletes its object; a duplicate (same MD5) answered with
  the existing id; the incoming object deleted in every outcome; an image stored with its variants; ticket attempts
  as today.
- Completing: a disconnected client still gets its upload stored and recorded; a second `complete` during
  `processing` does not start again; a `processing` status without outcome for 15 minutes becomes `server_error`
  with the attempt given back; the status endpoint answers what `check_upload` does.
- Image memory rule: an image with a small header and padding above `max_pixels` × 4 bytes refused as `too_large`
  before it is read into memory, in every mode; an image whose bytes plus decode do not fit the request's memory
  refused with the size that would fit; a file named `.pdf` whose content is an image falls under the rule.
- Duplicates: the same file sent through PHP twice, direct twice, and once each way (after this change) is stored
  once; an entry with only `md5`, only `sha256`, or both is valid; with neither, invalid; an ETag that is not an MD5
  leads to one read of the object.
- Library: dedupe, id allocation, purge and sweep through the store; purge with both copies present removes both;
  on S3 the sweep lists the bucket at most once a day, and that run removes unreferenced ids, ids without an entry
  and old `incoming/` objects.
- Render: base URL for files and variants per mode; hand-written `/media/…` rewritten; listed downloads stay
  `/_files/`; the CSP holds the origin; rollback re-renders a release with another recorded base.
- Serving: `server` mode streams `/media/…` with every header, 304 (one S3 request, no body), 206, 416; `direct` mode
  302 to `public_url` with a one-hour cache and 302 to a valid signed URL with `no-store`; bad paths 404 in every mode.
- `cms media push`: uploads, skips existing, resumes; `--remove-local` refuses with `driver: local`, keeps files whose
  object is missing, removes folders without an entry and emptied folders; a file uploaded locally between the first
  push and the switch is in the bucket after the second push; `media_leftover` warns until then.
- Export and restore in S3 mode.
- Health: each new check's ok, fail and warn cases.
- Integration against RustFS (a container next to `scripts/test-http`'s or a separate script, builder's choice), both modes: upload
  small and large files, render, fetch, download, purge.
