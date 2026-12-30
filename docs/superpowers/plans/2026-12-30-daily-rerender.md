# Daily Re-render Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** With `daily_rerender` on, the live site is rendered again once per day of its own time zone, and a new release appears only when a page changed.

**Architecture:** `Renderer` sets PHP's default time zone while it renders. `ReleaseService::rerenderIfChanged()` renders the live content into a temporary folder, compares it with the live folder and makes an automatic release only when they differ. `Ops\DailyRerender` decides when a run is due and keeps `data/daily-rerender.json`; `public_html/index.php` calls it after a response.

**Tech Stack:** PHP 8.3, Twig 3, PHPUnit 12, Apache `.htaccess`.

**Spec:** `docs/superpowers/specs/2026-12-30-daily-rerender-design.md`

## Global Constraints

- PHP 8.3+, `declare(strict_types=1)` in every file, namespace `ChatCms\`, PSR-4 from `app/src/`. No new Composer packages.
- Off by default: a site without the new settings behaves as before.
- `scripts/lint`: cyclomatic complexity under 15 per method.
- Files in `tests/fixtures/demo/` and the demo site in `app/` (schema, seed, templates, islands) do not change.
- No mention of any real site in code, tests or docs.
- Messages in `site_health` never contain a filesystem path.
- Stored times stay UTC. Only a render uses the site's zone.
- Each commit passes `scripts/test` and `scripts/lint` on its own. Messages follow `.agents/skills/commit-messages/SKILL.md` and end with `Co-Authored-By: Claude Opus 5.6 <noreply@anthropic.com>`.
- Work on branch `feat/scheduled-rerender`. Do not push.

## Review Focus

1. **A render that fails:** PHP's default time zone is put back also then; otherwise the rest of the request works in the wrong zone. (Task 1)
2. **Two requests at the same moment just after midnight:** one run, and the loser does not overwrite the winner's state. (Task 4)
3. **The pointer switch fails after `current.json` names the new release:** the new release stays, so the next publish or rerender can repair the pointer. (Task 3)
4. **A damaged `data/daily-rerender.json`:** counts as no state; the run goes on and writes a good file. (Task 4)
5. **A run killed by the host's time limit:** `site_health` reports it as failed after an hour, although no error was recorded. (Task 5)

## File Structure

| File | Responsibility |
|---|---|
| `app/src/Config.php` | the settings `timezone` and `daily_rerender` |
| `app/src/Render/Renderer.php` | the time zone during a render |
| `app/src/Store/Manifest.php`, `ManifestStore.php` | the flag `automatic`; deleting a release record |
| `app/src/Release/Retention.php` | automatic releases do not count; old ones are deleted |
| `app/src/Fs.php` | comparing two folders |
| `app/src/Release/ReleaseService.php`, `RerenderOutcome.php` (new) | render, compare, switch |
| `app/src/Ops/DailyRerender.php` (new) | when a run is due, the state file, errors |
| `app/src/Ops/Health/DailyRerenderCheck.php` (new) | the `site_health` check |
| `app/src/App.php`, `public_html/index.php`, `public_html/.htaccess`, `app/src/Ids.php` | wiring and `/_tick` |

---

### Task 1: Settings and the time zone of a render

**Files:**
- Modify: `app/src/Config.php`, `app/src/Render/Renderer.php`, `app/src/App.php`, `app/config.example.php`, `docs/configuration.md`
- Test: `tests/Unit/ConfigTest.php`, `tests/Integration/Render/TimezoneTest.php` (new)

**Interfaces:**
- Produces: `Config::$timezone` (`?string`, default `null`) and `Config::$dailyRerender` (`bool`, default `false`), the last two constructor parameters; `Config::zone(): \DateTimeZone`, the set zone or PHP's default one; `Renderer::__construct(..., MediaUrl $urls, ?string $timezone = null)`.

- [ ] **Step 1: Write the failing tests**

In `ConfigTest`, with its `cfg()` helper:

```php
public function test_timezone_and_daily_rerender(): void
{
    $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com']));
    self::assertNull($c->timezone);
    self::assertFalse($c->dailyRerender);
    self::assertSame(date_default_timezone_get(), $c->zone()->getName());
    $c = Config::fromFile($this->cfg(['base_url' => 'https://example.com', 'timezone' => 'Europe/Prague', 'daily_rerender' => true]));
    self::assertSame('Europe/Prague', $c->zone()->getName());
    self::assertTrue($c->dailyRerender);
}
// test_rejects_bad_timezone: 'Mars/Base', '', '+02:00', 5   => SchemaError, message starts 'Config: timezone must be'
// test_rejects_bad_daily_rerender: 1, 'yes'                  => SchemaError, 'Config: daily_rerender must be true or false'
```

`TimezoneTest` uses `TempSite::create()`, sets PHP's default zone to `UTC` in `setUp` and restores the old one in `tearDown`. Each test writes this `404.html.twig`: `{{ '2027-06-12'|date('Y-m-d') }} {{ 'now'|date('e') }}`, boots with the given `Config` and renders:

```php
// test_plain_dates_do_not_shift: timezone 'America/New_York', live render  => '2027-06-12 America/New_York'
// test_preview_uses_the_zone: the same text in the preview folder
// test_without_a_timezone_nothing_changes: => '2027-06-12 UTC'
// test_the_default_zone_comes_back: after a good render AND after one that throws RenderFailed
//   ({{ missing_variable }}): self::assertSame('UTC', date_default_timezone_get());
```

- [ ] **Step 2: Run** `scripts/test --filter 'ConfigTest|TimezoneTest'`. Expected: FAIL (unknown property `timezone`).

- [ ] **Step 3: Implement.** Valid zones are the names in `\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC)`. `Renderer::render()` calls `date_default_timezone_set()` before the snapshot is loaded and restores the previous zone in `finally`; with `null` it touches nothing. Do **not** use Twig's `setTimezone`: it converts plain dates (see the spec). `App::boot` passes `$c->timezone`.

- [ ] **Step 4: Document** both keys in the table of `docs/configuration.md` and, commented out, in `app/config.example.php`. `daily_rerender` links to `operating.md#daily-re-render` (written in Task 7).

