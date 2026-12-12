# Reference

[chat-cms](../README.md) › Reference

## Security notes

- **Uploaded media are public before publish.** Anyone with the direct link can fetch them.
- **Dev sign-in and dev tokens are for your own computer only.** Never set `CHATCMS_DEV_AUTH=1` on a public host.
  `site_health` fails while dev sign-in is enabled on a public `base_url`.
- **The `Authorization` header must reach PHP.** The shipped `.htaccess` sets `CGIPassAuth On` (Apache 2.4.13+) and
  has a rewrite fallback. If `site_health` reports that the host strips the header, ask the host to enable
  `CGIPassAuth` or to pass `Authorization` to PHP.
- **Secrets stay on the server.** `app/config.php`, `data/auth/` (signing keys, sessions) and the logs are never
  served. Backups leave out `app/config.php`, `data/auth/` and `data/logs/`; they include the audit log and
  `data/setup.log`, which hold user ids but no secrets, so keep backups private. Keep `app/` and `data/` outside
  the web root where you can.
- **Headers.** The live pages carry a strict Content-Security-Policy, `X-Frame-Options: DENY`, `nosniff` and a
  referrer policy. On HTTPS they also carry HSTS. Add outside origins with `csp_origins`.

## Known limitations

- **One sign-in flow per browser at a time.** Starting a second sign-in in the same browser cancels the first.
- **Scale:** made for sites of up to a few hundred pages. Every publish renders the whole site in one request, so a
  host's PHP time limit sets the ceiling.
- **Web servers:** the `.htaccess` set is verified on Apache with mod_php and with PHP-FPM. **LiteSpeed is
  unverified.** Its handling of the HSTS `expr=` line, of `[R=404]` and of the `REDIRECT_STATUS` condition is
  untested. Where `REDIRECT_STATUS` is never set, only URLs whose path contains `releases`, a `%` or `/.` answer
  404, not the whole site. `site_health`'s `live_page` check reports a host where the live pages are not served
  correctly. nginx does not read `.htaccess` files.
- **Reverse proxies that rewrite `Host`:** the dynamic routes (`/mcp`, `/oauth/…`, `/signin`, …) answer 421 unless
  the request's host and port match `base_url`. `trusted_proxies` does not change this; the proxy must pass the
  original `Host` on.
- **Media types:** SVG, AVIF, HEIC, video and audio shown in the page, and PDFs shown in the page are not supported;
  see [Images and files](media.md#not-supported).
- **Unchecked downloads** (`media.download_extensions`) are accepted by the end of their name only; the content is not
  checked. They use the same size limit as other files and are only served as downloads from `/_files/`; see
  [Formats you list yourself](media.md#formats-you-list-yourself).
- **S3 media without a CDN are slower than local files.** Every first view of an image goes through PHP and the bucket
  (the one-year cache limits it to first views). A site with real traffic should set `media.storage.public_url` to a
  CDN; see [Storing media in an S3 bucket](media.md#storing-media-in-an-s3-bucket).
- **A purged file can stay in a CDN's cache.** `purge_media` deletes the objects in the bucket, not the CDN's copies,
  which stay until their cache time (one year) runs out. Purge it in the CDN as well when it must go now.
- **File size with S3 media is still bounded by PHP.** Uploads go through PHP in this mode, so `max_bytes` is capped by
  `upload_max_filesize` and `post_max_size` (often 2 MB on shared hosting) and by the request's time limit.
- **S3 services:** the S3 client is tested against RustFS. Other services, such as Cloudflare R2, are not verified yet.
  Only the mode where the web server alone reaches the bucket exists; direct browser access to the bucket is not
  available.
- **Your own files in the web root are not served.** Only the live release, `public_html/media/` and certificate
  challenge files in `public_html/.well-known/acme-challenge/` and `.well-known/pki-validation/` are. Other files
  uploaded there (for example a search-console verification file) answer 404.

## Upload status

`GET /upload/status?t=<ticket>` answers with JSON and `Cache-Control: no-store`; the ticket is the `t` of the upload
link. An unknown ticket gets 410 with `{"status":"expired","message":…}`. The status is one of:

| `status` | Meaning |
|---|---|
| `waiting` | No file has arrived yet; the answer holds `attempts_left` |
| `processing` | A file is being checked and stored; a second `POST` on the ticket gets `409`; the answer holds `attempts_left` |
| `done` | Stored; the answer holds `media_id` and `warnings` |
| `rejected` | Refused; the answer holds `reason` and `attempts_left` (the `message` comes only in the 422 answer to the `POST`) |
| `expired` | The link has run out; the answer may hold the `reason` of the last refusal |

The `check_upload` tool reports the same statuses; for `processing` it says the upload cannot be retried yet.

## People tools (admin only)

Set up in [Managing people from the chat](configuration.md#managing-people-from-the-chat). Only admins see and can use these tools.

| Tool | Arguments | What it does |
|---|---|---|
| `list_users` | none | Everyone: people from `config.php` (`source: config`, changed only there) and people added from the chat (`source: chat`, `status` `pending` or `active`), with name, e-mail where known, role, id, who added them and when |
| `add_user` | `email`, `role` | Adds a pending person. Returns a message with the connector URL to pass on; nothing is sent. Refuses a duplicate or invalid e-mail, and when no `signin` is set or it is `dev` |
| `set_user_role` | `user`, `role` | Changes the role of a person added from the chat (`user` is an e-mail or `provider:id`). Applies to their next call |
| `remove_user` | `user` | Removes a person added from the chat and ends their tokens and browser sessions. Destructive |

Roles are `editor`, `publisher` and `admin`. The MCP server offers each person only the tools their role allows:
`get_audit_log`, `site_health`, `export_site` and `purge_media` need publisher, the people tools admin. A hidden tool
is not in the tool list, and a call to it is answered as an unknown tool. A role change shows in the tool list at the
client's next reconnect. The tools refuse people set in `config.php`, changing yourself, and
removing or demoting the last admin. The audit log records `user.added`, `user.role_changed` (old and new role),
`user.removed` and `user.linked` (a person's first sign-in).

## The `php app/bin/cms` commands

`php app/bin/cms help` lists them. They need a shell on the server; everything here can also be done from the chat or
by FTP, see [Operations](operating.md#operations).

| Command | What it does |
|---|---|
| `cms init` | Seeds the starter content (`app/seed.php`) and publishes the first release (no `allow_setup` needed) |
| `cms render` | Re-renders the live release, after changing templates or the schema |
| `cms status` | Shows the live release, pointer mode, draft state and code changes |
| `cms check` | Runs the local health checks (exit 1 when one fails) |
| `cms gc` | Runs the clean-up now: expired sign-in records, old releases, abandoned media, old exports |
| `cms backup` | Writes a backup zip to `data/exports/`: content, release history, media up to the size limit |
| `cms revoke-user <provider:id>` | Revokes every sign-in of one person (e.g. `github:1234`): tokens and browser sessions |
| `cms restore <zip> [--replace]` | Restores a backup, then re-renders the live release; `--replace` is needed on an installed site |
| `cms media push [--remove-local]` | Copies the local media into the S3 bucket of `media.storage`, skipping objects that are already there with the same size; exits with an error if a file failed. `--remove-local` (driver `s3` only, a separate run) deletes the local files the bucket holds, see [Moving the media to a bucket](operating.md#moving-the-media-to-a-bucket) |
