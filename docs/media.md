# Images and files

[chat-cms](../README.md) › Images and files

The chat adds images (JPEG, PNG, WebP, GIF) and PDFs to the media library; pages refer to them by id.
The type is decided from the file's content, never its name; SVG and every other type are refused.

- **Upload links.** For a file on your device, the agent calls `request_upload` and gives you a link
  `{base_url}/upload?t=…`. Open it, pick the file (or drop it on the page, or paste an image) and send it; the
  page previews the file, refuses a wrong type or size before sending, and shows the upload's progress. The
  agent then calls `check_upload`.
  A link is for one file and the person who asked for it, works for 15 minutes and allows 3 attempts
  (a refused file can be retried with the same link). No sign-in is needed on that page: the link is the key,
  so do not share it.
- **Import from a URL.** `import_media_from_url` downloads a file from a public `https://` address
  (plain `http://` only with `'media' => ['allow_http_import' => true]`). Addresses inside your network are refused,
  at most 3 redirects are followed, and the download stops after 15 seconds or at the size limit.
- **Alt text.** Every image needs alt text (1–500 characters) describing it; captions are optional (≤ 1000).
- **Processing.** Images are re-encoded (metadata dropped) and get smaller variants (`variant_widths`, default
  800 and 1600 px, as WebP when PHP's GD supports it) for `srcset`. Animated GIFs and PDFs are stored as they are;
  PDFs are served as downloads. Animated WebP is not accepted (upload a GIF or a still image). The same file uploaded
  twice is stored once.

**Limits.** `'media' => ['max_bytes' => …, 'max_pixels' => …]` in `app/config.php` (defaults 10 MB and 25 megapixels;
see `app/config.example.php`). PHP caps them further: the size limit is the smallest of `max_bytes`, `post_max_size` and
`upload_max_filesize` from `php.ini`, and the pixel limit is lowered to fit `memory_limit` (12 bytes per pixel above 48
MB). With PHP's default `memory_limit = 128M` that is about 7 megapixels, so a 12-megapixel phone photo is refused;
**use `memory_limit = 256M` or more** (256M allows about 18 megapixels, 384M the full 25). PHP's defaults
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

**`exif` recommended.** With PHP's `exif` extension, photos are turned the right way up from their camera orientation;
without it they are kept as stored and the upload reports `orientation_not_checked`.
