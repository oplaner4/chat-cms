# chat-cms

Website content managed from an AI chat over MCP.

## Run the tests

```bash
./t
```

`./t-http` checks the `.htaccess` files on real Apache, with mod_php and with PHP-FPM: it starts its own
throw-away hosts on ports 18080 and 18081 (`CHATCMS_HTTP_PORT_PHP`, `CHATCMS_HTTP_PORT_FPM`) with a copy of the
site, and never touches your `data/`, `app/config.php` or the `web` container.

## Try it with Claude Code

```bash
cp app/config.example.php app/config.php
# edit app/config.php: base_url 'http://localhost:8080', add yourself to 'users' as publisher,
# and a 'dev_tokens' entry with a random token of 32+ characters (letters, digits and - . _ ~ + /)
docker compose up -d web
docker compose run --rm dev php app/bin/cms init
claude mcp add --transport http website http://localhost:8080/mcp --header "Authorization: Bearer <token>"
```

Then ask Claude to describe the site.

Dev tokens (`CHATCMS_DEV_AUTH=1`) are for local use only; never enable them on a public server.

## Sign-in

People sign in with an outside account; `users` in `app/config.php` is the allow-list (provider, account id, role).
The same sign-in serves the chat connector (OAuth) and the draft preview at `{base_url}/_preview/`
(`/signin` to sign in, sign out from the same page).

### Sign in with GitHub

1. GitHub → Settings → Developer settings → OAuth Apps → New OAuth App.
   Homepage URL: `{base_url}`; Authorization callback URL: `{base_url}/oauth/callback`.
2. Generate a client secret and put both values in `app/config.php`:
   ```php
   'signin' => ['provider' => 'github', 'client_id' => 'Ov23li…', 'client_secret' => '…'],
   ```
3. Add yourself to `users` with your **numeric** GitHub id (not the login name), from
   `https://api.github.com/users/<login>` (field `id`):
   ```php
   'users' => [['provider' => 'github', 'id' => 1234567, 'name' => 'alice', 'role' => 'publisher']],
   ```

### Any OpenID Connect provider

Register a web application with the provider, redirect URI `{base_url}/oauth/callback`, then:

```php
'signin' => [
    'provider' => 'oidc',
    'discovery_url' => 'https://idp.example.com/.well-known/openid-configuration',
    'client_id' => '…',
    'client_secret' => '…',
],
'users' => [['provider' => 'oidc', 'id' => '<the sub claim>', 'name' => 'alice', 'role' => 'publisher']],
```

Sign-ins with an unverified e-mail are refused unless `'require_verified_email' => false`.

Known limitation: one sign-in flow per browser at a time; starting a second one in the same browser invalidates the first.

### Local testing without an outside account

With `'signin' => ['provider' => 'dev']` and the environment variable `CHATCMS_DEV_AUTH=1` (set for the
`web` service in `compose.yaml`), the login page is a local list of the people in `users`: pick one.
Never use the dev provider on a public server; without `CHATCMS_DEV_AUTH=1` it refuses to work.

### Connect claude.ai

In claude.ai → Settings → Connectors → Add custom connector, enter the URL `{base_url}/mcp`.
Claude registers itself, you approve it on this site's consent page and sign in; your role comes from `users`.
Removing someone from `users` cuts off their chat access and their preview at once.

## Images and files

The chat adds images (JPEG, PNG, WebP, GIF) and PDFs to the media library; pages refer to them by id.
The type is decided from the file's content, never its name; SVG and every other type are refused.

- **Upload links.** For a file on your device, Claude calls `request_upload` and gives you a link
  `{base_url}/upload?t=…`. Open it, pick the file and send it; Claude then calls `check_upload`.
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
see `app/config.example.php`). PHP caps them further: the size limit is the smallest of `max_bytes`, `post_max_size`
and `upload_max_filesize` from `php.ini`, and the pixel limit is lowered to fit `memory_limit` (12 bytes per pixel
above 48 MB). With PHP's default `memory_limit = 128M` that is about 7 megapixels, so a 12-megapixel phone photo is
refused; **use `memory_limit = 256M` or more** (256M allows about 18 megapixels, 384M the full 25). PHP's defaults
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

## Backup and restore

- **Backup.** A publisher asks Claude for a backup (`export_site`), or runs `php app/bin/cms backup` on the server.
  The zip holds `data/` without sign-in keys, sessions, locks, caches and logs, plus `public_html/media/` while it is
  at most `export_max_media_bytes` (default 200 MB; above that, copy `public_html/media/` by FTP). The chat link works
  once, for 15 minutes, and only in the browser where the publisher who asked is signed in. Backups are kept in
  `data/exports/` for 24 hours (the three newest). Without PHP's `zip` extension, copy `data/` and `public_html/media/` by FTP instead.
- **Restore with a shell.** `php app/bin/cms restore backup.zip` (add `--replace` on an installed site; it overwrites
  its content) checks every file in the zip first, restores it and renders the live release again.
- **Restore by FTP.** Unzip the backup on your computer, upload its `data/` contents into the site's `data/` folder and
  its `media/` contents into `public_html/media/`, then ask Claude to `rerender` (or run `php app/bin/cms render`).
