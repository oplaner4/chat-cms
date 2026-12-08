# User management from the chat, with an admin role

Date: 2026-12-08. Status: proposed.

## Intent

Today every person who may use the chat connector is listed in `users` in `app/config.php`, so adding a colleague,
changing a role or removing someone means editing a PHP file on the server. Site owners hand sites to people who
have no server access, and even owners with access should not need it for this. A new **admin** role lets a person
manage who has access, and with which role, from the chat itself.

`config.php` stays the place for what only someone with server access should decide: the sign-in provider (OIDC
settings are there anyway) and the admins who can never be locked out.

## Goals

- A new role `admin` above `publisher`: admin > publisher > editor. Admins can do everything a publisher can, plus
  manage users.
- Admins add people from the chat **by e-mail address** and a role. The person is recognised on their first
  sign-in by the verified e-mail their sign-in provider reports, and from then on by their stable provider id.
- Admins list people (with pending ones marked), change a role, and remove people or cancel pending invitations.
- Changes take effect on the next request; a removed person's tokens and browser sessions end immediately.
- Every change is in the audit log.
- Existing sites keep working without any change to `config.php`.

## Non-goals

- No e-mail is ever sent. The site needs no mail server. The admin tells the person themselves; the tool returns a
  short text with the connector URL to paste into any channel.
- No web admin UI: management happens through MCP tools only (and `config.php`).
- No custom roles or per-content permissions.
- No change to how sign-in providers are configured.

## Anti-goals

- Being locked out: there must always be at least one admin no chat action can remove.
- Someone gaining access by an e-mail address they do not control (unverified e-mail claims).
- A person keeping access after removal because an old token or session is still alive.
- A chat-managed user escalating themselves or others above what an admin granted.

## Approaches considered

- **A. Admins (and any other fixed users) stay in `config.php`; everyone added from the chat lives in
  `data/users.json`.** No lockout possible, no migration, existing sites unchanged; the sign-in provider is set in
  `config.php` anyway, so the owner edits it once at install. Two places to look, but the chat lists both.
  **Chosen.**
- **B. Everyone moves to `data/`, the first admin is created at setup or by a CLI command.** One list, but recovery
  after a mistake needs a shell, existing installs need a migration, and the OIDC provider would have to be
  configured during setup too. Rejected.
- **C. Chat tools rewrite `config.php`.** Rejected: it is PHP code, often deployed from git; writing it from a web
  request is fragile and unsafe.

For identifying new people: **by e-mail, linked on first sign-in** was chosen over exact provider ids (an OIDC `sub`
is opaque and unknown to the admin) and over offering both.

## Design

### Roles

- `Role` gets `Admin = 'admin'`. `allows()` becomes a rank comparison: editor 1, publisher 2, admin 3.
- Every place that compares roles for equality instead of using `allows()` is changed to `allows()`. Known one:
  `ExportController` (`$actor->role !== Role::Publisher`). Admins pass every publisher check.
- `Config::users()` accepts `admin` and its error message names all three roles.

### Two sources of people

- **Config users** (`config.php` `users`): unchanged format, any role, including `admin`. Read-only from the chat.
- **Managed users** (`data/users.json`): written only by the new tools, under the existing `WriteLock`, with
  `JsonFile::writeAtomic`. Roles allowed there: `editor`, `publisher`, `admin` (an admin may appoint other admins;
  those can be removed again from the chat, unlike config admins).

`data/users.json` shape:

```json
{
  "users": [
    {"email": "jana@example.com", "role": "editor", "name": null,
     "provider": null, "uid": null,
     "added_by": "oidc:…", "added_at": "2026-12-08T10:00:00Z", "linked_at": null}
  ]
}
```

- A **pending** entry has `provider`/`uid` null. A **linked** entry has them set; `name` is filled from the sign-in.
- E-mails are stored trimmed and lower-cased, unique across the file.
- `users.json` is part of the site's data and goes into backups (already covered by the `.json` rule in
  `SiteExporter::dataNameAllowed()`). **On restore, an existing `users.json` is kept**; the backup's copy is used
  only when the site has none (a fresh server). Restoring an old backup must not let people back in who were removed
  after it was made (tokens and sessions in `data/auth/` are not in backups either). `cms restore` says which of the
  two happened.

### Resolving a person (`ActorResolver`)

On each request, in this order:

1. Config users by `provider` + `id` (as today). Config wins over a managed entry for the same person.
2. Linked managed users by `provider` + `uid`.
3. Otherwise `NotAllowed`, as today.

The resolver reads `users.json` per request (small file; no cache needed). Because the role is looked up on every
call, a role change applies on the next call with no token revocation.

### Linking on first sign-in (`CallbackController`)

One rule for every provider. When resolving fails after the upstream sign-in and the identity has an e-mail that is
**trusted**, look for a pending managed entry with that e-mail. If found, under the write lock: set `provider`,
`uid`, `name`, `linked_at`, write the file, audit `user.linked`, then resolve again and continue the sign-in as
normal.

An e-mail is **trusted** when either:

1. the provider confirmed it is verified (`Identity::$emailVerified === true`), or
2. its domain (the part after `@`, lower-cased, exact match, no subdomain wildcard) is in the new optional setting
   `signin.trusted_email_domains` (list of domains, default empty).

- This holds regardless of `signin.require_verified_email`.
- Linking happens once. After that only `provider` + `uid` matter; a later e-mail change at the provider has no
  effect, and a second account with the same e-mail cannot take the entry.
- The `doContinue` re-check and the browser preview sign-in use the same resolver, so they need no change beyond
  the resolver itself.