- [ ] **Step 5: Run** `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 6: Commit** `feat(config): add the site's time zone and the daily re-render switch`

---

### Task 2: Automatic releases in the store and in retention

**Files:**
- Modify: `app/src/Store/Manifest.php`, `app/src/Store/ManifestStore.php`, `app/src/Release/Retention.php`, `app/src/Mcp/Tools/ReleaseTools.php`
- Test: `tests/Integration/Store/ManifestStoreTest.php`, `tests/Integration/Release/RetentionTest.php`, `tests/Integration/Mcp/ReleaseToolsTest.php`

**Interfaces:**
- Produces: `Manifest::$automatic` (`bool`, default `false`; written only for releases, and only when true); `ManifestStore::deleteRelease(string $id): void` (no error when the file is missing); `Retention::dropAutomatic(): list<string>`, the ids it deleted.

- [ ] **Step 1: Write the failing tests**

```php
// ManifestStoreTest
// test_automatic_survives_a_round_trip: saved with automatic = true => read back true
// test_a_release_without_the_flag_is_not_automatic: toArray() has no key 'automatic'; read back false
// test_delete_release: the file is gone, release($id) is null, a second delete does nothing

// RetentionTest (r_0001..r_0006 ready with folders; automatic: r_0002, r_0004, r_0005; live: r_0006)
// test_automatic_releases_do_not_count: prune(3) keeps the folders r_0001, r_0003, r_0006 and r_0005, removes r_0002, r_0004
// test_drop_automatic_keeps_the_newest: dropAutomatic() === ['r_0002', 'r_0004']; their records and folders are gone; r_0005 stays
// test_drop_automatic_keeps_the_live_one: live r_0002 => dropAutomatic() === ['r_0004']

// ReleaseToolsTest
// test_list_releases_marks_automatic_ones: each row has 'automatic', false for a publish, true for a record saved with the flag
```

