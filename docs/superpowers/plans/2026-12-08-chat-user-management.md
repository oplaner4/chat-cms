# User management from the chat — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A new `admin` role whose holders add people by e-mail, change roles and remove people through MCP tools,
with chat-managed people stored in `data/users.json` and linked on their first sign-in.

**Architecture:** `config.php` users stay as they are (now also `admin`) and always win. A new `UserStore` keeps
chat-managed people in `data/users.json` under the existing `WriteLock`. `ActorResolver` consults config first,
then linked managed entries. `CallbackController` links a pending entry when the sign-in's e-mail is trusted
(provider-verified or in `signin.trusted_email_domains`). New `UserTools` (min role admin) expose the management.

**Tech Stack:** PHP 8.3, PHPUnit, league/oauth2-client (GitHub, generic OIDC), the project's MCP SDK wiring.

**Spec:** `docs/superpowers/specs/2026-12-08-chat-user-management-design.md`

## Global Constraints

- Roles rank editor 1 < publisher 2 < admin 3; admins pass every publisher check.
- Config users are never modified from the chat; config wins over a managed entry for the same identity.
- No e-mail is ever sent; no mail settings are added.
- An e-mail is trusted only when `Identity::$emailVerified === true` or its domain (lower-cased, exact match, no
  subdomain wildcard) is in `signin.trusted_email_domains`; this ignores `require_verified_email`.
- Linking happens once; afterwards only `provider` + `uid` identify the person.
- E-mails are stored trimmed and lower-cased; unique across `users.json`.
- Every write to `users.json` happens inside `WriteLock::run()` via `JsonFile::writeAtomic`.
- Audit actions: `user.added`, `user.role_changed` (details `from`, `to`), `user.removed`, `user.linked`.
- Commits follow `.agents/skills/commit-messages/SKILL.md` (Conventional Commits, validated); end each with
  `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Run tests with `scripts/test --filter <Name>`; before each commit also `scripts/lint`.

## Review Focus

1. **E-mail case and whitespace** (`" Jana@Dlubal.COM "` added, provider reports `jana@dlubal.com`): must link. Test
   in Task 2 (`normalises`) and Task 5 (`links_case_insensitively`).
2. **A removed person's still-open MCP token or preview session**: the next call must be refused, not served with
   the old role. Test in Task 6 (`remove_revokes_and_next_call_is_refused`).
3. **Lookalike domain** (`trusted_email_domains: ['dlubal.com']`, e-mail `x@evil-dlubal.com` or
   `x@mail.dlubal.com`): must not link. Test in Task 4 (`domain_match_is_exact`).
4. **Corrupt or hand-edited `data/users.json`** (invalid JSON, unknown role): sign-in of config users must keep
   working; managed users are refused and health reports it. Test in Task 3
   (`config_users_resolve_when_users_json_is_corrupt`) and Task 7 (`health_reports_unreadable_users_json`).
5. **Two pending entries racing a sign-in / two admins editing at once**: no lost write. Covered by `update()`
   reading inside the lock; test in Task 2 (`update_reads_inside_the_lock`).

---

### Task 1: Admin role and configuration

**Files:**
- Modify: `app/src/Role.php`
- Modify: `app/src/Config.php` (users role check ~L89-92; `signin()` ~L221)
- Modify: `app/src/Ops/Export/ExportController.php:51`
- Modify: `app/config.example.php`
- Modify: `tests/Support/Actors.php`
- Test: `tests/Unit/RoleTest.php`, `tests/Unit/ConfigTest.php`, `tests/Integration/Ops/ExportControllerTest.php`

**Interfaces:**
- Produces: `Role::Admin` (`'admin'`); `Role::rank(): int`; `Role::allows(Role $required): bool` by rank;
  `Config::$signin['trusted_email_domains']` always set (list<string>, default `[]`) when `signin` is not null;
  `Config::trustedEmailDomains(): list<string>` (`[]` without signin); `Actors::admin(string $name = 'adm'): Actor`.

- [ ] **Step 1: Write failing tests**

```php
// RoleTest
public function test_roles_rank_editor_publisher_admin(): void
{
    self::assertTrue(Role::Admin->allows(Role::Publisher));
    self::assertTrue(Role::Admin->allows(Role::Admin));
    self::assertFalse(Role::Publisher->allows(Role::Admin));
    self::assertFalse(Role::Editor->allows(Role::Admin));
}
// ConfigTest
public function test_admin_role_is_accepted(): void            // users[0].role 'admin' -> Role::from works
public function test_unknown_role_message_names_three_roles(): void
// expectExceptionMessage("Config: users[0].role must be 'editor', 'publisher' or 'admin'")
public function test_trusted_email_domains_default_and_validation(): void
// signin github without key -> trustedEmailDomains() === []; ['Dlubal.com'] -> SchemaError
// "Config: signin.trusted_email_domains must be a list of lower-case domain names";
// ['dlubal.com', 'mail.example.org'] -> kept as given
// ExportControllerTest
public function test_admin_may_download_backup(): void          // same as the publisher case, with an admin user
```

- [ ] **Step 2: Run** `scripts/test --filter 'RoleTest|ConfigTest|ExportControllerTest'` — Expected: the new tests FAIL.
- [ ] **Step 3: Implement.** `Role::rank()` via `match`; `allows()` = `$this->rank() >= $required->rank()`.
  Domain regex: `#^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$#D`. ExportController: replace
  `$actor->role !== Role::Publisher` with `!$actor->role->allows(Role::Publisher)`. `config.example.php`: example
  user `'role' => 'admin'`; commented `'trusted_email_domains' => ['example.com']` inside `signin` with the comment:
  "Only domains whose mailboxes your organisation manages, and only with a sign-in app restricted to your
  organisation (Entra: single-tenant). People added from the chat with such an address are let in on first
  sign-in." `Actors::admin()` like the others with `Role::Admin`.
