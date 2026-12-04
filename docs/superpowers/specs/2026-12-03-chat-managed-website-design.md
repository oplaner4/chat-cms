# Chat-managed website template (PHP edition): design

Date: 2026-12-03
Status: approved 2026-12-03
Prototype: this repository (`befc718`, `be157f2`), throwaway

> **The implementation must not be based on, copied from, or modelled on the prototype** (decided by the user). The prototype was written as fast as possible to demonstrate the idea, with no regard for code quality, structure, security or hosting compatibility, and parts of it are known to be wrong (for example its `media/.htaccess` breaks on PHP-FPM hosts, it has no authentication, and its writes can collide). It proves only that the concept works. This document is the sole source for what to build; the implementation starts from a clean repository and its code structure, naming and internals are designed fresh.

## 1. Intent

A public GitHub template that anyone can fork to run a website whose **content is managed only from an AI chat** (claude.ai, Claude Desktop, Claude Code, any MCP client), through an MCP server that is part of the template.

Why: editing content through a chat ("add this photo to the About page", "rewrite the hero", "publish") should be the whole editing experience. There is no admin UI to build, learn, or maintain. Layout and design are a separate concern, owned by developers in code.

Audience: technical people who are comfortable with FTP/SSH, editing a PHP config file, and running a PHP command. English only.

## 2. Goals, non-goals, anti-goals

### Goals
- Runs on **plain PHP webhosting** with nothing else: no Node, no S3, no database, no long-running processes.
- Two deployed parts on that host: the **website** (static HTML) and the **MCP server** (PHP endpoints).
- Content edits happen as **draft → preview → publish**, with **rollback** of a whole release.
- **Sign-in through an external provider** (GitHub or any OIDC), with an allow-list and two roles: **editor** and **publisher**.
- Images and files can be added from the chat safely.
- Generic: a forker defines their own content types, blocks and templates without touching the MCP server or publishing code.
- No provider lock-in: nothing depends on GitHub, Cloudflare, or any specific host, except the sign-in provider the forker chooses.

### Non-goals (v1)
- Editing layout, design, CSS or templates from the chat.
- An admin UI for humans.
- **Collections** (blog posts, news, team members with list pages, pagination, RSS). Not in v1, but v1 must be built so they can be added later (see §12).
- Multiple languages.
- Storing content in Git.
- Non-technical setup (install wizards, one-click installers).
- Sites larger than a few hundred pages.

### Anti-goals (failure even if it "works")
- The agent can break the live site's layout or inject scripts/markup into it.
- An uploaded file can execute on the server.
- A careless prompt publishes or rolls back without someone with the publisher role.
- Content can be lost: an edit silently overwrites another edit, or history is not recoverable.
- Anyone who knows the URL can edit, or see draft pages. (Exception accepted by the user: uploaded media files are public by direct link before they are published; see §11.)

## 3. Constraints

- **Host:** shared PHP hosting. Apache or LiteSpeed with `.htaccess`, `mod_rewrite` and `mod_headers`. PHP ≥ 8.3 with `json`, `fileinfo`, `gd`, `mbstring`, `openssl` (see §18). PHP may run as mod_php, PHP-FPM or LiteSpeed SAPI; `.htaccess` files must be valid under all three. Typical limits: 30–60 s per request, 128–256 MB memory, 8–64 MB request body.
- **Optional extensions, each gating one feature** (reported by the health check and `describe_site`): `curl` (required for `import_media_from_url` and for the upstream sign-in calls; without it sign-in falls back to `allow_url_fopen` and the import tool is disabled), `zip` (`export_site`), `exif` (photo orientation, §11).
- **Canonical base URL** is set in `config.php` (`base_url`). It is the OAuth issuer and the base for every generated link (upload links, preview, sitemap, redirects). Nothing is derived from the request's `Host` header; requests for any other host get 421.
- **Only HTTP access** to the running server at runtime. The agent cannot copy files onto the host; files arrive only through the upload endpoint or import-from-URL.
- **Deployment of the template code** is by FTP/SFTP/rsync/git pull, done by the forker. Content never goes through that path.
- **FTP-only hosting must be fully supported** (decided by the user). SSH is common and a CLI is offered for it, but every operation (setup, checks, re-render, backup, clean-up) must also work with only FTP access plus the chat. No cron is assumed.
- **MCP clients:** must work with Streamable HTTP clients that use OAuth 2.1 with dynamic client registration (claude.ai custom connectors, Claude Desktop, Claude Code).
- **Dependencies:** pure-PHP Composer packages are allowed and **preferred over hand-written code for protocol, security and parsing work** (§13). Composer never runs on the host: the release is a plain folder that already contains `vendor/`, uploaded like the rest of the code. No package may need a PHP extension beyond those listed above, a long-running process, or a database.

## 4. Approaches considered

