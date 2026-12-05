# Configuration

[chat-cms](../README.md) › Configuration

`app/config.php` returns an array. `app/config.example.php` lists every key with its default. Every key except
`base_url` is optional.

| Key | Default | Meaning |
|---|---|---|
| `base_url` | (required) | Public origin of the site: `https://host` with no path and no trailing slash. Only `http://localhost[:port]` may be plain http. Dynamic routes answer 421 for any other `Host`. |
| `allow_setup` | `false` | Allows the setup at `/setup`. Only works while nothing is installed. Turn it off again after installing. |
| `retention` | `20` | How many rendered release folders to keep. Older ones are removed by the clean-up. The release history in `data/` is kept. |
| `users` | `[]` | The allow-list: `['provider' => 'github'\|'oidc', 'id' => …, 'name' => …, 'role' => 'editor'\|'publisher']`. Editors edit the draft. Publishers also publish, roll back, purge media, back up and check the site. |
| `signin` | none | How people sign in: `github`, `oidc` or `dev` (see [Sign-in](#sign-in)). Without it, only `dev_tokens` reach the chat, and the sign-in, preview and backup download routes do not exist. |
| `signin.require_verified_email` | `true` | OIDC only: refuse sign-ins whose e-mail is not verified. |
| `dev_tokens` | `[]` | Development only, honoured only with `CHATCMS_DEV_AUTH=1`: static bearer tokens of 32+ characters mapped to a user. |
| `media.max_bytes` | `10000000` | Largest upload. PHP's `post_max_size` and `upload_max_filesize` cap it further. |
| `media.max_pixels` | `25000000` | Largest image in pixels. PHP's `memory_limit` caps it further. |
| `media.variant_widths` | `[800, 1600]` | Widths of the resized copies for `srcset`: 1 to 4 distinct values, 100–4000. |
| `media.allow_http_import` | `false` | Lets `import_media_from_url` use plain `http://` addresses. |
| `csp_origins` | `[]` | Extra `https://host[:port]` origins the live pages may load images, styles and other resources from (added to the Content-Security-Policy); never scripts: those come only from the site itself. |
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