- [ ] **Step 4: Run** the same filter — Expected: PASS. Then full `scripts/test` (grep for other `role ===`/`!==`
  comparisons: `grep -rn "role\s*[!=]==" app/src`; there must be none left).
- [ ] **Step 5: Commit** `feat(auth): add the admin role and trusted e-mail domains setting`

---

### Task 2: UserStore for chat-managed people

**Files:**
- Create: `app/src/Users/ManagedUser.php`, `app/src/Users/UserStore.php`
- Modify: `app/src/App.php` (constructor + `boot()`)
- Test: `tests/Integration/Users/UserStoreTest.php`

**Interfaces:**
- Produces:
  - `final readonly class ManagedUser` with `string $email, Role $role, ?string $name, ?string $provider, ?string $uid,
    string $addedBy, string $addedAt, ?string $linkedAt`; `id(): ?string` (`"provider:uid"` or null);
    `pending(): bool`; `with(...)` helpers as needed; `toArray(): array`; `static fromArray(array): self` (throws
    `\RuntimeException` on an invalid record).
  - `final class UserStore(Paths $p, WriteLock $lock)`:
    `file(): string` (`$p->data . '/users.json'`),
    `all(): list<ManagedUser>` (missing file → `[]`; invalid → `\RuntimeException`),
    `findLinked(string $provider, string $uid): ?ManagedUser`,
    `findByEmail(string $email): ?ManagedUser` (normalises the argument),
    `update(callable $fn): mixed` where `$fn(list<ManagedUser>): array{0: list<ManagedUser>, 1: mixed}` runs inside
    `WriteLock::run()` on a fresh read, writes when the list changed, returns the second element.
  - `static UserStore::normaliseEmail(string $email): string` (trim + `mb_strtolower`).
  - `App::$users` (`public readonly UserStore`).
- File shape: `{"users": [ {email, role, name, provider, uid, added_by, added_at, linked_at}, … ]}`.

- [ ] **Step 1: Write failing tests:** `test_missing_file_is_empty`, `test_round_trip_keeps_fields` (pending and
  linked entry), `test_normalises` (`" Jana@Dlubal.COM "` → `jana@dlubal.com`; `findByEmail('JANA@dlubal.com')`
  finds it), `test_find_linked_ignores_pending`, `test_invalid_json_or_role_throws`,
  `test_update_reads_inside_the_lock` (an outside write between two `update()` calls is not lost).
- [ ] **Step 2: Run** `scripts/test --filter UserStoreTest` — Expected: FAIL (class missing).
- [ ] **Step 3: Implement** both classes; wire `new UserStore($p, $writeLock)` in `App::boot()` (reuse the existing
  `$writeLock`).
- [ ] **Step 4: Run** the filter — Expected: PASS.
- [ ] **Step 5: Commit** `feat(users): store chat-managed people in data/users.json`