- [ ] **Step 2: Run** `scripts/test --filter 'ManifestStoreTest|RetentionTest|ReleaseToolsTest'`. Expected: FAIL.

- [ ] **Step 3: Implement.** In `prune()`, automatic releases do not fill the `$keepCount` places; the newest `ready` automatic one is kept in addition, and the live ones as today. `dropAutomatic()` protects the newest `ready` automatic release, `currentId()` and `LiveSwitch::liveId()`; it removes the folder first, then the record. Its doc comment says that the caller holds the publish lock and the write lock. Because the newest automatic release always stays, `nextReleaseId()` never repeats a number.

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(release): keep automatic releases apart from real ones`

---

### Task 3: Render, compare and switch

**Files:**
- Create: `app/src/Release/RerenderOutcome.php`
- Modify: `app/src/Fs.php`, `app/src/Release/ReleaseService.php`
- Test: `tests/Integration/FsTest.php`, `tests/Integration/Release/RerenderIfChangedTest.php` (new)

**Interfaces:**
- Consumes: `Manifest::$automatic`, `Retention::dropAutomatic()` (Task 2).
- Produces:
  - `enum RerenderOutcome { case NotDue; case CodeChanged; case Unchanged; case Released; }`
  - `Fs::sameTree(string $a, string $b): bool`: the same relative file names, dotfiles included, with the same bytes; false when either is no real folder or holds a link.
  - `ReleaseService::rerenderIfChanged(Actor $a, \DateTimeImmutable $startedAt, \Closure $due): RerenderOutcome`. `$due` is `\Closure(): bool`, called under the publish lock. Throws `Busy`, `ContentInvalid`, `RenderFailed` and I/O errors.

- [ ] **Step 1: Write the failing tests**

`FsTest`: `sameTree` is true for equal trees, and false for a changed byte, an extra file, a missing file, a different `.htaccess`, and a missing folder.

`RerenderIfChangedTest` uses `SiteServices` with a `FixedClock` at `2026-12-03T10:00:00Z` and `rendererWith()` an extra `RouteProvider` that yields the route `today.html` with the clock's date as its text, so output changes with the day. `setUp` publishes `r_0001`.

```php
// test_same_output_makes_no_release: same day => Unchanged; list() has only r_0001; no '.r_*' folder left; no new audit row
// test_changed_output_makes_an_automatic_release: +1 day => Released; r_0002 is live, status 'ready', automatic true,
//   note 'Daily re-render', at === $startedAt in UTC, entries === those of r_0001; the audit action is 'release.daily'
//   with details ['release' => 'r_0002', 'from' => 'r_0001']
// test_the_next_one_replaces_the_older_automatic_release: +1 day twice => r_0001 and r_0003 remain, the next publish is r_0004
// test_a_missing_live_folder_makes_a_release: remove rendered('r_0001') => Released
// test_the_draft_stays_private: save a changed page, +1 day => the text is in no live file; draft()->revision is unchanged
// test_changed_code_stops: writeTemplate(...) => CodeChanged; nothing rendered
// test_not_due_stops: $due returns false => NotDue
// test_a_failed_render_changes_nothing: a provider that throws => the exception; r_0001 live; no new record or folder
// test_a_busy_lock: hold PublishLock => Busy
// test_a_failed_switch_before_current_json_leaves_no_release / test_a_failed_switch_after_current_json_keeps_the_release:
//   LiveSwitch with a failing symlink and a read-only pointer, as ReleaseServiceTest does for publish
// test_a_leftover_folder_of_the_next_number_is_replaced: mkdir rendered('r_0002') with a file => Released, the file is gone
```

- [ ] **Step 2: Run** `scripts/test --filter 'FsTest|RerenderIfChangedTest'`. Expected: FAIL.

- [ ] **Step 3: Implement** `rerenderIfChanged()`. Split the filling of a new `Manifest` out of `createRelease()` so both share it. The order, all under the publish lock:
  1. `repairPointer`, `sweepStale`; `$due()` false → `NotDue`; `codeChanged()` → `CodeChanged`.
  2. Build the manifest in memory: next id, entries and redirects of the live release, `automatic`, `at` = `$startedAt`. Do not save it.
  3. Render it into `releases/.r_NNNN.tmp.<12 hex>`, a name `Renderer::guardOutDir` accepts. Remove such folders left by a crash first, as `renderAgain` does.
  4. `Fs::sameTree` with the live folder → remove the temporary one, `Unchanged`.
  5. Clear a leftover folder of that id, rename the temporary one into place, save the manifest with status `ready`, `LiveSwitch::point`, audit, `dropAutomatic` under the write lock, `prune`. The last two are best effort, like the prune in `renderAndSwitch`.

  On an exception: remove the temporary folder. After the rename, remove the new folder and record too, but only while `currentId()` is not the new id. No role check: the caller is the system.

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(release): re-render the live content only when the output changed`