**Where content lives**
| Approach | Why not / why |
|---|---|
| Content as files in Git, commits trigger CI builds | Rejected by the user: content must not be in Git. |
| Existing headless CMS (Payload, Directus, Sanity…) with its MCP server | Needs a CMS server + database or a SaaS vendor; does not run on plain PHP hosting. |
| JSON in S3-compatible bucket, Node build, deploy hooks | First prototype. Needs S3 and a Node build environment; most PHP hosts offer neither. |
| **JSON files on the PHP host, rendered by PHP** | **Chosen.** Runs anywhere PHP runs. Second prototype proved it. |

**Hosting shape**
| Approach | Why not / why |
|---|---|
| Webhost serves static files only; MCP + Astro build elsewhere, deployed via FTP | Keeps Astro, but needs one extra Node host. |
| **Everything on the PHP host** | **Chosen** by the user: must run on any cheap PHP hosting with nothing else. |

**Sign-in**
| Approach | Why not / why |
|---|---|
| Built-in OAuth with local passwords | Stores passwords; user preferred an external provider. |
| Static secret token | No per-user identity, easy to leak, no meaningful audit. |
| External IdP as the authorization server (3a) | Requires an IdP with dynamic client registration; rules out GitHub/Google login and forces forkers to run Keycloak or similar. |
| **PHP app is the OAuth server for chat clients, delegating login to GitHub/OIDC (3b)** | **Chosen** by the user. Works with every MCP client and any provider; no passwords stored. |

## 5. Architecture

```
Chat client ──MCP (Streamable HTTP, OAuth bearer)──▶ /mcp            ┐
            ──OAuth (DCR, authorize, token)────────▶ /oauth/*        │ PHP on the
User browser ──login redirect──▶ GitHub / OIDC ──▶ /oauth/callback    │ webhost
User browser ──one-time upload link──────────────▶ /upload           │
Visitors ─────────────────────────────────────────▶ static HTML       ┘
                                                    (releases/current/…)
```

### Layout on the host
```
<account home>/
├── app/                       code: lib, templates, schema, config (NOT web-reachable)
│   ├── config.php             secrets, providers, allow-list (forker edits)
│   ├── schema.php             content types and blocks (forker edits)
│   ├── templates/             Twig templates per page type and block (forker edits)
│   ├── src/                   template code (forker normally doesn't edit)
│   └── vendor/                bundled Composer packages (built before upload)
├── data/                      content store (NOT web-reachable)
│   ├── entries/<type>/<id>/v<N>.json
│   ├── releases/draft.json, current.json, r_<N>.json
│   ├── auth/                  clients, hashed tokens, sessions, pending logins
│   ├── tickets/               upload tickets
│   ├── audit.log              append-only JSON lines
│   └── locks/
└── public_html/               web root
    ├── .htaccess              fixed: routes to releases/current, denies dotfiles
    ├── index.php              single front controller for /mcp, /oauth/*, /.well-known/*, /upload, /_preview/*
    ├── media/                 uploaded files (.htaccess: no PHP, no listing)
    └── releases/
        ├── current -> r_0042  symlink, swapped atomically
        └── r_0042/…           rendered static HTML
```
If the host forces everything under the web root, `app/` and `data/` get an `.htaccess` with `Require all denied`, and the health check (§15) verifies they return 403.

## 6. Content model

### Kinds and schema
- A forker declares content **types** in `schema.php`. Each type has a **kind**:
  - `page`: many entries, each producing one URL, body made of blocks.
  - `singleton`: exactly one entry (e.g. `settings`: site name, menu, footer; `guidelines`: writing guidance for the agent).
  - `collection`: reserved for later (§12). v1 rejects it with a clear error.
  - `media`: built in, not declared by the forker. One entry per uploaded file (§11).
- Several types of kind `page` are allowed (e.g. `page`, `landing`); each has its own fields, blocks and template.
- Each type has a **`write_role`** (`editor` by default, or `publisher`). The shipped `guidelines` singleton is `publisher`: it is read by every agent as guidance, so an editor must not be able to change it.
- Fields are described in a **JSON-Schema subset**: `object`, `string` (`maxLength`, `pattern`, `format: url|path`), `number`, `boolean`, `array` (`minItems`, `maxItems`), `enum`, `const`, `oneOf` discriminated by `type`, and two special field types:
  - `media` (a media id that must exist),
  - `markdown` (limited Markdown, see §12).
- The same schema is (a) returned to the agent by `describe_site`, (b) used to validate every write, (c) the source of the `type` enum in the generic tools (§9).
- **Blocks** are a `oneOf` list in the page type. Each block type has one template in `templates/blocks/<type>.html.twig`.
- The template ships with: page type with blocks `hero`, `text`, `gallery`, `cta`, `columns` (2–3 text columns); singletons `settings` and `guidelines`.