---

### Task 3: ActorResolver reads managed users

**Files:**
- Modify: `app/src/Mcp/ActorResolver.php`
- Modify every construction site: `app/src/Auth/Controllers/BrowserSignInController.php:58`,
  `CallbackController.php:59`, `PreviewController.php:48`, `app/src/Auth/OAuthTokenValidator.php:110`,
  `app/src/Auth/Repositories/RefreshTokenRepository.php:89`, `app/src/Mcp/McpEndpoint.php:67`,
  `app/src/Ops/Export/ExportController.php:32`, `tests/Support/McpHarness.php:75`, and the tests that build one
  (`grep -rln "new ActorResolver(" tests`). Inject `UserStore` from `$app->users` through their constructors /
  `AuthApp::boot`.
- Test: `tests/Unit/Mcp/ActorResolverTest.php`

**Interfaces:**
- Consumes: `UserStore::all()`, `findLinked()` (Task 2).
- Produces: `ActorResolver::__construct(Config $config, UserStore $users)` (both required);
  `resolve(array $claims): Actor` unchanged; new `ActorResolver::configUser(string $provider, string $uid): ?array`
  (the config entry or null) for Tasks 6 and 7.

- [ ] **Step 1: Write failing tests:** `test_linked_managed_user_resolves_with_its_role`,
  `test_pending_entry_never_resolves`, `test_config_wins_over_managed_entry` (same identity: role and name from
  config), `test_config_users_resolve_when_users_json_is_corrupt` (managed lookup throws → config users still
  resolve, others get `NotAllowed`).
- [ ] **Step 2: Run** `scripts/test --filter ActorResolverTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** Order: config, then `findLinked`; a `\RuntimeException` from the store is treated as
  "no managed users" (catch only that). Managed actor name: `$m->name ?? $m->email`.
- [ ] **Step 4: Run** full `scripts/test` — Expected: PASS (all call sites compile).
- [ ] **Step 5: Commit** `feat(auth): resolve people added from the chat`

---

### Task 4: Trusted e-mail, and what providers report

**Files:**
- Create: `app/src/Users/EmailTrust.php`
- Modify: `app/src/Auth/Upstream/OidcProvider.php` (~L76-77), `app/src/Auth/Upstream/GitHubProvider.php`
- Test: `tests/Unit/Users/EmailTrustTest.php`, `tests/Unit/Auth/Upstream/OidcProviderTest.php`,
  `tests/Unit/Auth/Upstream/GitHubProviderTest.php`

**Interfaces:**
- Produces: `EmailTrust::trusted(Identity $who, list<string> $domains): ?string` — the normalised e-mail when
  trusted, else null.

- [ ] **Step 1: Write failing tests**
  - EmailTrust: `test_verified_email_is_trusted`, `test_trusted_domain_without_verification`,
    `test_neither_is_not_trusted`, `test_missing_email_is_not_trusted`, `test_domain_match_is_exact`
    (`x@evil-dlubal.com`, `x@mail.dlubal.com`, `x@dlubal.com.evil.org` → null with `['dlubal.com']`;
    `X@DLUBAL.COM` → `x@dlubal.com`).
  - OIDC: `test_xms_edov_true_counts_as_verified` (no `email_verified`, `xms_edov: true` → `emailVerified === true`;
    with `require_verified_email` on it is accepted); `test_xms_edov_string_is_not_verified` (`"true"` → false).
  - GitHub: `test_authorization_url_has_client_state_scope_and_pkce` now expects scope `read:user user:email`;
    `test_identity_uses_primary_verified_email` (third response `/user/emails`
    `[{"email":"a2@x.org","primary":false,"verified":true},{"email":"a@x.org","primary":true,"verified":true}]` →
    `Identity('github','1234567','alice','a@x.org',true)`); `test_unverified_primary_is_reported_unverified`;
    `test_emails_call_failure_falls_back` (500 on `/user/emails` → public e-mail, `null` verified, no exception).
    Update `test_identity_from_token_and_user` to the new call count (3).
- [ ] **Step 2: Run** `scripts/test --filter 'EmailTrustTest|OidcProviderTest|GitHubProviderTest'` — Expected: FAIL.
- [ ] **Step 3: Implement.** OIDC: `$verified = ($user['email_verified'] ?? null) === true || ($user['xms_edov'] ?? null) === true;`.
  GitHub: authorize scope `['read:user', 'user:email']`; after the user call, GET
  `https://api.github.com/user/emails` with the same token (authenticated request on the league provider) inside its
  own try/catch; use the entry with `primary === true`.
