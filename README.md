# chat-cms

A small website whose content is managed only from an AI chat. You connect an AI agent to your site over MCP and ask
it to write pages, add images, preview and publish. Any MCP client that supports remote servers with OAuth sign-in
works; it is developed with Claude and tested with Claude Code. There is no admin panel. Visitors get plain static
HTML files that the web server serves directly.

It runs on ordinary PHP hosting with FTP access only: no database, no shell, no cron and no Node. Content and history
are files in `data/`. Each publish renders a new release folder, and the site switches to it in one step, so a
rollback is just as quick.

## Requirements

- **PHP 8.3** or newer with the extensions `json`, `mbstring`, `openssl`, `curl`, `gd` and `fileinfo`.
- **Optional extensions:** `zip` for backups (`export_site`; without it, copy `data/` and `public_html/media/` by
  FTP), `exif` to turn photos the right way up. `site_health` reports what is missing.
- **Apache or LiteSpeed that reads `.htaccess` files**, with `mod_rewrite` and `mod_headers`. PHP can run as mod_php
  or as PHP-FPM.
- **`memory_limit = 256M`** or more is recommended. With 128M, photos above about 7 megapixels are refused. See
  "Images and files".
- An `https://` address for the site. Sign-in from hosted clients such as claude.ai needs it.

## Deploy on FTP-only hosting

You need only the FTP access your hosting account comes with (use its login; prefer FTPS or SFTP when the host offers
them, because plain FTP sends your password and `config.php` unencrypted) and a browser. A shell (SSH) is not needed;
if you have one, the `php app/bin/cms` commands below are an alternative to the browser steps.

1. **Get the release zip.** Download `chat-cms-<version>.zip` from the project's releases, or build it yourself with
   `scripts/release` (needs Docker; see "Development"). The zip holds `app/`, `public_html/`, `README.md` and `LICENSE`.
   It has no `data/` and no `config.php`.
2. **Upload.** Most hosts give you a home folder with the web root inside it (often called `public_html/`, `www/` or
   `htdocs/`):

   ```text
   home/
     app/          ← the zip's app/ folder
     data/         ← created by the setup (or create it empty yourself); must be writable by PHP
     public_html/  ← the contents of the zip's public_html/ (index.php, .htaccess, media/.htaccess)
   ```

   Upload the zip's `app/` folder next to the web root and the **contents** of its `public_html/` into the web root.
   Do not miss `.htaccess` and `media/.htaccess`: many FTP clients hide dotfiles by default. `data/` always sits next
   to `app/`. PHP must be able to write to `data/` and to the web root (it creates `releases/` and `media/`
   there).

   **When everything must sit under the web root** (hosts without a folder above it), put `app/` inside the web root:

   ```text
   public_html/
     index.php, .htaccess, media/
     app/     ← denied to visitors by app/.htaccess (shipped)
     data/    ← denied to visitors by data/.htaccess (written by the setup)
   ```

   `index.php` looks for `app/` next to the web root first, then inside it. `site_health` checks that `app/` and
   `data/` answer 403 or 404.
3. **Configure.** PHP reads `app/config.php` on the server. The simplest way: before uploading, copy
   `app/config.example.php` to `app/config.php` in the unzipped folder on your computer and edit it there, then upload
   it with `app/`. At least set `base_url`, add yourself to `users` as `publisher`, and add a `signin` section. See
   "Configuration" and "Sign-in". To change it later, edit your local copy and upload it again (or edit the server
   file in your FTP client). The release zip never contains `config.php`, so upgrading never overwrites it.
4. **Install.** Set `'allow_setup' => true` in `app/config.php` (and upload it), open `{base_url}/setup` and press
   **Install**. It seeds a demo site and publishes the first release. Then **set `allow_setup` back to `false`** and
   upload `config.php` again. `site_health` warns while it is still on. Until the site is installed, every page
   answers 503 "not installed". If the setup fails, the page says so without details. The reason is in
   `data/setup.log`.
5. **Connect your AI client** (see "Connect an AI client") and ask it to check the site (`site_health`).

With a shell on the server, `php app/bin/cms init` installs without `allow_setup`.

## Configuration

`app/config.php` returns an array. `app/config.example.php` lists every key with its default. Every key except
`base_url` is optional.