### Identifiers and URLs
- Entry id: `[a-z0-9-]{1,64}`. Page slug: `""` (home) or `[a-z0-9-]+(/[a-z0-9-]+)*`. Slugs are unique across all entries of all `page`-kind types; the server rejects duplicates and slugs that collide with reserved paths (`mcp`, `oauth`, `upload`, `media`, `releases`, `_preview`, `.well-known`).
- **Redirects** live in the manifest as a map `old path → new path`, so they are versioned with each release and roll back with it. Changing or deleting-then-reusing a slug updates the map inside the same write: add `old → new`; drop any redirect whose source is now a real page; flatten chains (`a → b`, `b → c` becomes `a → c`); never create a redirect to itself. Each release renders the map as 301 rules in the release folder's `.htaccess`.
- Media id: `m_` + 12 hex chars. All ids are validated before being used in any path.

## 7. Storage, history and concurrency

- Every save writes a **new immutable version file** `entries/<type>/<id>/v<N>.json` containing `{ data, meta: { by, at, client, note } }`. Versions are never modified or deleted by normal operations.
- **Manifests** map `type/id → version`:
  - `draft.json`: the shared working draft (one draft for the whole site, shared by all users). It carries a **`revision`** counter, incremented on every change to the draft.
  - `r_<N>.json`: a snapshot per publish, plus `{ id, note, by, at, status, code_hash }`. `status` is `rendering`, `ready` or `failed`; everything else is immutable.
  - `current.json`: the id of the live release. **This file is the source of truth**; the `releases/current` symlink is derived from it and repaired if they disagree (checked by publish, rollback, `rerender` and the health check).
- **Locking:** every write takes an exclusive `flock` on `data/locks/write.lock`. Version numbers and release numbers are allocated inside the lock. Publish, rollback and `rerender` additionally hold `data/locks/publish.lock` for their whole duration, so they never overlap. The health check verifies that `flock` works on the host's filesystem.
- **Optimistic concurrency:** `get_entry` returns the version; `save_entry` and `delete_entry` require `base_version`. If the draft's version differs, the write is rejected with the current version and its author, so the agent re-reads and merges instead of overwriting.
- Deleting a page removes it from the draft manifest only; its versions remain and can be restored.
- **Media files are never physically deleted while any entry version or any release manifest references them** (builder-check call). This keeps every old version and every release restorable. See §11 for `delete_media` and `purge_media`.

## 8. Draft, preview, publish, rollback