- The dev sign-in picker (`BrowserSignInController`) keeps listing config users only.

**What each provider reports** (the only provider-specific part):

- **Standard OIDC** (Google, Keycloak, Okta, …): `email_verified === true`, as today.
- **OIDC, Microsoft Entra:** additionally treat the optional claim `xms_edov === true` as verified when present
  (generic in `OidcProvider`: no provider detection, the claim is simply honoured). When it is absent, path 2 above
  covers Entra.
- **GitHub:** request the `user:email` scope and read `/user/emails`; use the **primary** address with its
  `verified` flag. If that call fails or the scope was not granted, fall back to today's behaviour (public e-mail,
  not verified); sign-in itself must not fail because of it.
- **Dev:** no e-mail; invitations never link (development only).

**`add_user` warns up front** instead of creating an invitation that silently never links: it refuses, with a message
naming `trusted_email_domains`, when the configured provider is `dev`, or when no `signin` is configured. For other
providers it adds the entry and the returned text says the person must sign in with that address; when the domain is
not trusted it adds a note that linking depends on the provider confirming the e-mail.

`config.example.php` and `docs/configuration.md` describe `trusted_email_domains` as a security setting: list only
domains whose mailboxes your organisation manages, and only with a sign-in app restricted to your organisation (for
Entra: single-tenant). `Config` validates it as a list of lower-case domain names.

### MCP tools (`UserTools`, all `minRole: Admin`)

| Tool | Arguments | Does |
|------|-----------|------|
| `list_users` | none | All people: config users (`source: config`, not editable) and managed users (`source: chat`, `status: pending` or `active`), with name, e-mail where known, role, id where linked, added by/at. |
| `add_user` | `email`, `role` | Adds a pending entry. Refuses a duplicate e-mail, an invalid address, or an e-mail already linked. Returns the entry and a ready-to-paste message: the connector URL (`{base_url}/mcp`), and that they must sign in with that e-mail address. |
| `set_user_role` | `user` (e-mail or `provider:id`), `role` | Changes a managed user's role. Refuses config users. |
| `remove_user` | `user` (e-mail or `provider:id`) | Removes a managed entry (pending or linked). For a linked one, runs `UserRevocation::revoke()` so tokens and sessions end. Refuses config users. Annotated destructive. |

Rules shared by the writing tools:

- Config users are never changed from the chat; the error says to edit `config.php`.
- **A person in both places** (linked from the chat first, added to `config.php` later): `config.php` decides the
  role; `list_users` shows them once with `source: config` and `also_in_chat: true`; `set_user_role` refuses;
  `remove_user` deletes only the managed entry, without revoking (they stay in via config). This way an owner who
  later removes them from `config.php` is not surprised by a leftover chat entry: the admin can clear it, and health
  warns about it (below). Config users sign in without linking (the resolver finds them first), so an overlap can
  only arise this way.
- An admin cannot change their own role or remove themselves from the chat (prevents accidental self-lockout;
  another admin can).
- Lockout is impossible by construction only when `config.php` holds an admin. If it holds none (old installs), the
  tools still refuse to remove or demote the **last** admin overall.
- Audit actions: `user.added`, `user.role_changed` (old and new role), `user.removed`, `user.linked`.
- `describe_site.you.role` can now be `admin`; `Instructions` mention the user tools for admins.

### Docs and health

- `docs/configuration.md`: `users` roles now include `admin`; a short section "Managing people from the chat":
  put yourself in `config.php` as `admin`, then add everyone else from the chat; no mail server needed.
- `config.example.php`: the example user is `'role' => 'admin'`.
- Health (`LocalChecks`): a warning when no admin exists in `config.php` ("nobody can be guaranteed admin access;
  add one to config.php"), and a warning naming anyone who is both in `config.php` and on the chat list.

### Tests

- Unit: `Role` ranking; `Config` accepts `admin`; resolver order (config before managed, pending never resolves);
  e-mail normalisation; trusted-e-mail rule (verified, trusted domain, neither, subdomain not matched);
  `Config` validation of `trusted_email_domains`.
- Integration: each tool's happy path and refusals (config user, self, last admin, duplicate, editor/publisher
  calling an admin tool gets `Forbidden`, dev provider); linking on sign-in with verified e-mail and with a trusted
  domain, no linking with unverified untrusted or missing e-mail, no relinking of an already linked entry; OIDC
  `xms_edov`; GitHub `/user/emails` primary-verified and its failure fallback (FakeUpstream); removal revokes tokens
  and sessions; person in both places; backup carries `users.json`, restore keeps an existing one and uses the
  backup's on a fresh site.

## Decided with the owner

- Approach A (config admins + chat-managed users in `data/`).
- New people are added by e-mail and linked on first sign-in; no e-mail is sent.
- Provider-independent linking rule: verified by the provider, or a domain the owner lists in
  `trusted_email_domains`; per provider only how the e-mail and its verified flag are read (OIDC incl. `xms_edov`,
  GitHub via `/user/emails`).

## Calls made by the designer (check these)

- Admins can appoint other admins from the chat; only config admins are permanent.
- An admin cannot demote or remove themselves from the chat.
- Linking needs a verified or trusted-domain e-mail even when `require_verified_email` is off.
- Config entries take precedence over a managed entry for the same person; the managed entry can still be removed.
- Restore keeps an existing `users.json`; the backup's copy is used only on a fresh site.
- Trusted domains match exactly (no subdomains).
- No caching of `users.json`.

## Left to the builder

- Exact JSON field names, error wording, tool descriptions.
- Whether `UserStore` is its own class under `app/src/Store` or `app/src/Auth` (follow the project's layout).
