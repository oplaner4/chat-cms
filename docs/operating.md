# Operating

[chat-cms](../README.md) › Operating

## Operations

Every operation works with FTP and the chat alone. The `php app/bin/cms …` commands do the same for those who have a
shell (`php app/bin/cms help` lists them; see [Reference](reference.md#the-php-appbincms-commands)).

| Task | From the chat (publisher) | By FTP / shell |
|---|---|---|
| First setup | — | `allow_setup` → `/setup` → Install → `allow_setup` off; or `cms init` |
| Health check | `site_health` | `cms check` (the local checks only) |
| Re-render after a code or template change | `rerender` | `cms render` |
| Backup | `export_site` | `cms backup`, or copy `data/` and `public_html/media/` by FTP |
| Restore | — | upload by FTP, then `rerender`; or `cms restore` |
| Clean-up | automatic | `cms gc` |
| Remove a user | `remove_user` (admin; people added from the chat) | edit `users` in `app/config.php`; `cms revoke-user provider:id` |
| Status | `describe_site`, `list_releases` | `cms status` |

### Health check

`site_health` returns a list of checks, each `ok`, `warn` or `fail` with a message. It checks the PHP version,
extensions and `memory_limit`, writable folders and file locks, the live release, the sign-in setup, whether
`allow_setup` or dev sign-in are still on, and whether the code or schema changed since the last render. It also
requests the site over HTTP: whether the site is reachable, the live page and its security headers, that `app/`,
`data/` and `releases/` are not served, the media folder, the `Authorization` header and the sign-in provider.
The `users` check reports whether the list of people (`data/users.json`) is readable, whether `config.php` has an
admin, and anyone listed in both places.
`cms check` runs only the local checks (there is no HTTP request from a shell).

The `live_page` check fails when the home page is not served from the live release with its own headers. This
happens on hosts that do not apply the rewrite rules in `.htaccess`. See [Known limitations](reference.md#known-limitations).

### People list unreadable

If `data/users.json` becomes unreadable (damaged by a bad edit or copy), people listed in `config.php` keep working.
People added from the chat get errors until the file is repaired: 401 on the chat connector and a failed token
refresh. Nothing is revoked, so they work again as soon as the file is readable. `site_health` reports the file as
unreadable (the `users` check fails, `cms check` too). Repair it, or restore it from a backup.

### Backup

A publisher asks the agent for a backup (`export_site`) or runs `php app/bin/cms backup` on the server. The zip holds
`data/` without sign-in keys, sessions, locks, caches and the `data/logs/` folder. The audit log
(`data/audit-YYYY.log`: user ids, actions and refused sign-ins, no secrets or IP addresses) and `data/setup.log` are
included. It also holds `public_html/media/` (as `media/`) and the listed downloads of `data/files/` (as `files/`)
while together they are at most `export_max_media_bytes` (default 200 MB). Above that, copy `public_html/media/` and
`data/files/` by FTP. The download link works once, for 15 minutes, and only in a browser where the
publisher who asked is signed in to the site. Exports are kept in `data/exports/` for 24 hours, at most the three
newest. Without PHP's `zip` extension, copy `data/` (with `data/files/`) and `public_html/media/` by FTP instead.

### Restore by FTP

Unzip the backup on your computer. Upload its `data/` contents into the site's `data/` folder, its `media/`
contents into `public_html/media/` and its `files/` contents (the listed downloads) into `data/files/`. Then ask the agent to `rerender` (or run `php app/bin/cms render`).

When the site's history differs from the backup's (for example after a re-install), first delete the
`public_html/releases/r_*` folders. **Replace** `data/entries/` and `data/releases/` rather than merging into them:
delete the old folders, then upload the backup's.

### Restore with a shell

`php app/bin/cms restore backup.zip` checks every file in the zip first, restores it and renders the live release
again. On an installed site add `--replace`, which overwrites the site's content.

- **The list of people is kept.** If the site already has `data/users.json` (the people added from the chat), the
  restore keeps it and ignores the backup's copy, so nobody removed since the backup gets back in. The backup's copy
  is used only on a site that has none, such as a fresh server. The command prints which of the two happened. Sign-in
  tokens and sessions are not in backups either. With a restore by FTP, the file is replaced if you upload the
  backup's `users.json`; leave it out to keep the current list.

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

People added from the chat are removed by an admin with `remove_user`. People listed in `users` in `app/config.php`
are removed there.

Take them out of `users` in `app/config.php`. That cuts off their chat and preview access at once, unless they
also have a linked entry on the chat list: then they keep their chat role, possibly admin. If `list_users` shows
them with `also_in_chat`, also remove them with `remove_user`, or they keep their chat role. With a shell,
`php app/bin/cms revoke-user provider:id` (for example `github:1234567`) also ends their tokens and browser sessions
early; it warns when that id is still on the chat list.

### Upgrading an existing site

How to upgrade depends on how you got the site.

- **Zip:** upload the new `app/` and `public_html/` files (`public_html/index.php`, `public_html/.htaccess` and
  `public_html/media/.htaccess`). First keep a copy of `app/config.php`, and of `app/schema.php`, `app/templates/` and
  `app/styles/` if you customized this site before (a design of your own now lives in a fork, see
  [Fork path](getting-started.md#fork-path)), and put them back afterwards. Then run `rerender` once.
- **Fork:** merge upstream into your fork, build the zip with `scripts/release` and upload it as for a new site, or
  deploy with `scripts/deploy`. Then run `rerender` once. In a conflict, the files that belong to your site keep your
  side: `app/schema.php`, `app/seed.php`, `app/templates/`, `app/styles/`, `app/islands/`. If
  your fork changed `app/src/Install/SeedContent.php` in an earlier version (the seed now lives in `app/seed.php`),
  move your entries into `app/seed.php` and accept the deletion of `SeedContent.php`; otherwise your starter content
  silently becomes the demo.
- **With SSH:** see [Upgrade with rsync](#upgrade-with-rsync) below. It removes files the new version no longer has,
  which an FTP upload can't do. A fork can do all of it with one command, from your computer or from GitHub Actions:
  [Deploy from a fork](#deploy-from-a-fork).

After upgrading to the version with people management from the chat:

- Existing GitHub sites show GitHub's consent screen once more, because sign-in now asks for the `user:email`
  permission.
- Every existing site gets a "No admin in config.php" health warning until an admin is added to `users` in
  `app/config.php`.

Releases rendered by older code keep broken redirects on Apache until they are re-rendered, and `site_health`'s
`live_page` check fails until then, because only the re-rendered release carries the Content-Security-Policy. The
first static page requested after the new `public_html/.htaccess` is uploaded may answer 404 once: that request
writes the `releases/.live` marker the new rules look for, and the next one is served. The `releases/.htaccess`
pointer (used on hosts without symlinks) is brought up to date by the next request to PHP.

### Upgrade with rsync

With SSH access to the host, `rsync` makes the upgrade tidier than FTP:

- **Removed files go away.** FTP overwrites but never deletes, so files a new version dropped (old classes in
  `app/vendor/`, for example) stay on the server. `--delete` removes them from `app/`.
- **A shorter half-updated window.** `--delay-updates` puts every changed file in place at the end of the
  transfer, instead of one by one while the upload runs. It is not a true atomic switch, but the site runs a mix of
  old and new files for a moment instead of for the whole upload.

Start from a folder that holds exactly what the site should run: the unzipped new release with your customized
`app/schema.php`, `app/templates/` and `app/styles/` copied in (fork: the folder from `scripts/release --dir`).
`--delete` makes the server's `app/` match that folder, so a customization that is only on the server is lost.
`app/config.php` is excluded: it stays as it is on the server.

Run from that folder (`user@host` and the paths are your account's; the paths here are relative to the SSH home
folder, the layout from [Getting started](getting-started.md#deploy-on-ftp-only-hosting)):

```sh
# 1. Preview: lists what would change and what would be deleted, changes nothing.
rsync -rlt --delete --exclude /config.php --dry-run --itemize-changes ./app/ user@host:app/

# 2. Upgrade app/ (with --delete) and the web root files (never with --delete).
rsync -rlt --delete --delay-updates --exclude /config.php ./app/ user@host:app/
rsync -rlt --delay-updates ./public_html/ user@host:public_html/

# 3. Re-render the live release with the new code.
ssh user@host 'php app/bin/cms render'
```

- **Never use `--delete` on `public_html/`.** It holds `releases/` (the live site) and `media/` (every upload),
  which exist only on the server: deleting them takes the site and its images down. `data/` is never synced.
- **`app/` inside the web root** (hosts without a folder above it): sync `./app/` to `user@host:public_html/app/`
  as above, add `--exclude /app/` to the `public_html/` command, and run `php public_html/app/bin/cms render`.
- **`-rlt`, not `-a`:** it copies the files and their times but not your computer's permissions or owner, so the
  files get the host's defaults, which its PHP can read.
- Trailing slashes matter: `./app/` → `user@host:app/` syncs the folder's contents into `app/`.

### Deploy from a fork

`scripts/deploy` does the rsync upgrade above in one command, for the committed state of your fork. It builds the
release folder (`scripts/release --dir`: with your local PHP 8.3+ and Composer, otherwise in Docker), shows what will change and what will be deleted, asks,
syncs `app/` and the web root, re-renders the live release (`cms render`) and checks the site. The same script runs in
GitHub Actions (`.github/workflows/deploy.yml`). It needs SSH; FTP-only hosts keep the steps above. Scripts are not in
the release zip: this is for forks.

It never touches `app/config.php`, `data/`, or the web root's `releases/` and `media/`. Before it syncs, it checks the
folders on the server: `DEPLOY_APP` must be a chat-cms `app/` (not your home folder), and the web root and `data/`
must exist and not be inside it, so a mistyped setting stops the deploy instead of deleting files. It doesn't install a new
site: on a site that isn't installed yet it syncs the files and prints the install steps instead of rendering.

**Settings.** Copy `deploy.env.example` to `deploy.env` (gitignored) and fill it in. A variable already set in the
environment wins.

| Setting | Default | Meaning |
|---|---|---|
| `DEPLOY_TARGET` | (required) | `user@host` of the server |
| `DEPLOY_PORT` | ssh's default | SSH port |
| `DEPLOY_APP` | `app` | `app/` on the server, relative to the folder an SSH session starts in (normally your home folder) or absolute |
| `DEPLOY_PUBLIC` | `public_html` | the web root on the server, same rules |
| `DEPLOY_DATA` | next to `app/` | `data/`, only when it isn't next to `app/` |
| `DEPLOY_PHP` | `php` | the PHP 8.3+ command on the server; many hosts' plain `php` on the command line is older than the site's (e.g. `php8.3`) |
| `DEPLOY_URL` | (none) | the site's `https://` address; when set, the deploy checks that it answers 200 |

**Once, on your computer:**

1. `rsync` 3 or newer and `ssh`. On Windows, Git Bash has ssh but not rsync: add it (e.g. from MSYS2), or use WSL.
   On macOS, the built-in rsync is too old: `brew install rsync`.
2. A key pair (`ssh-keygen -t ed25519`) whose public key is in the hosting account's authorized SSH keys. A key with
   a passphrase goes into `ssh-agent`, or every connection asks.
3. The server's host key in `~/.ssh/known_hosts`: connect once with `ssh user@host exit` and accept it only after
   checking the fingerprint against the one your host publishes.
4. `scripts/deploy --dry-run` shows what a deploy would change and changes nothing: the first test of the settings.

Then `scripts/deploy` deploys after you answer `y`. `--yes` skips the question.

After the sync, `cms check` runs on the server and its result is shown. A FAIL there is only a warning: it tests the
command-line PHP as the SSH user, which may differ from the PHP serving the site. Ask the agent for `site_health` to
check the site itself. The deploy fails when the render fails (the previous release then stays live) or when
`DEPLOY_URL` doesn't answer 200.

**From GitHub Actions.** In the fork's Settings → Environments, create **`Production`** with:

- the variables of the table above (at least `DEPLOY_TARGET`);
- the secret `DEPLOY_SSH_KEY`: the private key of a pair made only for the deploy (no passphrase), whose public key
  is in the hosting account. Not your personal key;
- `DEPLOY_KNOWN_HOSTS`: the server's line(s) from your `~/.ssh/known_hosts` (`ssh-keygen -F host`), after you
  checked the fingerprint. It is public, so it may be a variable or a secret. The workflow never accepts an unknown
  host key.

Then Actions → **Deploy** → **Run workflow**. To deploy every push to `main`, uncomment the `push` trigger at the top
of `.github/workflows/deploy.yml`. Without `DEPLOY_TARGET` the workflow ends green without deploying, so it does
nothing until it is set up. One deploy runs at a time.

### Releases folder

`public_html/releases/` holds the rendered releases. Only the live one is served, through the rewrite rules. Direct
`/releases/…` URLs answer 404 on purpose, because an old release would keep unpublished pages reachable. The
retained releases exist for `rollback`.
