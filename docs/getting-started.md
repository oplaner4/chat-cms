# Getting started

[chat-cms](../README.md) › Getting started

There are two ways to get a site, and both are supported:

- **Zip:** to try chat-cms, or to run it with the stock look. Download the release and upload it by FTP; no Git and
  no Docker. All content comes through the chat.
- **Fork:** for your own look and structure. Fork or clone the repository, change the schema, templates and styles in
  Git, build with Docker and make your own zips. See [Fork path](#fork-path).

Both end in the same place: files on FTP-only hosting. The steps below start with the zip; the fork path comes after
them.

## Requirements

- **PHP 8.3** or newer with the extensions `json`, `mbstring`, `openssl`, `curl`, `gd` and `fileinfo`.
- **Optional extensions:** `zip` for backups (`export_site`; without it, copy `data/` and `public_html/media/` by
  FTP), `exif` to turn photos the right way up. `site_health` reports what is missing.
- **These PHP functions allowed** (not listed in the host's `disable_functions`): `flock`, `getenv`, `chmod`, `umask`,
  `tempnam`, `curl_exec`, and `dns_get_record` or at least `gethostbynamel`. The ones hosts usually disable (`exec`,
  `shell_exec`, `proc_open`, `link`, `symlink` and the like) are not needed. `site_health` and `cms check` report a
  disabled one.
- **Apache or LiteSpeed that reads `.htaccess` files**, with `mod_rewrite` and `mod_headers`. PHP can run as mod_php
  or as PHP-FPM.
- **`memory_limit`:** chat-cms raises it while it processes an image (to about 350M for 25 megapixels). Where the host
  does not allow that, set `memory_limit = 384M` yourself: with 128M, photos above about 7 megapixels are refused.
  `site_health` reports which applies. See [Images and files](media.md).
- An `https://` address for the site. Sign-in from hosted clients such as claude.ai needs it.

## Deploy on FTP-only hosting

You need only the FTP access your hosting account comes with (use its login; prefer FTPS or SFTP when the host offers
them, because plain FTP sends your password and `config.php` unencrypted) and a browser. A shell (SSH) is not needed;
if you have one, the `php app/bin/cms` commands below are an alternative to the browser steps.

1. **Get the release zip.** Download `chat-cms-<version>.zip` from the project's releases, or build it yourself with
   `scripts/release` (needs Docker; see [Build your own release zip](customizing.md#build-your-own-release-zip)).
   The zip holds `app/`, `public_html/`, `README.md`, `LICENSE` and the guide in `docs/`. It has no `data/` and no
   `config.php`.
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
   [Configuration](configuration.md#configuration) and [Sign-in](configuration.md#sign-in). To change it later, edit your local copy and upload it again (or edit the server
   file in your FTP client). The release zip never contains `config.php`, so upgrading never overwrites it.
4. **Install.** Set `'allow_setup' => true` in `app/config.php` (and upload it), open `{base_url}/setup` and press
   **Install**. It seeds a demo site and publishes the first release. Then **set `allow_setup` back to `false`** and
   upload `config.php` again. `site_health` warns while it is still on. Until the site is installed, every page
   answers 503 "not installed". If the setup fails, the page says so without details. The reason is in
   `data/setup.log`.
5. **Connect your AI client** (see [Connect an AI client](configuration.md#connect-an-ai-client)) and ask it to check the site (`site_health`).

With a shell on the server, `php app/bin/cms init` installs without `allow_setup`.

## Fork path

1. **Fork or clone** the repository. Your fork holds the same `app/` and `public_html/` as the zip, plus the tests
   and scripts.
2. **Customize** in Git: edit `app/schema.php`, the templates and the styles, and preview them locally in Docker. See
   [Customizing](customizing.md) and its [recipes](recipes.md). `app/seed.php` holds the starter content
   a new install gets. AI agents that build the site follow the `chat-cms-site-builder` skill in `.agents/skills`.
   Keep your `app/config.php` out of Git (it holds secrets).
3. **Build your own zip** with `scripts/release`, from the committed HEAD. See
   [Build your own release zip](customizing.md#build-your-own-release-zip).
4. **Deploy the same way:** follow [Deploy on FTP-only hosting](#deploy-on-ftp-only-hosting) above with your zip, then
   [Configuration](configuration.md) and [Operating](operating.md). To take in a new chat-cms release, see
   [Upgrading an existing site](operating.md#upgrading-an-existing-site).