- [ ] **Step 4: Run** the filter — Expected: PASS.
- [ ] **Step 5: Commit** `feat(auth): report verified e-mails from GitHub and Entra`

---

### Task 5: Link a pending entry on first sign-in

**Files:**
- Create: `app/src/Users/UserLinker.php`
- Modify: `app/src/Auth/Controllers/CallbackController.php` (around the `resolve` at ~L110)
- Test: `tests/Integration/Users/UserLinkingTest.php` (uses `OAuthHarness`, `FakeUpstream::willReturn`)

**Interfaces:**
- Consumes: `UserStore::update()` (Task 2), `EmailTrust::trusted()` (Task 4), `Config::trustedEmailDomains()` (Task 1).
- Produces: `UserLinker(UserStore $users, Config $config, AuditLog $audit, Clock $clock)`;
  `link(Identity $who): bool` — true when a pending entry got this identity.

- [ ] **Step 1: Write failing tests** (write a pending entry with `$app->users->update()` first):
  `test_verified_email_links_and_signs_in` (full login works; entry has provider, uid, name, linked_at; audit
  `user.linked`), `test_trusted_domain_links_unverified_email` (config
  `signin.trusted_email_domains: ['example.com']`), `test_untrusted_unverified_email_is_denied`,
  `test_links_case_insensitively`, `test_linked_entry_is_not_taken_by_another_account` (second identity with the same
  verified e-mail → denied), `test_later_email_change_keeps_access` (linked uid signs in with another e-mail → allowed).