| Key | Default | Meaning |
|---|---|---|
| `base_url` | (required) | Public origin of the site: `https://host` with no path and no trailing slash. Only `http://localhost[:port]` may be plain http. Dynamic routes answer 421 for any other `Host`. |
| `allow_setup` | `false` | Allows the setup at `/setup`. Only works while nothing is installed. Turn it off again after installing. |
| `retention` | `20` | How many rendered release folders to keep. Older ones are removed by the clean-up. The release history in `data/` is kept. |
| `users` | `[]` | The allow-list: `['provider' => 'github'\|'oidc', 'id' => …, 'name' => …, 'role' => 'editor'\|'publisher']`. Editors edit the draft. Publishers also publish, roll back, purge media, back up and check the site. |
| `signin` | none | How people sign in: `github`, `oidc` or `dev` (see "Sign-in"). Without it, only `dev_tokens` reach the chat, and the sign-in, preview and backup download routes do not exist. |
| `signin.require_verified_email` | `true` | OIDC only: refuse sign-ins whose e-mail is not verified. |
| `dev_tokens` | `[]` | Development only, honoured only with `CHATCMS_DEV_AUTH=1`: static bearer tokens of 32+ characters mapped to a user. |
| `media.max_bytes` | `10000000` | Largest upload. PHP's `post_max_size` and `upload_max_filesize` cap it further. |
| `media.max_pixels` | `25000000` | Largest image in pixels. PHP's `memory_limit` caps it further. |
| `media.variant_widths` | `[800, 1600]` | Widths of the resized copies for `srcset`: 1 to 4 distinct values, 100–4000. |
| `media.allow_http_import` | `false` | Lets `import_media_from_url` use plain `http://` addresses. |
| `csp_origins` | `[]` | Extra `https://host[:port]` origins the live pages may load images, styles and other resources from (added to the Content-Security-Policy). |
| `trusted_proxies` | `[]` | IPs or CIDR ranges of your reverse proxies. Their `X-Forwarded-For` is used for the client IP in rate limits. |
| `export_max_media_bytes` | `200000000` | A backup includes `public_html/media/` only while it is at most this size. |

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

### Local testing without an outside account

With `'signin' => ['provider' => 'dev']` and the environment variable `CHATCMS_DEV_AUTH=1` (set for the
`web` service in `compose.yaml`), the login page is a local list of the people in `users`: pick one.
Never use the dev provider on a public server; without `CHATCMS_DEV_AUTH=1` it refuses to work.

## Connect an AI client

The MCP address of your site is `{base_url}/mcp` (Streamable HTTP). The server is standard MCP with standard OAuth
2.1 sign-in, so it is not tied to one vendor: any client that can add a remote MCP server with OAuth works. The
client registers itself (Client ID Metadata Documents or dynamic client registration), you approve it on this site's
consent page and sign in, and your role comes from `users`. In other clients, add a remote (HTTP) MCP server with the
URL `{base_url}/mcp` as their documentation describes.

Claude, the client it is developed with:

- **claude.ai:** Settings → Connectors → Add custom connector, URL `{base_url}/mcp`.
- **Claude Desktop:** Settings → Connectors → Add custom connector, the same URL.
- **Claude Code:**
  ```bash
  claude mcp add --transport http website https://example.com/mcp
  ```
  Then run `/mcp` in Claude Code and choose the server to sign in in the browser.

Then ask the agent to describe the site. It starts with `describe_site`, which explains the content model, your role,
the media limits and the house rules (the `guidelines` entry).

## Content and templates

The content model is `app/schema.php`: entry types (pages, singletons such as `settings` and `guidelines`), their
fields, and the blocks a page is built from (`hero`, `text`, `gallery`, `cta`, `columns`). Field types: `string`,
`markdown`, `media`, `number`, `integer`, `boolean`, `object` and `array`, with limits such as `maxLength`.
The agent reads the schema through `describe_site` and must keep to it, because every save is validated against it.

Templates are Twig files in `app/templates/`: `layout.html.twig`, one template per page type (`page.html.twig`),
one per block in `blocks/`, and `404.html.twig`. Twig escapes output by default. Keep it that way.

To customise, edit `schema.php` and the templates on your computer, upload them by FTP, and then ask the agent
to **`rerender`**. That builds a new release from the same content with the new templates and makes it live.
`site_health` reports when the code has changed since the live release was rendered, and when content no longer
fits a changed schema.

The live site is a draft-and-release system. Saves go to the draft, `preview` renders the draft at
`{base_url}/_preview/` (for signed-in users), and `publish` makes it the live release. Each entry keeps its version
history (`entry_history`, `restore_entry_version`), and `rollback` makes an earlier release live again.

## Styling

The default styles are written with Tailwind CSS v4. The source is `app/styles/site.css`: tokens in `@theme`,
`@plugin "@tailwindcss/typography"`, and `@source "../templates"`, so the classes in your Twig templates decide
what is built. The result is `app/templates/site.css` (first line `/*! chat-cms-styles <hash> */`), which
`{{ inline_css('site.css') }}` in `layout.html.twig` inlines into every page. Markdown uses the typography
defaults (`prose dark:prose-invert`) with colours mapped to the tokens; dark mode follows `prefers-color-scheme`.