---

### Task 4: When a run is due

**Files:**
- Create: `app/src/Ops/DailyRerender.php`
- Modify: `app/src/App.php`
- Test: `tests/Integration/Ops/DailyRerenderTest.php` (new)

**Interfaces:**
- Consumes: `Config::zone()`, `Config::$dailyRerender`, `ReleaseService::rerenderIfChanged()`, `RerenderOutcome`.
- Produces:
  - `DailyRerender::__construct(Paths $p, Config $c, ManifestStore $m, ReleaseService $r, Clock $clock)`
  - `DailyRerender::RETRY_AFTER = 3600`
  - `DailyRerender::maybeRun(): ?string`: `null` when nothing was tried, else the recorded outcome. Never throws.
  - `DailyRerender::state(): array{attempt_at: ?int, outcome: ?string, error: ?string, done_day: ?string, done_release: ?string}`; all `null` when the file is missing or damaged.
  - Outcomes: `running`, `done`, `code_changed`, `busy`, `failed`.
  - `App::dailyRerender(): DailyRerender`

- [ ] **Step 1: Write the failing tests**

Same clock-dependent route as in Task 3 (move the provider to `tests/Support/TodayRoute.php`). The site is published at `2026-12-03T10:00:00Z`; the zone is `Europe/Prague` (UTC+1 in December) unless noted.

```php
// test_off_does_nothing: dailyRerender false, +2 days => null, no state file
// test_not_installed_does_nothing: no live release => null
// test_due_after_local_midnight: at 22:59:59Z => null; at 23:00:00Z => 'done', r_0002 live
// test_a_publish_today_is_enough: publish after midnight => null
// test_runs_once_a_day_also_without_changes: a site without the route: 'done', then null; done_day '2026-12-04', done_release 'r_0001'
// test_due_again_after_a_rollback: done today, roll back to r_0001 => 'done'
// test_a_failure_is_retried_after_an_hour: failing renderer => 'failed'; +3599 s => null; +1 s more => 'failed'
// test_a_publish_after_a_failure_needs_no_run: null
// test_changed_code: 'code_changed', r_0001 live
// test_a_busy_publish: hold PublishLock => 'busy', error null
// test_a_second_run_at_the_same_time_does_nothing: hold data/locks/daily-rerender.lock => null, the state file is unchanged
// test_a_damaged_state_file_counts_as_none: file 'not json' => 'done', the file is valid JSON again
// test_no_run_when_the_state_cannot_be_written: a folder at data/daily-rerender.json => null, nothing rendered
// test_the_error_has_no_server_path: an exception naming a file below app/, data/ and public_html/ =>
//   the error contains none of the three roots, has at most 300 characters
// test_crossing_midnight: the provider advances the clock past midnight while rendering => done_day is the start's day, and the next call runs
```