- [ ] **Step 2: Run** `scripts/test --filter UserLinkingTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** In `doCallback`, on `NotAllowed`: if `$linker->link($who)` then resolve again,
  otherwise `deny` as today. Inside `link`, re-check under the lock that the entry is still pending.
- [ ] **Step 4: Run** the filter, then full `scripts/test` — Expected: PASS.
- [ ] **Step 5: Commit** `feat(auth): link people added by e-mail on their first sign-in`

---

### Task 6: User management tools

**Files:**
- Create: `app/src/Mcp/Tools/UserTools.php`
- Modify: `app/src/App.php` (add `revokeUser`), `app/src/Auth/AuthApp.php:80` (delegate to it),
  `app/src/Mcp/McpEndpoint.php` (`definitions()`), `app/src/Mcp/Instructions.php`, `tests/Support/McpHarness.php`
  (register `UserTools`; config user `['provider' => 'github', 'id' => 9, 'name' => 'carol', 'role' => 'admin']`;
  claims key `'carol'`)
- Test: `tests/Integration/Mcp/UserToolsTest.php`

**Interfaces:**
- Consumes: Tasks 1–3.
- Produces: `App::revokeUser(string $user): array{families:int, sessions:int}` (builds `AuthStore`,
  `TokenFamilies`, `BrowserSessions(new Cookies($config))` and runs `UserRevocation`); `UserTools(App $app)` with
  tools `list_users`, `add_user {email, role}`, `set_user_role {user, role}`, `remove_user {user}`, all
  `Role::Admin`; `remove_user` annotated `destructive`, `list_users` `read_only`. `user` = e-mail when it contains
  `@`, else `provider:id`.
- `list_users` entry: `{name, email|null, role, id|null, source: 'config'|'chat', status: 'active'|'pending',
  also_in_chat?: true, added_by?, added_at?}`.
- `add_user` result: `{user: <entry>, message: "<text to paste>"}`; message contains `{base_url}/mcp` and "sign in
  with <email>"; when the domain is not trusted, add "Access starts once their sign-in provider confirms this
  address."
- Errors: config user → `NotAllowed("<name> is set in config.php; change them there")`; self →
  `NotAllowed('You cannot change your own access; ask another admin')`; last admin → `NotAllowed('… is the last
  admin')`; unknown → `NotFound("user <x>")`; duplicate/invalid e-mail or bad role → `ValidationFailed` on
  `/email` or `/role`; no `signin` or provider `dev` → `NotAllowed` naming `signin` and `trusted_email_domains`.

- [ ] **Step 1: Write failing tests:** `test_editor_and_publisher_get_forbidden` (each tool as bob and alice →
  `required_role: admin`), `test_add_list_set_remove_flow` (as carol: add pending, list shows `status: pending`,
  set role, remove; audit has the four-step trail minus `user.linked`), `test_add_rejects_duplicate_and_invalid`,
  `test_config_user_cannot_be_changed`, `test_admin_cannot_change_self` (link carol-like managed admin and try),
  `test_last_admin_is_protected_when_config_has_none`, `test_remove_revokes_and_next_call_is_refused` (linked managed
  editor with a token family; after remove the families are revoked and `ActorResolver` refuses them),
  `test_person_in_both_places` (list once with `also_in_chat`; set refused; remove deletes only the managed entry
  and does not revoke), `test_add_refused_with_dev_signin`, `test_message_contains_connector_url`.
- [ ] **Step 2: Run** `scripts/test --filter UserToolsTest` — Expected: FAIL.
- [ ] **Step 3: Implement** the tools; last-admin count = config admins + linked managed admins, refused when the
  change would make it 0. Add to `Instructions::TEXT` one line: "Admins can manage who has access with list_users,
  add_user, set_user_role and remove_user; ask the user before remove_user." `describe_site.you.role` needs no
  change beyond the enum.
- [ ] **Step 4: Run** full `scripts/test` — Expected: PASS (adapt tests that assert the full tool list or user
  count).
- [ ] **Step 5: Commit** `feat(mcp): let admins manage people from the chat`

---

### Task 7: Restore and health

**Files:**
- Modify: `app/src/Ops/Export/SiteRestorer.php` (`extract()`, before `swap`; `restore()` returns a result),
  `app/bin/cms` (restore message), `app/src/Ops/Health/LocalChecks.php` (`run()` + new check)
- Test: `tests/Integration/Ops/SiteRestorerTest.php`, `tests/Integration/Ops/LocalChecksTest.php`,
  `tests/Integration/Ops/SiteExporterTest.php`

**Interfaces:**
- Produces: `SiteRestorer::restore(string $zipPath, bool $replace = false): bool` — true when the site's existing
  `users.json` was kept. `cms restore` prints "Kept the site's list of people (data/users.json)" or "Took the list of
  people from the backup". New health check id `users`.

- [ ] **Step 1: Write failing tests:** `test_backup_contains_users_json` (exporter);
  `test_restore_keeps_existing_users_json`; `test_restore_on_fresh_site_takes_backup_users_json`; health:
  `test_warns_without_config_admin`, `test_warns_on_person_in_both_places` (message names them),
  `test_health_reports_unreadable_users_json` (fail), `test_ok_with_config_admin`. Update
  `test_healthy_site_is_all_ok_or_expected_warnings` config to include an admin.
- [ ] **Step 2: Run** `scripts/test --filter 'SiteRestorerTest|LocalChecksTest|SiteExporterTest'` — Expected: FAIL.
- [ ] **Step 3: Implement.** Restore: when `$data/users.json` exists, copy it over `$stage/users.json` before the
  swap. Health messages: "No admin in config.php: nobody is guaranteed admin access; add one there", "In both
  config.php and the chat list: <names>; config.php decides their role", "data/users.json cannot be read: <reason>".
- [ ] **Step 4: Run** the filter, then full `scripts/test` — Expected: PASS.
- [ ] **Step 5: Commit** `feat(ops): keep the list of people on restore and check it in health`

---

### Task 8: Documentation

**Files:**
- Modify: `docs/configuration.md` (users row: roles `editor`|`publisher`|`admin` and what admins do; signin
  table row for `signin.trusted_email_domains`; new section "Managing people from the chat"), `docs/reference.md`
  (the four tools and the audit actions, following the existing tool tables), `docs/operating.md` (restore keeps
  `data/users.json`)

- [ ] **Step 1:** Write the section: put yourself in `config.php` as `admin`; add everyone else from the chat by
  e-mail; no mail server, tell them yourself; linking rule (verified e-mail or trusted domain; GitHub needs the
  `user:email` permission the sign-in now asks for; Entra: `trusted_email_domains` or the `xms_edov` optional
  claim); config users are not editable from the chat.
- [ ] **Step 2: Run** `scripts/lint` — Expected: clean. Check every new link resolves (`grep -n "](#" docs/configuration.md`).
- [ ] **Step 3: Commit** `docs: explain managing people from the chat`