- **Edit:** editors and publishers change the draft only.
- **Preview:** `preview` renders the draft into `data/preview/` (not web-reachable), always with the current templates and schema. It is served at `/_preview/…` by the front controller, **only to signed-in users** (browser session from the same upstream login). The renderer rewrites internal links to the `/_preview/` prefix, adds a visible "Preview" bar and `noindex`. `preview` and `get_draft_changes` return the draft's `revision`.
- **Publish** (publisher only) takes `note` and **`draft_revision`**. If the draft's revision differs (someone saved after the publisher reviewed), publish refuses and returns what changed since, with authors. Otherwise, holding the publish lock throughout:
  1. inside the write lock, snapshot `draft.json` to `r_<N>.json` with `status: rendering`;
  2. render all pages into `public_html/releases/r_<N>/` (plus `404.html`, `sitemap.xml`, `robots.txt`, redirects);
  3. validate the render: every internal link and media reference resolves, otherwise mark the release `failed` and delete the folder;
  4. mark the release `ready`, write `current.json`;
  5. atomically swap the `releases/current` symlink (`symlink` to temp name + `rename`), append to the audit log.
  If any step fails, the previous release stays live. A release left in `rendering` for more than 10 minutes (request killed by the host's time limit) is marked `failed` and its folder removed by clean-up; `failed` releases are listed by `list_releases` but cannot be rolled back to.
- **Rollback** (publisher only): point `current` at an older release. Rollback also resets the shared draft to that release, so:
  - if the draft has unpublished changes, the first call **refuses** and returns those changes with their authors; the publisher must repeat the call with `discard_draft: true` after confirming with the user (discarded changes stay recoverable from version history);
  - if the release's rendered folder still exists, the switch is instant and serves exactly what was live then;
  - if the folder was pruned, the release is re-rendered from its manifest with **today's templates and schema**. If any of its entries no longer validates against the current schema, rollback is refused and lists the invalid entries.
- **Retention:** keep the rendered folders of the last 20 releases (configurable); manifests and entry versions are kept forever.
- **Re-render after code changes is never automatic** (decided by the user). FTP uploads are not atomic, so rendering on detection could put half-updated templates live. Instead:
  - each release records the `code_hash` (hash of `schema.php` and `templates/`) it was rendered with;
  - when the current hash differs from the live release's, `describe_site`, `publish` results and `site_health` say so: "Templates or schema changed since the live release was rendered; a publisher can call `rerender`";
  - `rerender` (publisher only) renders the live release's content with the current code as a **new release** `r_<N>` with note "Re-render after code change", so the switch is atomic and can be rolled back. If that content fails the current schema, nothing changes and the failing entries are listed;
  - a normal `publish` also uses the current code, so a design update goes live with the next publish or with `rerender`, whichever comes first.
- **Symlink fallback:** if the host forbids symlinks, `current` becomes a rewrite line in a generated `public_html/releases/.htaccess`, written to a temp file and renamed into place. Detected by the health check.

## 9. MCP server

- **Transport:** Streamable HTTP at `/mcp`, handled one request at a time by PHP (no long-running process, no server-initiated streams). Only tools are exposed. Protocol handling (handshake, version negotiation, sessions if the protocol library uses them, with session files under `data/`) comes from the MCP library (§13), not from hand-written JSON-RPC.
- **Server instructions** (in `initialize`): how the site works (blocks, draft → preview → publish), to call `describe_site` first, to follow `guidelines`, and to ask the user before `publish`, `rollback`, `delete_*`.
- **Errors:** validation and conflict errors are returned as tool results with `isError: true` and a message the agent can act on (field paths, current version). No stack traces.

### Tools
| Tool | Role | Notes |
|---|---|---|
| `describe_site` | editor | Schema, block types, page tree, limits, disabled features, code-change notice (§8). Returns `guidelines` as clearly labelled site content, not as server instructions. |
| `list_entries` | editor | Draft entries, version, changed-vs-live flag, last author. |
| `get_entry` | editor | Draft version by default; `version` param for history. |
| `save_entry` | editor* | Create/replace a whole entry; requires `base_version` for existing entries. |
| `patch_entry` | editor* | Change part of an entry without re-sending it: a list of operations (`set` a field by path, `insert_block` at index, `replace_block`, `remove_block`, `move_block`). Requires `base_version`; the result is validated as a whole and saved as a new version. Preferred for small edits. |
| `delete_entry` | editor | Removes from draft; `destructiveHint`. |
| `entry_history` / `restore_entry_version` | editor | Restore copies an old version into the draft as a new version. |
| `request_upload` / `check_upload` | editor | §11. |
| `import_media_from_url` | editor | §11. |
| `list_media` / `get_media` / `update_media` | editor | Alt text and caption are editable; `get_media` lists where it's used. |
| `delete_media` | editor | Hides the file from the library. Refuses if the draft uses it. The file stays on disk (§7). |
| `purge_media` | **publisher** | Physically deletes a file (e.g. legal takedown). Lists the releases and versions that will break and requires `confirm: true`; `destructiveHint`. |
| `get_draft_changes` | editor | Diff draft vs live, with authors, and the draft `revision`. |
| `preview` | editor | Renders the draft; returns the preview URL and the draft `revision`. |
| `publish` | **publisher** | Requires `note` and `draft_revision` (§8); `destructiveHint`. |
| `list_releases` / `diff_releases` | editor | |
| `rollback` | **publisher** | `destructiveHint`. |
| `get_audit_log` | publisher | Recent entries, filterable by user/type. |
| `export_site` | publisher | Creates a backup zip and a one-time download link (§15). |
| `rerender` | publisher | Re-renders the live content with the current code as a new release (§8). |
| `site_health` | publisher | The health checks from §15, plus entries failing the current schema. |

\* `save_entry`, `patch_entry`, `delete_entry` and `restore_entry_version` also require the type's `write_role` (§6).

**Tools are generic** (builder-check call): entry tools take a `type` argument, and `type` is an `enum` of the types declared in `schema.php`. `data` is a loosely typed object in the tool's input schema; the full per-type schema is delivered by `describe_site`, and the server validates and returns field-level errors. Nothing in the server is hard-coded to `page`, so new types and kinds need no new tools.

## 10. Authentication and authorization (approach 3b)

The PHP app is an **OAuth 2.1 authorization server** for MCP clients and an **OAuth/OIDC client** of an upstream provider.

### Endpoints
- `/.well-known/oauth-protected-resource` (RFC 9728): points to this server as the authorization server.
- `/.well-known/oauth-authorization-server` (RFC 8414).
- `/oauth/register`: dynamic client registration (RFC 7591). Open registration; redirect URIs must be `https://` or loopback `http://127.0.0.1|localhost`. Registering a client grants nothing; a user must still sign in. Registration is rate-limited per IP, the total number of stored clients is capped (default 500), and clients that never completed a sign-in are deleted after 24 h, so registration cannot fill the disk.
- `/oauth/authorize`: requires PKCE `S256` and the `resource` parameter (RFC 8707) equal to this server's MCP URL; validates client and exact redirect URI, stores a pending request, redirects to the upstream provider with its own `state` and PKCE.
- `/oauth/callback`: completes upstream login, maps the identity to an allow-list entry. Not allowed → error page, nothing issued. Allowed → **consent page**, then on approval issues an authorization code (single use, 60 s) and redirects back to the client.
- **Consent page (required).** Because clients register themselves and the upstream login can complete silently, the app must show its own page before issuing a code: the client's name, its redirect URI's host, the signed-in user and role, and what is being granted ("edit this website's content as alice (publisher)"), with Approve/Deny protected against CSRF and clickjacking (`frame-ancestors 'none'`). Consent is remembered per user + client id, and asked again if the client's redirect URIs change. Without this, a malicious registered client could obtain a token from one click on a link (the confused-deputy problem described in the MCP security guidance for servers that proxy to a third-party login).
- `/oauth/token`: `authorization_code` and `refresh_token` grants. Access tokens: 1 h lifetime, bound to user + client + resource. Their format is the builder's choice (opaque random, or signed JWT as OAuth libraries issue by default), provided that: no token or signing secret is stored in a web-reachable place, tokens at rest are hashed or not stored at all, and **every `/mcp` call checks a server-side record**, so revocation and allow-list changes take effect immediately and a valid signature alone is never enough. Refresh tokens: 30 days, rotated on each use; reuse of a rotated token after a 30 s grace window (for clients that retry) revokes the whole chain.
- **Before planning, the builder must check the then-current MCP authorization spec.** Newer revisions are understood to prefer Client ID Metadata Documents over dynamic registration; if so, support both (fetching a client's metadata URL uses the same SSRF-safe fetch as §11). Dynamic registration stays required for existing clients.
- `/oauth/revoke`.
- `/mcp` returns `401` with `WWW-Authenticate: Bearer resource_metadata=…` when the token is missing or invalid.

### Upstream providers (config)
- `github`: GitHub OAuth app (client id/secret in config). Identity = numeric GitHub user id (logins can be renamed); login shown for display.
- `oidc`: any OpenID Connect provider via discovery URL. Identity = `iss` + `sub`. Optional `email_verified` requirement.
- One provider per site is enough for v1; supporting several at once is the builder's call.

### Allow-list and roles
```php
'users' => [
  ['provider' => 'github', 'id' => 1234567, 'name' => 'alice', 'role' => 'publisher'],
  ['provider' => 'github', 'id' => 7654321, 'name' => 'bob',   'role' => 'editor'],
],
```
- `editor`: everything except the publisher-only tools in §9 (`publish`, `rollback`, `purge_media`, `get_audit_log`, `export_site`, `rerender`, `site_health`).
- `publisher`: everything.
- Role is checked on every tool call against the current config, so removing a user or changing a role takes effect immediately, including for existing tokens.

### Browser sessions
Preview pages and the upload page use the same upstream login, with an HttpOnly, Secure, SameSite=Lax session cookie (8 h). Upload links additionally work via their ticket (§11) so the user isn't forced through login on another device; the ticket is bound to the user who requested it.

## 11. Media and uploads

### Getting files in
- `request_upload(alt, purpose)` → one-time link `/upload?t=<ticket>`: 128-bit random ticket, bound to the requesting user, expires in 15 min, single use. The page accepts one file via raw POST.
- `import_media_from_url(url, alt)`: `https` only (and `http` if enabled in config); resolves the host, **refuses private, loopback and link-local addresses** (SSRF), and then **connects to exactly the address it checked** (pinned with `CURLOPT_RESOLVE`), so a second DNS answer cannot redirect the request inwards. Max 3 redirects, each resolved, checked and pinned the same way; 15 s timeout; aborts above the size limit. This needs `curl`; without it the tool is disabled and `describe_site` says so.
- Agents with a shell may POST to the same upload link; no other path exists.

### Processing (every file, every path)
1. Size limit (default 10 MB, capped by the host's `post_max_size`; reported in `describe_site`).
2. Type from content (`finfo`), allow-list: JPEG, PNG, WebP, GIF, PDF. **SVG is not allowed.**
3. **Pixel limit before decoding:** dimensions are read from the header (`getimagesize`); images above a configurable limit (default 25 megapixels, lowered automatically when `memory_limit` is small) are rejected with a message asking for a smaller image. Decoding a large photo in GD needs roughly 4–5 bytes per pixel and would otherwise exhaust memory.
4. Images are **re-encoded with GD** at original size and as variants (e.g. 800 and 1600 px wide, WebP when GD supports it). This drops EXIF/GPS and any embedded payload. **The EXIF orientation is applied to the pixels first**, otherwise phone photos come out rotated; this needs the `exif` extension, and without it the health check warns and the upload result tells the agent the orientation could not be checked. Transparency is preserved for PNG/WebP. Animated GIFs are stored as-is but checked as valid GIF.
5. PDFs are stored as-is and served with `Content-Disposition: attachment`.
6. Stored as `public_html/media/<id>/<variant>.<ext>`; the extension comes from the detected type, never from the client.
7. Record created as a `media` entry in the draft: `{ file, variants, mime, width, height, bytes, sha256, alt, caption }`. Same sha256 → returns the existing media id.

### Serving and lifecycle
- `media/.htaccess` must work under mod_php, PHP-FPM and LiteSpeed. `php_flag` is only valid under mod_php and causes a 500 error elsewhere, so it goes inside `<IfModule mod_php.c>`. The protection that applies everywhere: remove all script handlers (`SetHandler default-handler`, `RemoveHandler`/`RemoveType` for PHP extensions), deny any file whose name matches a script extension, `Options -Indexes -ExecCGI`. Headers via `mod_headers`: `X-Content-Type-Options: nosniff`, long cache lifetime, `Content-Disposition: attachment` for PDFs. The health check uploads nothing but requests a probe path to confirm the folder answers 200/404 and not 500.
- **Uploads are public by direct link immediately**, before the page using them is published (accepted by the user). The link contains a random id and is not listed anywhere, but it can be shared. The README states this plainly; sites handling embargoed material should not upload it before it may be public.
- **Clean-up:** only media that **no entry version and no release manifest has ever referenced** is deleted, 7 days after upload (abandoned uploads). Everything else stays until `purge_media`.
- Alt text is required for images; the agent is told it can write it from what it sees.

## 12. Rendering and extension points

- Rendering uses **Twig** (decided by the user): `templates/layout.html.twig`, `templates/page.html.twig`, `templates/blocks/<type>.html.twig`. **Auto-escaping stays on** and is the main defence against content injecting markup; templates receive validated data only. The shipped templates never use `|raw` except on the output of the Markdown filter below, and the health check warns when a forker's template uses `|raw` on anything else. Twig's compiled-template cache lives under `data/`. Templates get helper functions for media (`<img>` with variants, sizes and alt), internal links and the menu.
- **Markdown** is converted by a Markdown library (§13) configured for untrusted input: raw HTML escaped, unsafe links blocked, nesting depth limited, images disabled (images are blocks, not Markdown). Supported for authors: paragraphs, `##`/`###` headings, bold, italic, links, bullet and numbered lists. Link targets allowed: `https:`, `http:`, `mailto:`, `tel:`, site-relative paths; anything else (e.g. `javascript:`) is rendered as plain text. Exposed to templates as a `markdown` filter.
- Every content-provided `href` (menu, CTA) goes through the same link check.
- Each type registers **routes**: `type → list of (path, render function)`. v1 has `page` (one route per entry) and fixed routes (`404.html`, `sitemap.xml`, `robots.txt`).
- **Designed for collections later** (must hold in v1):
  1. manifests and entries keyed generically as `type/id`;
  2. `kind` on every type, with `collection` reserved;
  3. MCP tools generic over `type` (§9), with nothing hard-coded to a particular type;
  4. routes registered per type, so collections can add `/blog/`, `/blog/page/N/`, `/blog/<slug>/`, `rss.xml` without changing publish code.
- Live site security headers (via `.htaccess`): `Content-Security-Policy` allowing self + configured origins, `X-Content-Type-Options`, `Referrer-Policy`, `X-Frame-Options`.

## 13. Libraries

Policy (§3): use a maintained pure-PHP library where one fits, bundle it in `vendor/`, hand-write only what no library covers. The exact packages and versions are chosen in the implementation plan after checking each one's PHP requirement, size, licence and maintenance. Candidates:

| Part | Candidate | Status |
|---|---|---|
| MCP protocol and transport | Official MCP PHP SDK (`modelcontextprotocol/php-sdk`) | Docs checked 2026-12-03: runs per request under Apache/PHP-FPM, file session store, bearer-token middleware with a pluggable validator, protected-resource metadata, host-check middleware. It is a resource server only: it does not issue tokens, register clients or proxy logins. |
| Markdown | `league/commonmark` | Docs checked 2026-12-03: `html_input: escape`, `allow_unsafe_links: false`, `max_nesting_level`. |
| Templates | Twig | Decided by the user. |
| Token issuing (code flow, PKCE, refresh) | `league/oauth2-server` | Not checked. Recommended by the MCP SDK docs. Has no client registration or consent page; storage interfaces must be implemented on files. |
| Upstream sign-in | `league/oauth2-client` with a GitHub provider; an OIDC client library | Not checked. |
| Schema validation | `opis/json-schema` or similar | Not checked. The special `media` and `markdown` field types still need custom checks. |
| Image processing | `intervention/image` (GD driver) | Not checked. Must cover re-encoding, variants and EXIF orientation. |

**Custom code regardless of library choice:** dynamic client registration, the consent page, file-based storage for tokens/clients/sessions, the SSRF-safe fetcher, the content store (versions, manifests, locks), publishing and rollback, the upload endpoint, the health check.

## 14. Security summary

| Threat | Control |
|---|---|
| Unauthorized editing | OAuth 3b + allow-list; every `/mcp` call authenticated; role checked per tool. |
| Unauthorized publishing | Publisher role; destructive tool hints; server instructions ask for confirmation; `draft_revision` on publish so nothing unreviewed goes live; no automatic re-render. |
| Editor steering a publisher's agent | `guidelines` writable by publishers only; returned as labelled content, not server instructions. |
| Stolen tokens | Hashed at rest, 1 h access tokens, rotating refresh tokens with reuse detection, revocation, immediate effect of allow-list changes. |
| OAuth abuse | Consent page per client, PKCE S256 required, `resource` binding, exact redirect URI match, single-use 60 s codes, `state` on upstream leg, rate-limited `/oauth/*` endpoints, capped and expiring client registrations. |
| Host header forgery | Canonical `base_url` from config; other hosts rejected. |
| Script/markup injection into the site | Schema validation, escaped templates, restricted Markdown, link scheme allow-list, CSP. |
| Executable uploads | Content-based type allow-list, re-encoding, server-chosen extension, PHP disabled in `media/`, no SVG. |
| SSRF via import | Scheme allow-list, private-address block and pinned connection address on every hop, size/time limits. |
| Resource exhaustion by uploads | Byte limit, pixel limit before decoding, one file per ticket. |
| Backup leaking credentials | `export_site` excludes `data/auth/`; download link bound to the requesting user's session. |
| Path traversal | Strict id/slug patterns before any filesystem use. |
| Lost or overwritten content | Immutable versions, `base_version` checks, file lock, release snapshots, backups. |
| Draft/preview leaks | Preview stored outside web root, served only to signed-in users. |
| Secrets leakage | `config.php` and `data/` outside web root (or denied), the health check verifies; no secrets in error output. |
| Transport | HTTPS required except on localhost; HSTS header. |
| Accountability | Append-only audit log of every write, publish, rollback, sign-in and denied sign-in. |

## 15. Operations

Every operation must work on **FTP-only hosting** (decided by the user). The CLI is an optional convenience for hosts with SSH.

| Operation | FTP-only path (required) | CLI (optional, SSH) |
|---|---|---|
| First setup | Runs on a request only when **both** hold: `config.php` has `'allow_setup' => true`, and `data/` has no `installed` marker and no releases. It creates `data/`, seed content (home, about, settings, guidelines), the first release and the marker. The forker then sets `allow_setup` to `false` (the health check warns while it is still `true`). If `data/` is ever missing or empty while `allow_setup` is `false` (e.g. mid-restore), the app answers 503 "not installed" and never seeds over an existing site. Setup shows only "Installed" or a generic failure message to the visitor; details go to `data/setup.log` and `site_health`. Nothing can be edited until a user from `config.php` signs in. | `cms init` |
| Health check | Publisher tool `site_health`. Checks PHP version, required and optional extensions, `mod_rewrite`/`mod_headers` (security headers actually present on a test response), writable dirs, working `flock`, symlink support, `data/`, `app/` and `config.php` returning 403 over HTTP, `media/` not returning 500, HTTPS, `base_url` matching, `allow_setup` off, upstream provider reachable, symlink matching `current.json`, code hash vs live release, current content valid against the schema. | `cms check` |
| Re-render after code change | Publisher tool `rerender` (never automatic, §8). | `cms render` |
| Backup | Publisher tool `export_site`: zips `data/` **without** `auth/`, `locks/`, `tickets/`, `preview/` and earlier exports, into `data/exports/`, and returns a one-time link (15 min) that also requires the requesting user's browser session. Media is included only while `public_html/media/` is under a configurable size (default 200 MB); above that, the result says media was left out and must be copied by FTP (it is a plain folder). Without the `zip` extension the tool explains that `data/` and `media/` can be copied by FTP instead. | `cms backup` |
| Restore | Manual: upload the backup's `data/` and `media/` over FTP, then call `rerender` (rendered release folders are not part of a backup). | `cms restore <zip>` |
| Clean-up | Runs automatically at most once per hour, at the end of a normal request (after the response is sent where `fastcgi_finish_request` exists): expired tickets, tokens, sessions, pending logins, never-used client registrations, abandoned uploads (§11), stale `rendering` releases, old exports, rendered folders beyond retention. The audit log is rotated yearly (`audit-<year>.log`), never deleted. | `cms gc` |
| Remove a user | Edit `config.php`; effective immediately for all their tokens. | `cms revoke-user <id>` also deletes their tokens. |

- **Template code changes** (forker uploads new `templates/` or `schema.php`) go live with `rerender` or the next publish (§8). Schema changes that make existing content invalid are reported by `site_health`, and fixing that content is done via the chat.
- **Scale:** aimed at up to a few hundred pages. Rendering runs in one request; if a host's time limit is hit, `publish` reports it clearly. Incremental or batched rendering is out of scope for v1.
- **Local development:** Docker Compose simulating a remote host: Apache + PHP, code in the image, content only in volumes, so files can reach the server only over HTTP. A mock OIDC provider container for local sign-in is the builder's call.

## 16. Testing expectations

- Unit tests: schema validator, Markdown/link sanitizer, id/slug validation, manifest and version logic, concurrency conflicts, token lifecycle.
- Integration tests against the Docker host: full OAuth flow with a mock provider including the consent page (and that no code is issued without it), every MCP tool, role and `write_role` enforcement, upload rejection cases (PHP file, SVG, polyglot, oversize bytes, oversize pixels, expired/used ticket), a rotated phone photo, SSRF cases including DNS rebinding, forged `Host` header, publish with a stale `draft_revision`, overlapping publishes, a killed publish, publish/rollback with symlink and fallback modes, setup refusing to seed over existing data.
- The Docker host is run in at least two PHP modes (mod_php and PHP-FPM) to catch `.htaccess` directives that only work in one.
- One end-to-end check with a real MCP client (Claude Code) before release.

## 17. Left to the builder

- Code structure inside `app/src`, naming, test framework.
- Exact template styling of the shipped demo theme.
- Exact token/session storage format and rate-limit numbers.
- Whether to support several upstream providers at once.
- Repository name and license (MIT suggested).

Not left to the builder: the implementation starts in a new repository and does not reuse the prototype's code or structure (see the note at the top).

## 18. Amendments after the pre-planning checks (2026-12-03)

These replace the earlier text where they differ.

1. **PHP floor raised from 8.2 to 8.3.** PHP 8.2 reaches end of life on 2026-12-31, and two candidate libraries (`intervention/image` 4, `laminas/laminas-httphandlerrunner` 2.15) require 8.3. `mbstring` and `openssl` become required extensions (`league/commonmark`, `league/oauth2-server`).
2. **Client registration (§10).** The current MCP authorization spec (revision 2026-07-28) says servers SHOULD support **Client ID Metadata Documents** (CIMD) and MAY support dynamic client registration, which it marks as deprecated. This server supports **both**: it advertises `client_id_metadata_document_supported: true` and a `registration_endpoint`. For a URL-formatted `client_id` it fetches the document with the SSRF-safe fetcher (§11), requires `https` with a path, requires the document's `client_id` to equal the URL exactly, requires `client_id`, `client_name` and `redirect_uris`, validates the request's redirect URI against the document, and caches it per HTTP cache headers (capped at 24 h).
3. **Consent comes before the upstream login, not after (§10).** The MCP security guidance requires a proxy server to obtain consent for each client *before* forwarding to the third-party login. Flow: `/oauth/authorize` validates the request → consent page (client name, full redirect URI, host highlighted, extra warning for localhost-only redirect URIs) → on approval, a `__Host-` prefixed, `Secure`, `HttpOnly`, `SameSite=Lax`, server-side consent record bound to that `client_id` is stored, and only then is the upstream `state` generated and the user redirected to the provider → callback validates `state` (single use, 10 min) → allow-list check → authorization code. After the callback the page that issues the code also shows which user and role were granted.
4. **Authorization responses include `iss`** (RFC 9207), with `authorization_response_iss_parameter_supported: true` in the metadata; `code_challenge_methods_supported: ["S256"]` is advertised.
5. **Protected resource metadata** is served at both `/.well-known/oauth-protected-resource/mcp` and `/.well-known/oauth-protected-resource`.
6. **Scopes.** One scope, `site`, is advertised and required; roles stay server-side (§10), since they must follow `config.php` immediately.
7. **Library choices** (versions as of 2026-12-03, pinned by `composer.lock`): `mcp/sdk` 0.10 (it is pre-1.0, so it is wrapped behind our own tool-registration layer), `league/oauth2-server` 9.5, `league/oauth2-client` 2.10 with `league/oauth2-github` 3.1, `league/commonmark` 2.10, `twig/twig` 3.x, `opis/json-schema` 2.6 (already a dependency of the MCP SDK), `intervention/image` 4.4, `nyholm/psr7` 1.8, `laminas/laminas-httphandlerrunner` 2.15. **No separate OIDC library:** OIDC sign-in uses the provider's discovery document, the code flow through `league/oauth2-client`'s generic provider, and the `userinfo` endpoint for `sub`.
8. **Access tokens are signed JWTs** as issued by `league/oauth2-server`, and every `/mcp` call additionally checks the server-side token record and the current allow-list, as §10 requires. The key pair is generated at first setup into `data/auth/`.
9. **Default styling (2026-12-04).** The template's stylesheet is built with Tailwind CSS v4 and inlined into every page; see `docs/superpowers/specs/2026-12-04-tailwind-default-styling-design.md`. Editing CSS or templates from the chat stays a non-goal: styling is done on the computer, by FTP upload.