- [ ] **Step 2: Run** `scripts/test --filter DailyRerenderTest`. Expected: FAIL.

- [ ] **Step 3: Implement.** Check the rules of the spec in its order, first without a lock. Then take `data/locks/daily-rerender.lock` without waiting (`LockFile::open`, as `Cleanup` does), hold it for the whole run, and check again. Write `running` with `attempt_at` before calling `rerenderIfChanged()`; `$due` checks rules 1 to 3 only. Then record:

| Result | State |
|---|---|
| `Unchanged`, `Released` | `done`, `done_day` = the day at the start, `done_release` = `currentId()` |
| `CodeChanged` | `code_changed` |
| `NotDue` | the state from before the attempt; `maybeRun()` returns `null` |
| `Busy` | `busy` |
| any other `Throwable` | `failed`; the message, plus the first problem for `RenderFailed`; the roots of `app/`, `data/` and `public_html/` replaced by these names, cut to 300 characters |

  `done_day` and `done_release` stay as they were for every outcome but `done`. An `attempt_at` in the future does not block a run. The actor is `new Actor('system', 'Daily re-render', Role::Publisher, 'cron')`.

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(ops): re-render the site once a day when it is due`

---

### Task 5: The health check

**Files:**
- Create: `app/src/Ops/Health/DailyRerenderCheck.php`
- Modify: `app/src/Ops/Health/LocalChecks.php`
- Test: `tests/Integration/Ops/DailyRerenderCheckTest.php` (new), `tests/Integration/Ops/LocalChecksTest.php` (`IDS`)

**Interfaces:**
- Consumes: `App::dailyRerender()->state()`, `DailyRerender::RETRY_AFTER`, `Config::zone()`.
- Produces: `DailyRerenderCheck::__construct(App $app)`, `run(): CheckResult` with the id `daily_rerender`, last in `LocalChecks::run()`.

- [ ] **Step 1: Write the failing tests** (the state file is written by hand; zone `Europe/Prague`)

```php
// off                                                          => ok,   'The daily re-render is off'
// on, published today                                          => ok,   contains 'Europe/Prague'
// on, last fresh yesterday                                     => ok
// on, last fresh two days ago                                  => warn, contains '/_tick'
// outcome 'code_changed' and the code still differs            => warn, contains 'rerender'
// outcome 'code_changed', then rerender                        => ok
// outcome 'failed', error 'about.html: boom'                   => fail, contains 'about.html: boom'
// outcome 'running', attempt 3601 s ago                        => fail, contains 'did not finish'
// outcome 'running', attempt 10 s ago                          => ok
// outcome 'failed', then a publish                             => ok
```

- [ ] **Step 2: Run** `scripts/test --filter 'DailyRerenderCheckTest|LocalChecksTest'`. Expected: FAIL.

- [ ] **Step 3: Implement.** The order is: off, failed, code changed, stale, ok. "Last fresh" is the later of the live release's `at` as a local day and `done_day` when `done_release` is the live release; before yesterday is stale. A failure counts only when `attempt_at` is not earlier than the live release's `at`.

- [ ] **Step 4: Run** `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 5: Commit** `feat(health): report the daily re-render`

---

### Task 6: `/_tick` and the front controller

**Files:**
- Create: `app/src/Ops/TickController.php`
- Modify: `public_html/index.php`, `public_html/.htaccess`, `app/src/Ids.php`
- Test: `tests/Http/SmokeTest.php`, `tests/Http/HtaccessTest.php`, `tests/Unit/IdsTest.php`