```bash
scripts/css               # build app/templates/site.css
scripts/css --watch       # rebuild while you edit; writes no fingerprint
scripts/css --fingerprint # print the hash of the built stylesheet
```

`scripts/css` uses Docker when it is available, unless `TAILWINDCSS=/path/to/tailwindcss` is set: then that executable is
used and Docker is skipped. Without Docker it uses a host `tailwindcss` executable. Either way its version must match
`app/styles/tailwind.lock`. After pulling a change to `app/styles/tailwind.lock`, run `docker compose build dev`
(the dev image holds the pinned Tailwind). Run `scripts/css` (without `--watch`) before you commit or upload, and
upload `app/styles/` and `app/templates/` together (the server's check fingerprints both). `cms check` reports
`styles_built`, and `scripts/test` (`ShippedStylesTest`) and `scripts/release` fail on a stale stylesheet.

To drop Tailwind, delete `app/styles/site.css` and write plain CSS; the check then reports "not used" and
`ShippedStylesTest` skips itself. Also remove the Tailwind-specific assertions in
`tests/Integration/ShippedThemeTest.php` (`chat-cms-styles` and `.prose` in
`test_layout_has_no_external_requests_or_scripts`, and the `prefers-color-scheme` one if your CSS has none).
Agents that style templates should use the `tailwind-design-system` skill in `.agents/skills`
(linked from `.claude/skills`).

## Images and files

The chat adds images (JPEG, PNG, WebP, GIF) and PDFs to the media library; pages refer to them by id.
The type is decided from the file's content, never its name; SVG and every other type are refused.

- **Upload links.** For a file on your device, the agent calls `request_upload` and gives you a link
  `{base_url}/upload?t=…`. Open it, pick the file and send it; the agent then calls `check_upload`.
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

## Operations

Every operation works with FTP and the chat alone. The `php app/bin/cms …` commands do the same for those who have a
shell (`php app/bin/cms help` lists them).

| Task | From the chat (publisher) | By FTP / shell |
|---|---|---|
| First setup | — | `allow_setup` → `/setup` → Install → `allow_setup` off; or `cms init` |
| Health check | `site_health` | `cms check` (the local checks only) |
| Re-render after a code or template change | `rerender` | `cms render` |
| Backup | `export_site` | `cms backup`, or copy `data/` and `public_html/media/` by FTP |
| Restore | — | upload by FTP, then `rerender`; or `cms restore` |
| Clean-up | automatic | `cms gc` |
| Remove a user | — | edit `users` in `app/config.php`; `cms revoke-user provider:id` |
| Status | `describe_site`, `list_releases` | `cms status` |

### Health check

`site_health` returns a list of checks, each `ok`, `warn` or `fail` with a message. It checks the PHP version,
extensions and `memory_limit`, writable folders and file locks, the live release, the sign-in setup, whether
`allow_setup` or dev sign-in are still on, and whether the code or schema changed since the last render. It also
requests the site over HTTP: whether the site is reachable, the live page and its security headers, that `app/`,
`data/` and `releases/` are not served, the media folder, the `Authorization` header and the sign-in provider.
`cms check` runs only the local checks (there is no HTTP request from a shell).

The `live_page` check fails when the home page is not served from the live release with its own headers. This
happens on hosts that do not apply the rewrite rules in `.htaccess`. See "Known limitations".

### Backup

A publisher asks the agent for a backup (`export_site`) or runs `php app/bin/cms backup` on the server. The zip holds
`data/` without sign-in keys, sessions, locks, caches and the `data/logs/` folder. The audit log
(`data/audit-YYYY.log`: user ids, actions and refused sign-ins, no secrets or IP addresses) and `data/setup.log` are
included. It also holds `public_html/media/` while that is at most `export_max_media_bytes` (default 200 MB). Above
that, copy `public_html/media/` by FTP. The download link works once, for 15 minutes, and only in a browser where the
publisher who asked is signed in to the site. Exports are kept in `data/exports/` for 24 hours, at most the three
newest. Without PHP's `zip` extension, copy `data/` and `public_html/media/` by FTP instead.

### Restore by FTP

Unzip the backup on your computer. Upload its `data/` contents into the site's `data/` folder and its `media/`
contents into `public_html/media/`. Then ask the agent to `rerender` (or run `php app/bin/cms render`).

When the site's history differs from the backup's (for example after a re-install), first delete the
`public_html/releases/r_*` folders. **Replace** `data/entries/` and `data/releases/` rather than merging into them:
delete the old folders, then upload the backup's.

### Restore with a shell

`php app/bin/cms restore backup.zip` checks every file in the zip first, restores it and renders the live release
again. On an installed site add `--replace`, which overwrites the site's content.

- The site is offline from the restore until the re-render succeeds. If the render fails, the command says so. Fix
  the cause and run `php app/bin/cms render`.
- If moving the old data back fails after a failed restore, the old data stays in `data/restore-old.tmp.<hex>/`.
  The error says so. Deal with it (move back what you need), then delete that folder by hand.
- Media files are written before the data is swapped and are not rolled back when the swap fails. Only extra files
  can remain in `public_html/media/`.

### Clean-up

Clean-up runs by itself at most once an hour, at the end of a normal request. It removes expired sign-in records,
release folders beyond `retention`, uploads that no page has ever used after 7 days, and exports older than 24
hours. No cron
is needed. Failures go to `data/logs/cleanup.log`. `php app/bin/cms gc` runs it now.

### Remove a user

Take them out of `users` in `app/config.php`. That cuts off their chat and preview access at once. With a shell,
`php app/bin/cms revoke-user provider:id` (for example `github:1234567`) also ends their tokens and browser sessions
early.

### Upgrading an existing site

Upload the new `app/` (keep your `app/config.php`, `schema.php` and templates, or merge your changes in), and the new
`public_html/index.php`, `public_html/.htaccess` and `public_html/media/.htaccess`. Then run `rerender` once.
Releases rendered by older code keep broken redirects on Apache until they are re-rendered, and `site_health`'s
`live_page` check fails until then, because only the re-rendered release carries the Content-Security-Policy. The
first static page requested after the new `public_html/.htaccess` is uploaded may answer 404 once: that request
writes the `releases/.live` marker the new rules look for, and the next one is served. The `releases/.htaccess`
pointer (used on hosts without symlinks) is brought up to date by the next request to PHP.

### Releases folder

`public_html/releases/` holds the rendered releases. Only the live one is served, through the rewrite rules. Direct
`/releases/…` URLs answer 404 on purpose, because an old release would keep unpublished pages reachable. The
retained releases exist for `rollback`.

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
- **Your own files in the web root are not served.** Only the live release, `public_html/media/` and certificate
  challenge files in `public_html/.well-known/acme-challenge/` and `.well-known/pki-validation/` are. Other files
  uploaded there (for example a search-console verification file) answer 404.

## Development

Everything runs in Docker. You need neither PHP nor Node on your computer.

```bash
scripts/test              # the test suite (PHPUnit in the dev container)
scripts/test-http         # the .htaccess set and the end-to-end chat flow on real Apache (mod_php and PHP-FPM)
scripts/css               # build the stylesheet (see Styling; after a tailwind.lock change: docker compose build dev)
scripts/lint              # complexity check (phpcs.xml): fails at cyclomatic complexity 20, warns from 15
scripts/release [version] # dist/chat-cms-<version>.zip from the committed HEAD
```

Pushing a tag `v*` (e.g. `git tag -a v1.2.0 -m v1.2.0 && git push origin v1.2.0`) runs `.github/workflows/release.yml`:
lint, both test suites, then a GitHub release with the zip and `SHA256SUMS`. A tag with a hyphen (`v1.2.0-rc.1`)
becomes a pre-release.

`scripts/test-http` starts its own throw-away hosts on ports 18080 and 18081 (`CHATCMS_HTTP_PORT_PHP`,
`CHATCMS_HTTP_PORT_FPM`) with a copy of the site. It never touches your `data/`, `app/config.php` or the `web`
container. Its end-to-end test signs in with the dev provider, on those throw-away hosts only.

A local site, with Claude Code as the client (any MCP client works the same way):

```bash
cp app/config.example.php app/config.php
# edit app/config.php: 'base_url' => 'http://localhost:8080', yourself in 'users' as publisher,
# and 'signin' => ['provider' => 'dev']
docker compose run --rm dev composer install
docker compose up -d web
docker compose run --rm dev php app/bin/cms init
claude mcp add --transport http website http://localhost:8080/mcp
```

Then run `/mcp` in Claude Code, sign in (the dev provider lists the people in `users`), and ask Claude to describe the
site. The `web` service sets `CHATCMS_DEV_AUTH=1`. Instead of signing in, you can add a `dev_tokens` entry and pass
`--header "Authorization: Bearer <token>"` to `claude mcp add`.

## License

MIT, see `LICENSE`.
