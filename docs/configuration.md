# Configuration

[chat-cms](../README.md) › Configuration

`app/config.php` returns an array. `app/config.example.php` lists every key with its default. Every key except
`base_url` is optional.

| Key | Default | Meaning |
|---|---|---|
| `base_url` | (required) | Public origin of the site: `https://host` with no path and no trailing slash. Only `http://localhost[:port]` may be plain http. Dynamic routes answer 421 for any other `Host`. |
| `allow_setup` | `false` | Allows the setup at `/setup`. Only works while nothing is installed. Turn it off again after installing. |
| `retention` | `20` | How many rendered release folders to keep. Older ones are removed by the clean-up. The release history in `data/` is kept. |
| `timezone` | none | The site's time zone, such as `'Europe/Prague'` (a [PHP time zone name](https://www.php.net/manual/en/timezones.php)): dates in templates and the start of a day for `daily_rerender`. Without it, the host's PHP default is used. |
| `daily_rerender` | `false` | Renders the live site again once a day, so lists by date stay current; see [Daily re-render](operating.md#daily-re-render). |
| `users` | `[]` | The allow-list: `['provider' => 'github'\|'oidc', 'id' => …, 'name' => …, 'role' => 'editor'\|'publisher'\|'admin']`. Editors edit the draft. Publishers also publish, roll back, purge media, back up and check the site. Admins do all that and also manage people from the chat (see [Managing people from the chat](#managing-people-from-the-chat)). People added from the chat are not listed here. |
| `signin` | none | How people sign in: `github`, `oidc` or `dev` (see [Sign-in](#sign-in)). Without it, only `dev_tokens` reach the chat, and the sign-in, preview and backup download routes do not exist. |
| `signin.require_verified_email` | `true` | OIDC only: refuse sign-ins whose e-mail is not verified. |
| `signin.trusted_email_domains` | `[]` | List of lower-case domains (`['example.com']`). An e-mail at one of them (exact match, no subdomains) is trusted when someone added from the chat signs in for the first time. A security setting, see [Managing people from the chat](#managing-people-from-the-chat). |
| `dev_tokens` | `[]` | Development only, honoured only with `CHATCMS_DEV_AUTH=1`: static bearer tokens of 32+ characters mapped to a user. |
| `media.max_bytes` | `10000000` | Largest file, for every file type. PHP's `post_max_size` and `upload_max_filesize` cap it further. |
| `media.max_pixels` | `25000000` | Largest image in pixels. `memory_limit` is raised to fit it while an image is processed; where the host refuses, `memory_limit` caps it. |
| `media.variant_widths` | `[800, 1600]` | Widths of the resized copies for `srcset`: 1 to 4 distinct values, 100–4000. |
| `media.allow_http_import` | `false` | Lets `import_media_from_url` use plain `http://` addresses. |
| `media.types` | `['jpeg', 'png', 'webp', 'gif', 'pdf']` | The file types the media library accepts, by name. The names you can use are listed in [Images and files](media.md). |
| `media.download_extensions` | `[]` | File name extensions the library accepts without checking the content, such as `['ifc', 'dwg']`: lowercase letters and digits, up to 10. Not a `media.types` name, and never one a web server runs (`php`, `phtml`, `htaccess`, …). |
| `media.storage` | none | Keeps the media in an S3 bucket instead of on the disk; see [Media in an S3 bucket](#media-in-an-s3-bucket). |
| `csp_origins` | `[]` | Extra `https://host[:port]` origins the live pages may load images, styles and other resources from (added to the Content-Security-Policy); never scripts: those come only from the site itself. |
| `trusted_proxies` | `[]` | IPs or CIDR ranges of your reverse proxies. Their `X-Forwarded-For` is used for the client IP in rate limits. |
| `export_max_media_bytes` | `200000000` | A backup includes `public_html/media/` and the listed downloads in `data/files/` (the zip's `media/` and `files/`) only while together they are at most this size; above it, copy both folders by FTP. |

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
   'users' => [['provider' => 'github', 'id' => 1234567, 'name' => 'alice', 'role' => 'admin']],
   ```

GitHub sign-in asks for the `user:email` permission so the site can read your verified e-mail addresses (only
needed to link people added from the chat). If GitHub does not grant it, signing in still works.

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

Register it as a confidential client (one with a client secret, for a server-side web application, not a
single-page or mobile app). The discovery URL must name a single issuer: multi-tenant endpoints whose discovery
document names a placeholder issuer do not work, since the ID token never matches it.

Sign-ins with an unverified e-mail are refused unless `'require_verified_email' => false`. The site takes
`email_verified` from the userinfo answer or from the ID token; the ID token's flag counts only for the address in
that same token. With Microsoft Entra, the optional claim `xms_edov` (the e-mail domain is verified) in the ID token
counts too; see [Managing people from the chat](#managing-people-from-the-chat).

To find your `sub`, sign in once while the site has no admin yet: the "Access denied" page shows the line to add to
`users` to make your account the admin. Once an admin exists (in `config.php`, or linked from the chat), the page no
longer shows it; the account of every refused sign-in is still in `data/audit-YYYY.log`, as `uid` in its
`signin.denied` line.

If a sign-in does not complete, the page shows only a generic message; the cause (the provider's error answer, an
issuer mismatch, a discovery document that cannot be read) goes to `data/logs/auth-errors.log`.

### Local testing without an outside account

With `'signin' => ['provider' => 'dev']` and the environment variable `CHATCMS_DEV_AUTH=1` (set for the
`web` service in `compose.yaml`), the login page is a local list of the people in `users`: pick one.
Never use the dev provider on a public server; without `CHATCMS_DEV_AUTH=1` it refuses to work.

## Managing people from the chat

`users` in `app/config.php` can stay as small as one line. Put yourself in it as `admin`, and add everyone else from
the chat; nobody needs to edit a PHP file for that.

1. Add yourself to `users` with `'role' => 'admin'` (see [Sign-in](#sign-in)). Config admins can never be locked
   out from the chat: people from `config.php` are shown by `list_users` but only changed in the file.
2. Sign in to the chat and ask the agent to add a person: it uses `add_user` with an e-mail address and a role
   (`editor`, `publisher` or `admin`). The other tools are `list_users`, `set_user_role` and `remove_user`; see
   [Reference](reference.md#people-tools-admin-only). Only admins can use them.
3. **No e-mail is sent, and the site needs no mail server.** The tool returns a short message with the connector URL
   `{base_url}/mcp` and the address to sign in with. Pass it on yourself, in any channel.
4. The person adds the connector and signs in. They are listed as pending until then; on their first sign-in the
   site links them, and from then on they are known by their account id, not their e-mail.

**When is a person linked?** Only when the e-mail the sign-in provider reports is trusted:

- the provider confirmed it is verified (`email_verified` for OpenID Connect; for GitHub the primary address
  with its verified flag, which needs the `user:email` permission the sign-in asks for; GitHub links only the
  primary verified address of the account, so the invited address must be that one), or
- its domain is in `signin.trusted_email_domains`. The match is exact: `example.com` does not cover
  `mail.example.com`.

This holds whatever `require_verified_email` says. An address the provider does not vouch for never links, and
neither does the dev sign-in (it reports no e-mail, so `add_user` refuses with it).

```php
'signin' => [
    'provider' => 'oidc',
    // …
    'trusted_email_domains' => ['example.com'],
],
```

`trusted_email_domains` is a security setting. List only domains whose mailboxes your organisation manages, and only
with a sign-in app restricted to your organisation (Entra: single-tenant). Otherwise someone outside it who can
register an address at that domain could take over an invitation. Microsoft Entra reports no verified flag unless the
ID token carries the `xms_edov` optional claim; use `trusted_email_domains`, or add `email` and `xms_edov` to the ID
token in the app registration.

**Roles and limits.**

- Admins can appoint other admins. Chat-appointed admins can be removed again by other admins; config admins cannot
  be removed or changed from the chat.
- You cannot change your own role or remove yourself from the chat; ask another admin.
- The last admin cannot be removed or demoted. If `config.php` has no admin, `site_health` warns about it.
- A role change applies to the person's next request. Removing someone ends their tokens and browser sessions
  at once.
- Someone listed in both places keeps the role from `config.php`; `site_health` warns about it, and `remove_user`
  clears only the chat entry. Taking them out of `config.php` does not cut their access while the chat entry
  remains: they keep their chat role, possibly admin. `list_users` marks them `also_in_chat`; remove them with
  `remove_user` too.
- Every change goes into the audit log (`user.added`, `user.role_changed`, `user.removed`, `user.linked`).

The list of chat-added people is `data/users.json`. It is in backups, and a restore keeps the file the site already
has; see [Operating](operating.md#restore-with-a-shell).

## Media in an S3 bucket

`media.storage` keeps uploaded images and files in an S3 bucket. Without it the media stay on the disk. How it works
is in [Storing media in an S3 bucket](media.md#storing-media-in-an-s3-bucket); this is the list of keys.

```php
'media' => [
    'storage' => [
        'driver' => 's3',
        'endpoint' => 'https://s3.example.com',
        'region' => 'us-east-1',
        'bucket' => 'my-site-media',
        'access_key' => getenv('CHATCMS_S3_ACCESS_KEY'),
        'secret_key' => getenv('CHATCMS_S3_SECRET_KEY'),
    ],
],
```

| Key | Default | Meaning |
|---|---|---|
| `driver` | `'s3'` | `'s3'` serves and stores the media in the bucket. `'local'` means configured, not switched: the media stay on the disk while the other keys are checked and `cms media push` can copy to the bucket (see [Moving the media to a bucket](operating.md#moving-the-media-to-a-bucket)). |
| `access` | `'server'` | `'server'`: only the web server reaches the bucket. `'direct'`: browsers and agents send files straight into the bucket and pages link to it; needs `public_url`. See [Direct access](media.md#direct-access). `'direct'` takes effect only with driver `s3`. |
| `private_bucket` | none | Only with `access` `'direct'`: a second bucket (3 to 63 characters, as `bucket`, and different from it) that holds `incoming/` and the listed downloads, for services where the public bucket cannot keep part of itself private. It must exist and stay private. |
| `endpoint` | (required) | `https://host[:port]` with no path, query or user. Plain `http://` only for `localhost` and `127.0.0.1`. |
| `region` | (required) | Lower-case letters, digits and hyphens, for example `us-east-1`; `auto` for services that ask for it. |
| `bucket` | (required) | 3 to 63 characters of `a-z`, `0-9`, dot and hyphen, starting and ending with a letter or digit. It must exist; chat-cms does not create it. |
| `access_key`, `secret_key` | (required) | The keys of an account that may list, read, write and delete in the bucket. Read them with `getenv(…)` from the environment instead of writing them into the file, and keep `app/config.php` out of version control. |
| `public_url` | none | `https://host[:port][/path]` of a CDN in front of the site, in lower case, with no trailing slash, query or fragment. Its host must differ from `base_url`'s. Only used with driver `s3`. With `access` `'server'` it is optional and is a CDN in front of the site; pages link `<public_url>/media/…` and the CDN's origin is the site. With `'direct'` it is required and is the bucket's own public address including the prefix; pages link `<public_url>/media/…` and the bucket answers. |
| `prefix` | `''` | Empty, or one or more `segment/` parts of `a-z`, `0-9` and hyphen, such as `sites/blog/`, put before every key so a bucket can be shared. |
| `path_style` | `false` | `true` for services that want the bucket in the path (`endpoint/bucket/key`) rather than in the host name; RustFS does. |

An unknown key, or a value that breaks its rule, stops chat-cms from starting and names the key. When `media.storage` is
set, `site_health` checks the bucket, the `/media/` route and, with a `public_url`, the address itself, and in
`direct` mode the bucket's privacy and CORS rules; see
[Health check](operating.md#health-check). With `access` `'server'`, `max_bytes` stays capped by PHP's upload
settings. With `'direct'` it is capped at 5 GB (`5000000000`, one `PUT`) instead, and a larger value stops chat-cms
from starting, whatever the driver.

## Connect an AI client

The MCP address of your site is `{base_url}/mcp` (Streamable HTTP). The server is standard MCP with standard OAuth
2.1 sign-in, so it is not tied to one vendor: any client that can add a remote MCP server with OAuth works. The
client registers itself (Client ID Metadata Documents or dynamic client registration), you approve it on this site's
consent page and sign in, and your role comes from `users` in `config.php` or from the list of people added from the
chat. In other clients, add a remote (HTTP) MCP server with the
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