**Interfaces:**
- Consumes: `App::dailyRerender()->maybeRun()`.
- Produces: `TickController::tick(ServerRequestInterface $r): ResponseInterface`, always `204` with `Cache-Control: no-store`.

- [ ] **Step 1: Write the failing tests**

```php
// IdsTest: '_tick' joins the refused slugs
// SmokeTest::test_tick_rerenders_after_the_answer: config with 'daily_rerender' => true, 'timezone' => 'UTC'; install;
//   set "at" in data/releases/r_0001.json two days back and append a byte to its rendered index.html;
//   GET /_tick => 204, 'no-store', empty body; within 10 s current.json names r_0002; a second GET => 204, still r_0002
// SmokeTest::test_tick_is_404_when_off: without the setting => 404
// HtaccessTest: add '/_tick' to URLS; test_tick_reaches_php: 404 with the body 'Not found' of the router, not the site's 404 page
```

- [ ] **Step 2: Run** `scripts/test --filter 'IdsTest|SmokeTest'`. Expected: FAIL.

- [ ] **Step 3: Implement.** Add the route only when the site is installed and `daily_rerender` is on. In `.htaccess`, next to `_health/auth`: `RewriteRule ^_tick$ index.php [L]`. In the housekeeping part of `index.php`, **after** the clean-up, so that a render cut off by the time limit never starves it: when the request was `/_tick` or `fastcgi_finish_request` exists, call `ignore_user_abort(true)` and `maybeRun()`, with the same `$logStep` guard as the other steps. Update the comment at the top of the file that lists the routes.

- [ ] **Step 4: Run** `scripts/test`, `scripts/lint` and `scripts/test-http` (it needs Docker; it runs mod_php and PHP-FPM). Expected: PASS.

- [ ] **Step 5: Commit** `feat(ops): start the daily re-render from /_tick and after requests`

---

### Task 7: Documentation

**Files:**
- Modify: `docs/operating.md`, `docs/recipes.md`, `docs/reference.md`, `README.md`, `.agents/skills/chat-cms-site-builder/interview.md`, `.agents/skills/chat-cms-site-builder/pitfalls.md`

- [ ] **Step 1: `docs/operating.md`**, a section "Daily re-render" after "Clean-up": what it does, the two settings, calling `https://<site>/_tick` **every hour** from the host's cron or an online cron service and why hourly, what `site_health` says, that changed code pauses it until `rerender`, that only the newest automatic release is kept. The known limits of the spec: an unfinished upload of `app/src/` is not noticed, changed settings go live, a publish at that moment answers "busy". A template that prints `release` makes a release every day.

- [ ] **Step 2: `docs/recipes.md`.** Under "Lists change only on publish", point to the daily re-render. Add a recipe "Show \"Open now\"" after "Add an island": the island `OpenNow` with the props `{timezone: string, hours: Record<"mon" | … | "sun", [string, string][]>, open: string, closed: string}`. It works out the weekday and time with `Intl.DateTimeFormat` in `timezone`, shows `open` or `closed`, and checks again every minute. The static markup inside it is the list of opening hours. Say that it uses the visitor's clock, so it is for display only. Build the component in the scratchpad copy of the site with `scripts/js` before writing it down, and do not commit it to `app/islands/`.

- [ ] **Step 3: `docs/reference.md`.** "Lists are as fresh as the last publish" names the setting. `README.md` says "no cron" today: keep it, and add that a cron call is optional, for lists by date.

- [ ] **Step 4: The skill.** `interview.md`: when a site lists things by date, ask for the time zone and offer the daily re-render, in plain words ("past events disappear by themselves overnight; it needs one address called every hour, which many hosts can do"). `pitfalls.md`: "today" in a template without `timezone` follows the host's zone.

- [ ] **Step 5: Check** that every new link and anchor resolves, then run `scripts/test` and `scripts/lint`. Expected: PASS.

- [ ] **Step 6: Commit** `docs(rerender): explain the daily re-render and the time zone`
